"""SIMULATED active-content admission regressions. Never execute any PDF action."""
import hashlib
import importlib.util
import io
import json
from pathlib import Path
import struct
import tempfile
import unittest
import zlib

from pypdf import PdfReader, PdfWriter
from pypdf.generic import ArrayObject, DecodedStreamObject, DictionaryObject, EncodedStreamObject, NameObject, TextStringObject
from test_parser import pdf

spec = importlib.util.spec_from_file_location('bounded', '/parser.py')
parser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(parser)


def compressed_action():
    # Original, valid PDF 1.5 xref/object-stream fixture. The dangerous names are
    # escaped and compressed; no raw /JS or /JavaScript substring is present.
    action = b'7 0 << /S /Java#53cript /J#53 (SIMULATED only) >>'
    body = zlib.compress(action)
    objects = [
        b'<< /Type /Catalog /Pages 2 0 R /Names << /Synthetic 7 0 R >> >>',
        b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 400 400] >>',
        b'null', b'null',
        b'<< /Type /ObjStm /N 1 /First 4 /Filter /FlateDecode /Length '+str(len(body)).encode()+b' >>\nstream\n'+body+b'\nendstream',
    ]
    data = b'%PDF-1.5\n'; offsets = [0]
    for i, obj in enumerate(objects, 1):
        offsets.append(len(data)); data += f'{i} 0 obj\n'.encode()+obj+b'\nendobj\n'
    offsets.append(0); xref_offset = len(data)
    rows = struct.pack('>BIH', 0, 0, 65535)
    rows += b''.join(struct.pack('>BIH', 1, offsets[i], 0) for i in range(1, 7))
    rows += struct.pack('>BIH', 2, 6, 0) + struct.pack('>BIH', 1, xref_offset, 0)
    data += b'8 0 obj\n<< /Type /XRef /Size 9 /Root 1 0 R /W [1 4 2] /Length '+str(len(rows)).encode()+b' >>\nstream\n'+rows+b'\nendstream\nendobj\n'
    return data+f'startxref\n{xref_offset}\n%%EOF\n'.encode()


class PdfSecurityTest(unittest.TestCase):
    def extract(self, data):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d)/'input.pdf'; path.write_bytes(data)
            return parser.extract(path, {'mime': 'application/pdf', 'sha256': hashlib.sha256(data).hexdigest()})

    def write(self, writer):
        out = io.BytesIO(); writer.write(out); return out.getvalue()

    def provenance_document(self, payload=None, extra_action=False, alias=False):
        def box(kind, data):
            return struct.pack('>I4s', len(data) + 8, kind) + data

        if payload is None:
            uuid = bytes.fromhex('6332706100110010800000aa00389b71')
            payload = box(b'jumb', box(b'jumd', uuid + b'\x03c2pa\x00') + box(b'jumb', b'inert test data'))
        writer = PdfWriter(clone_from=PdfReader(io.BytesIO(pdf(['Native first page', 'Native second page']))))
        stream = DecodedStreamObject()
        stream.set_data(payload)
        stream[NameObject('/Type')] = NameObject('/EmbeddedFile')
        ref = writer._add_object(stream)
        filespec = writer._add_object(DictionaryObject({
            NameObject('/Type'): NameObject('/Filespec'),
            NameObject('/AFRelationship'): NameObject('/C2PA_Manifest'),
            NameObject('/EF'): DictionaryObject({NameObject('/F'): ref}),
        }))
        writer.root_object[NameObject('/AF')] = ArrayObject([filespec])
        writer.root_object[NameObject('/Names')] = DictionaryObject({
            NameObject('/EmbeddedFiles'): DictionaryObject({
                NameObject('/Names'): ArrayObject([TextStringObject('fixture.c2pa'), filespec]),
            }),
        })
        if extra_action:
            writer.root_object[NameObject('/OpenAction')] = DictionaryObject()
        if alias:
            writer.pages[0][NameObject('/TestReference')] = ref
        return self.write(writer)

    def test_document_provenance_keeps_native_text_and_page_coverage(self):
        result = self.extract(self.provenance_document())
        self.assertEqual('ready', result['status'])
        self.assertEqual(2, result['page_count'])
        self.assertEqual([1, 2], result['usable_text_pages'])
        self.assertFalse(result['ocr'])
        self.assertIn('Native second page', result['pages'][1]['text'])

    def test_provenance_shape_does_not_allow_other_active_content_or_arbitrary_attachments(self):
        for data in (
            self.provenance_document(payload=b'inert bytes with a misleading label'),
            self.provenance_document(extra_action=True),
            self.provenance_document(alias=True),
        ):
            with self.assertRaisesRegex(ValueError, '^active_pdf_not_supported$'):
                self.extract(data)

    def test_literal_names_in_user_text_are_not_actions(self):
        result = self.extract(pdf(['Examples: /JS /JavaScript /Launch /OpenAction are literal text.']))
        self.assertEqual('ready', result['status'])
        self.assertIn('/JS', result['pages'][0]['text'])

    def test_binary_compressed_stream_false_positive(self):
        writer = PdfWriter(); writer.append(PdfReader(io.BytesIO(pdf(['Original text']))))
        stream = EncodedStreamObject()
        stream._data = zlib.compress(b'BT /F1 12 Tf 40 300 Td (SIMULATED compressed /JS evidence 731) Tj ET', 0)
        stream[NameObject('/Filter')] = NameObject('/FlateDecode')
        writer.pages[0][NameObject('/Contents')] = writer._add_object(stream)
        data = self.write(writer); self.assertIn(b'/JS', data)
        result = self.extract(data)
        self.assertEqual('ready', result['status']); self.assertIn('731', result['pages'][0]['text'])

    def test_all_forbidden_structural_names_fail_closed(self):
        for key in ['/JS', '/JavaScript', '/Launch', '/OpenAction', '/AA', '/EmbeddedFile', '/RichMedia', '/XFA']:
            with self.subTest(key=key):
                writer = PdfWriter(); writer.add_blank_page(400, 400)
                writer.root_object[NameObject(key)] = TextStringObject('SIMULATED')
                with self.assertRaisesRegex(ValueError, '^active_pdf_not_supported$'):
                    self.extract(self.write(writer))

    def test_indirect_compressed_and_escaped_action_rejected(self):
        data = compressed_action()
        self.assertNotIn(b'/JS', data); self.assertNotIn(b'/JavaScript', data)
        with self.assertRaisesRegex(ValueError, '^active_pdf_not_supported$'):
            self.extract(data)

    def test_encrypted_pdf_rejected(self):
        writer = PdfWriter(); writer.add_blank_page(400, 400); writer.encrypt('synthetic-password')
        with self.assertRaisesRegex(ValueError, '^encrypted_or_invalid_pdf$'):
            self.extract(self.write(writer))

    def test_malformed_structure_never_falls_back_to_byte_scan(self):
        with self.assertRaisesRegex(ValueError, '^pdf_structure_unverifiable$'):
            self.extract(b'%PDF-1.7\nnot a document')

    def test_process_preserves_safe_actionable_reason(self):
        with tempfile.TemporaryDirectory() as d:
            job = Path(d)/'00000000-0000-4000-8000-000000000000.job'
            writer = PdfWriter(); writer.add_blank_page(400, 400)
            writer.root_object[NameObject('/OpenAction')] = DictionaryObject()
            data = self.write(writer); job.with_suffix('.bin').write_bytes(data)
            job.write_text(json.dumps({'id': job.stem, 'mime': 'application/pdf', 'sha256': hashlib.sha256(data).hexdigest()}))
            parser.process(job)
            result = json.loads(job.with_suffix('.result').read_text())
            self.assertEqual('failed', result['status']); self.assertEqual('active_pdf_not_supported', result['reason'])
            self.assertEqual([], result['pages'])


if __name__ == '__main__':
    unittest.main()
