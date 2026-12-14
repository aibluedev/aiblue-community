"""Bounded structural admission only; never execute PDF actions or print content."""
import json
import logging
import sys


FORBIDDEN = {'/JavaScript', '/JS', '/EmbeddedFile', '/Launch', '/OpenAction', '/AA', '/RichMedia', '/XFA'}
C2PA_UUID = bytes.fromhex('6332706100110010800000aa00389b71')


def detach_document_provenance(root):
    """Detach only a catalog-level C2PA store matching the supported envelope."""
    from pypdf.generic import (ArrayObject, DecodedStreamObject, DictionaryObject,
                               IndirectObject, NameObject, TextStringObject)

    names = root.get('/Names')
    names = names.get_object() if names is not None else None
    if type(names) is not DictionaryObject or '/EmbeddedFiles' not in names:
        return False
    tree = names['/EmbeddedFiles']
    links = root.get('/AF')
    links = links.get_object() if links is not None else None
    if type(tree) is not DictionaryObject or set(tree) != {'/Names'} or type(links) is not ArrayObject:
        return False
    entries = tree['/Names']
    if (type(entries) is not ArrayObject or len(entries) != 2 or len(links) != 1
            or type(entries[0]) is not TextStringObject or type(entries[1]) is not IndirectObject
            or type(links[0]) is not IndirectObject or entries[1] != links[0]):
        return False
    spec = links[0].get_object()
    if (type(spec) is not DictionaryObject
            or not set(spec) <= {'/AFRelationship', '/Desc', '/EF', '/F', '/Subtype', '/Type', '/UF'}
            or spec.get('/Type') != NameObject('/Filespec')
            or spec.get('/AFRelationship') != NameObject('/C2PA_Manifest')
            or any(type(spec[key]) is not TextStringObject for key in set(spec) & {'/Desc', '/F', '/Subtype', '/UF'})):
        return False
    files = spec.get('/EF')
    if type(files) is not DictionaryObject or set(files) != {'/F'}:
        return False
    ref = files.get('/F')
    if type(ref) is not IndirectObject:
        return False
    stream = ref.get_object()
    # No embedded filters or extra dictionaries are accepted. The opaque store
    # is discarded, never interpreted as a signature or exposed to Poppler.
    if (type(stream) is not DecodedStreamObject or not set(stream) <= {'/Type', '/Subtype'}
            or stream.get('/Type') != NameObject('/EmbeddedFile')
            or ('/Subtype' in stream and type(stream.get('/Subtype')) is not NameObject)):
        return False
    data = stream.get_data()
    if not (len(data) >= 41 and data[4:8] == b'jumb'
            and int.from_bytes(data[:4], 'big') == len(data)
            and data[12:16] == b'jumd' and data[16:32] == C2PA_UUID):
        return False
    content = 8 + int.from_bytes(data[8:12], 'big')
    if not 33 <= content <= len(data) - 8:
        return False
    # Require bounded, contiguous JUMBF children. Their contents remain opaque.
    for _ in range(256):
        size = int.from_bytes(data[content:content + 4], 'big')
        if (data[content + 4:content + 8] != b'jumb'
                or not 8 <= size <= len(data) - content):
            return False
        content += size
        if content == len(data):
            break
    else:
        return False
    root[NameObject('/Names')] = DictionaryObject({key: value for key, value in names.items() if key != '/EmbeddedFiles'})
    del root['/AF']
    return True


def scan(reader):
    from pypdf.generic import ArrayObject, DictionaryObject, IndirectObject, NameObject

    pending = [(reader.trailer, 0)]
    references, containers = set(), set()
    visited = 0
    while pending:
        value, depth = pending.pop()
        visited += 1
        if visited > 200000 or depth > 128:
            return 'pdf_structure_limit'
        if isinstance(value, IndirectObject):
            key = (value.idnum, value.generation)
            if key in references:
                continue
            references.add(key)
            if len(references) > 50000:
                return 'pdf_structure_limit'
            pending.append((value.get_object(), depth + 1))
        elif isinstance(value, (DictionaryObject, ArrayObject)):
            if id(value) in containers:
                continue
            containers.add(id(value))
            if len(value) > 50000:
                return 'pdf_structure_limit'
            if isinstance(value, DictionaryObject):
                # Stream dictionaries are inspected; arbitrary compressed image /
                # text bytes are not PDF names. Object streams are resolved by
                # PdfReader when their indirect objects are actually referenced.
                for key, item in value.items():
                    if str(key) in FORBIDDEN:
                        return 'active_pdf_not_supported'
                    pending.append((item, depth + 1))
            else:
                pending.extend((item, depth + 1) for item in value)
        elif isinstance(value, NameObject) and str(value) in FORBIDDEN:
            return 'active_pdf_not_supported'
    return 'safe'


def inspect(path, extraction_copy=None, max_pages=500):
    # This process keeps the existing CPU, memory and output-file limits.
    from pypdf import PdfReader, PdfWriter, filters

    logging.disable(logging.CRITICAL)
    filters.ZLIB_MAX_OUTPUT_LENGTH = 16 * 1024**2
    reader = PdfReader(path, strict=True)
    if reader.is_encrypted:
        return 'encrypted_or_invalid_pdf'
    result = scan(reader)
    if result != 'active_pdf_not_supported' or extraction_copy is None:
        return result
    if not detach_document_provenance(reader.root_object):
        return result
    # Reject active content elsewhere, including aliases to the detached stream.
    result = scan(reader)
    if result != 'safe':
        return result
    count = len(reader.pages)
    if not 1 <= count <= max_pages:
        return 'pdf_page_limit'
    writer = PdfWriter(clone_from=reader)
    with open(extraction_copy, 'xb') as output:
        writer.write(output)
    verified = PdfReader(extraction_copy, strict=True)
    if verified.is_encrypted or scan(verified) != 'safe' or len(verified.pages) != count:
        return 'pdf_structure_unverifiable'
    return 'normalized'


if __name__ == '__main__':
    try:
        reason = inspect(sys.argv[1], sys.argv[2], int(sys.argv[3])) if len(sys.argv) == 4 else inspect(sys.argv[1])
    except Exception:
        reason = 'pdf_structure_unverifiable'
    print(json.dumps({'admission': reason}))
