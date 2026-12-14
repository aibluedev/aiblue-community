"""Original bounded Word extraction. Structural references are never rendered pages."""
import hashlib
import io
import json
import os
from pathlib import Path, PurePosixPath
import re
import signal
import subprocess
import tempfile
import time
import zipfile
import xml.etree.ElementTree as ET

DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
DOC = 'application/msword'
W = '{http://schemas.openxmlformats.org/wordprocessingml/2006/main}'
STRICT = 'http://purl.oclc.org/ooxml/wordprocessingml/main'
MAX_ENTRIES, MAX_EXPANDED, MAX_PART = 2048, 128 * 1024**2, 32 * 1024**2


def xml(raw):
    if b'<!DOCTYPE' in raw.upper().replace(b'\x00', b'') or b'<!ENTITY' in raw.upper().replace(b'\x00', b''):
        raise ValueError('word_active_or_external_content')
    root = ET.fromstring(raw)
    if sum(1 for _ in root.iter()) > 300000:
        raise ValueError('word_resource_limit')
    stack = [(root, 0)]
    while stack:
        node, depth = stack.pop()
        if depth > 64:
            raise ValueError('word_resource_limit')
        stack.extend((child, depth + 1) for child in node)
    # Normalize strict OOXML into the same structural reader, without changing original bytes.
    for node in root.iter():
        node.tag = node.tag.replace('{'+STRICT+'}', W)
        node.attrib = {k.replace('{'+STRICT+'}', W): v for k, v in node.attrib.items()}
    return root


def parts(raw):
    try:
        archive = zipfile.ZipFile(io.BytesIO(raw))
    except zipfile.BadZipFile as e:
        raise ValueError('word_invalid_format') from e
    entries = archive.infolist()
    names = [e.filename for e in entries]
    if len(entries) > MAX_ENTRIES or len(set(names)) != len(names) or sum(e.file_size for e in entries) > MAX_EXPANDED:
        raise ValueError('word_resource_limit')
    for entry in entries:
        name = entry.filename
        if entry.flag_bits & 1:
            raise ValueError('word_encrypted_not_supported')
        if entry.file_size > MAX_PART or '\\' in name or name.startswith('/') or '..' in PurePosixPath(name).parts or (entry.external_attr >> 16) & 0o170000 == 0o120000:
            raise ValueError('word_invalid_or_oversized_package')
        if 'vba' in name.lower() or name.lower().endswith(('.exe', '.dll')):
            raise ValueError('word_active_or_external_content')
    if not {'[Content_Types].xml', '_rels/.rels', 'word/document.xml'}.issubset(names):
        raise ValueError('word_invalid_format')
    def read(name):
        try:
            return archive.read(name)
        except (zipfile.BadZipFile, RuntimeError, NotImplementedError) as e:
            raise ValueError('word_invalid_format') from e
    types = xml(read('[Content_Types].xml'))
    if not any(e.attrib.get('PartName') == '/word/document.xml' and e.attrib.get('ContentType') == 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml' for e in types):
        raise ValueError('word_invalid_format')
    links = 0
    for name in names:
        if name.endswith('.rels'):
            rels = xml(read(name))
            for rel in rels:
                if 'vba' in rel.attrib.get('Type', '').lower():
                    raise ValueError('word_active_or_external_content')
                if rel.attrib.get('TargetMode') == 'External':
                    if rel.attrib.get('Type', '').endswith('/hyperlink'):
                        links += 1  # visible anchor only; URL never followed or executed
                    else:
                        raise ValueError('word_active_or_external_content')
    if not any(e.attrib.get('Type','').endswith('/officeDocument') and e.attrib.get('Target') in ('word/document.xml', '/word/document.xml') and e.attrib.get('TargetMode') != 'External' for e in xml(read('_rels/.rels'))):
        raise ValueError('word_invalid_format')
    return archive, names, read, links


def docx(raw, characters, deadline):
    archive, names, read, links = parts(raw)
    flags = dict(images=0, embedded_objects=0, hidden_runs=0, tracked_insertions=0, tracked_deletions=0, comments=0, fields=0, unsupported_blocks=0)
    blocks, total = [], 0
    style_hidden = {}
    default_hidden, default_style = False, None
    def on_off(node):
        return node is not None and node.attrib.get(W+'val', 'true').lower() not in ('0', 'false', 'off', 'no')
    if 'word/styles.xml' in names:
        styles = xml(read('word/styles.xml'))
        default_hidden = on_off(styles.find(W+'docDefaults/'+W+'rPrDefault/'+W+'rPr/'+W+'vanish'))
        for style in styles.findall(W+'style'):
            parent = style.find(W+'basedOn')
            hidden = style.find(W+'rPr/'+W+'vanish')
            if hidden is None:
                hidden = style.find(W+'rPr/'+W+'webHidden')
            style_id = style.attrib.get(W+'styleId', '')
            style_hidden[style_id] = (on_off(hidden) if hidden is not None else None, parent.attrib.get(W+'val') if parent is not None else None)
            if style.attrib.get(W+'type') == 'paragraph' and style.attrib.get(W+'default') in ('1', 'true'):
                default_style = style_id
    def hidden_style(style_id, depth=0):
        if depth > 16:
            raise ValueError('word_resource_limit')
        hidden, parent = style_hidden.get(style_id, (None, None))
        return hidden if hidden is not None else (hidden_style(parent, depth+1) if parent else None)
    def emit(ref, text):
        nonlocal total
        if time.monotonic() >= deadline:
            raise ValueError('word_processing_timeout')
        if text.strip():
            rendered = '['+ref+'] '+text.strip()+'\n'
            total += len(rendered)
            if total > characters:
                raise ValueError('extracted_character_limit')
            blocks.append(rendered)
    def inline(node, inherited_hidden=False):
        local = node.tag.removeprefix(W)
        if local in ('del', 'moveFrom'):
            flags['tracked_deletions'] += 1
            return ''
        if local in ('ins', 'moveTo'):
            flags['tracked_insertions'] += 1
        if local == 'r':
            style = node.find(W+'rPr/'+W+'rStyle')
            override = hidden_style(style.attrib.get(W+'val')) if style is not None else None
            direct = node.find(W+'rPr/'+W+'vanish')
            if direct is None:
                direct = node.find(W+'rPr/'+W+'webHidden')
            hidden = on_off(direct) if direct is not None else (override if override is not None else inherited_hidden)
            if hidden:
                flags['hidden_runs'] += 1
                return ''
            inherited_hidden = False
        if local in ('drawing', 'pict'):
            flags['images'] += 1
            return '[image not OCR processed]'
        if local in ('object', 'altChunk', 'subDoc'):
            flags['embedded_objects'] += 1
            return '[embedded content not processed]'
        if local == 'instrText':
            flags['fields'] += 1
            return ''  # never execute/recalculate fields, including DDE/INCLUDETEXT
        if local == 't':
            return node.text or ''
        if local == 'tab':
            return '\t'
        if local in ('br', 'cr'):
            return '\n'
        if local in ('footnoteReference', 'endnoteReference'):
            return '['+local+':'+node.attrib.get(W+'id', '?')+']'
        return ''.join(inline(child, inherited_hidden) for child in node)
    def walk(node, prefix, depth=0):
        if time.monotonic() >= deadline:
            raise ValueError('word_processing_timeout')
        if depth > 32:
            raise ValueError('word_resource_limit')
        p, table = 0, 0
        for number, child in enumerate(node, 1):
            if time.monotonic() >= deadline:
                raise ValueError('word_processing_timeout')
            if child.tag == W+'p':
                p += 1
                ref = prefix+':p'+str(p)
                style = child.find(W+'pPr/'+W+'pStyle')
                override = hidden_style(style.attrib.get(W+'val') if style is not None else default_style)
                text = inline(child, default_hidden if override is None else override)
                heading = re.fullmatch(r'Heading([1-6])', style.attrib.get(W+'val', '')) if style is not None else None
                if heading:
                    text = '#' * int(heading[1])+' '+text
                elif child.find(W+'pPr/'+W+'numPr') is not None:
                    level = child.find(W+'pPr/'+W+'numPr/'+W+'ilvl')
                    text = '  '*min(8, int(level.attrib.get(W+'val', '0')) if level is not None else 0)+'- '+text
                emit(ref, text)
            elif child.tag == W+'tbl':
                table += 1
                for row_no, row in enumerate(child.findall(W+'tr'), 1):
                    # Cell labels and child paragraphs retain order, including merged-cell metadata.
                    for cell_no, cell in enumerate(row.findall(W+'tc'), 1):
                        merge = cell.find(W+'tcPr/'+W+'vMerge')
                        span = cell.find(W+'tcPr/'+W+'gridSpan')
                        ref = f'{prefix}:table{table}:r{row_no}:c{cell_no}'
                        if merge is not None or span is not None:
                            emit(ref+':layout', '[merged cell; span='+str(span.attrib.get(W+'val','1') if span is not None else '1')+'; vertical='+str(merge.attrib.get(W+'val','continue') if merge is not None else 'none')+']')
                        walk(cell, ref, depth+1)
            elif child.tag in (W+'del', W+'moveFrom'):
                flags['tracked_deletions'] += 1
            elif child.tag in (W+'ins', W+'moveTo'):
                flags['tracked_insertions'] += 1
                walk(child, prefix+':insert'+str(number), depth+1)
            elif child.tag in (W+'sdt', W+'sdtContent', W+'customXml'):
                walk(child, prefix+':group'+str(number), depth+1)
            elif child.tag not in (W+'sectPr', W+'tcPr', W+'bookmarkStart', W+'bookmarkEnd', W+'proofErr'):
                flags['unsupported_blocks'] += 1
    try:
        main = xml(read('word/document.xml'))
        body = main.find(W+'body')
        if body is None:
            raise ValueError('word_invalid_format')
        walk(body, 'body')
        for name in sorted(names):
            if re.fullmatch(r'word/(header\d+|footer\d+|footnotes|endnotes|comments)\.xml', name):
                part = xml(read(name)); label=Path(name).stem
                if label in ('footnotes', 'endnotes', 'comments'):
                    for note in part:
                        if note.attrib.get(W+'type') in ('separator','continuationSeparator'):
                            continue
                        if label == 'comments':
                            flags['comments'] += 1
                        walk(note, label+':'+note.attrib.get(W+'id','?'))
                else:
                    walk(part,label)
    finally:
        archive.close()
    segments, current = [], ''
    for block in blocks:
        # Deterministic logical segments, explicit paragraph/table locators stay in the supplied text.
        while len(block) > 6000:
            if current:
                segments.append(current); current=''
            segments.append(block[:6000]); block=block[6000:]
        if len(current)+len(block) > 6000:
            segments.append(current); current=''
        current += block
    if current:
        segments.append(current)
    if len(segments) > int(os.environ.get('SOURCE_WORD_SEGMENTS', 2000)):
        raise ValueError('word_resource_limit')
    incomplete = any(flags[k] for k in ('images','embedded_objects','unsupported_blocks'))
    return {'status': ('partial' if incomplete else 'ready') if segments else 'failed', 'reason': 'word_content_not_fully_extractable' if incomplete else (None if segments else 'no_readable_text'), 'page_unit':'word_text_segment', 'page_count':len(segments), 'pages':[{'page':i+1,'text':text} for i,text in enumerate(segments)], 'verified_page_mapping':False, 'word_structure':{'reference_scheme':'part:paragraph/table-row-cell:v1','block_count':len(blocks),'external_hyperlinks_not_followed':links,**flags},'content_policy':{'tracked_changes':'insertions included; deletions excluded; not approval of revisions','hidden_runs':'excluded','comments':'all stored comments included as separate annotations, not body facts','fields':'stored display text only; never recalculated','images':'not OCR processed or visually interpreted','page_statistics':'ignored; logical structural references only', 'stories':'all stored headers, footers and notes included separately; may not be currently displayed', 'lists':'list hierarchy retained; displayed numbering is not recomputed'},'warning':'Word extraction preserves logical order, not rendered pages. Hidden/deleted text excluded; comments and inserted changes qualified. Images/objects are not inspected. Preparation does not establish analysis.'}


def legacy(raw, characters, deadline):
    import olefile
    if not raw.startswith(b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1'):
        raise ValueError('word_invalid_format')
    try:
        with olefile.OleFileIO(io.BytesIO(raw), raise_defects=olefile.DEFECT_INCORRECT) as ole:
            if ole.exists('EncryptedPackage') or ole.exists('EncryptionInfo'):
                raise ValueError('word_encrypted_not_supported')
            if not ole.exists('WordDocument'):
                raise ValueError('word_invalid_format')
            fib=ole.openstream('WordDocument').read(32)
            if len(fib)<12 or fib[:2] != b'\xec\xa5':
                raise ValueError('word_invalid_format')
            if int.from_bytes(fib[10:12],'little') & ((1<<8)|(1<<15)):
                raise ValueError('word_encrypted_not_supported')
            if any(any(x.casefold().startswith(('vba','macros','_vba_project','objectpool')) for x in name) for name in ole.listdir()):
                raise ValueError('word_active_or_external_content')
    except (OSError, IOError) as e:
        raise ValueError('word_invalid_format') from e
    with tempfile.TemporaryDirectory(prefix='word-private-') as directory:
        source=Path(directory)/'original.doc'; target=Path(directory)/'converted.docx'; source.write_bytes(raw)
        process=subprocess.Popen(['/usr/bin/python3','/word_convert.py',str(source),str(target)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True,env={**os.environ,'HOME':directory,'TMPDIR':directory})
        try:
            process.wait(timeout=max(1,min(60,deadline-time.monotonic())))
        except subprocess.TimeoutExpired as e:
            raise ValueError('word_processing_timeout') from e
        finally:
            # Also terminate a surviving private UNO/soffice child on timeout or conversion failure.
            try:
                os.killpg(process.pid,signal.SIGKILL)
            except ProcessLookupError:
                pass
        if process.returncode != 0 or not target.is_file() or target.stat().st_size > 50*1024**2:
            raise ValueError('word_conversion_failed')
        converted=target.read_bytes(); result=docx(converted,characters,deadline)
        result['conversion']={'engine':'LibreOffice Writer','engine_version':'26.8.3.1', 'engine_package_version':'4:26.8.3.1-3~bpo13+1','source_format':'doc','source_sha256':hashlib.sha256(raw).hexdigest(),'converted_format':'docx','converted_sha256':hashlib.sha256(converted).hexdigest(),'converted_bytes':len(converted),'temporary_representation_retained':False,'macros':'never_execute','external_updates':'no_update','rendered_pages_verified':False}
        return result
