import hashlib
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('bounded', '/parser.py')
parser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(parser)

def pdf(pages):
    # Original two-section PDF fixture; no external library/content.
    objects = [b'<< /Type /Catalog /Pages 2 0 R >>', b'']
    kids = []
    for i, text in enumerate(pages):
        page_id = len(objects) + 1
        stream_id = page_id + 1
        font_id = 3 + len(pages) * 2
        kids.append(f'{page_id} 0 R')
        objects.append(f'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 400 400] /Resources << /Font << /F1 {font_id} 0 R >> >> /Contents {stream_id} 0 R >>'.encode())
        stream = f'BT /F1 12 Tf 40 300 Td ({text}) Tj ET'.encode()
        objects.append(f'<< /Length {len(stream)} >>\nstream\n'.encode() + stream + b'\nendstream')
    objects[1] = f'<< /Type /Pages /Kids [{" ".join(kids)}] /Count {len(pages)} >>'.encode()
    objects.append(b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>')
    data = b'%PDF-1.4\n'; offsets = [0]
    for i, obj in enumerate(objects, 1):
        offsets.append(len(data)); data += f'{i} 0 obj\n'.encode() + obj + b'\nendobj\n'
    pos = len(data); data += f'xref\n0 {len(offsets)}\n0000000000 65535 f \n'.encode()
    data += b''.join(f'{offset:010d} 00000 n \n'.encode() for offset in offsets[1:])
    data += f'trailer << /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{pos}\n%%EOF'.encode()
    return data

def mixed_pdf(image_bytes, overlay=False):
    # Original one-page fixture: native heading AND a separate raster text image.
    stream = b'BT /F1 16 Tf 30 370 Td (Native heading 314) Tj ET q 360 0 0 90 20 180 cm /Im1 Do Q'
    if overlay:
        stream += b' q 0 g 20 180 360 90 re f Q'
    objects = [b'<< /Type /Catalog /Pages 2 0 R >>', b'<< /Type /Pages /Kids [3 0 R] /Count 1 >>', b'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 400 400] /Resources << /Font << /F1 5 0 R >> /XObject << /Im1 6 0 R >> >> /Contents 4 0 R >>', b'<< /Length '+str(len(stream)).encode()+b' >>\nstream\n'+stream+b'\nendstream', b'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', b'<< /Type /XObject /Subtype /Image /Width 1200 /Height 300 /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length '+str(len(image_bytes)).encode()+b' >>\nstream\n'+image_bytes+b'\nendstream']
    data = b'%PDF-1.4\n'; offsets = [0]
    for i, obj in enumerate(objects, 1):
        offsets.append(len(data)); data += f'{i} 0 obj\n'.encode() + obj + b'\nendobj\n'
    pos = len(data); data += f'xref\n0 {len(offsets)}\n0000000000 65535 f \n'.encode()
    data += b''.join(f'{offset:010d} 00000 n \n'.encode() for offset in offsets[1:])
    return data + f'trailer << /Size {len(offsets)} /Root 1 0 R >>\nstartxref\n{pos}\n%%EOF'.encode()

class BoundedParserTest(unittest.TestCase):
    def setUp(self):
        self.original_limits = (parser.PDF_BYTES, parser.TEXT_BYTES, parser.PDF_PAGES, parser.CHARACTERS, parser.OUTPUT_BYTES)
        parser.PDF_BYTES, parser.TEXT_BYTES, parser.PDF_PAGES, parser.CHARACTERS = 5242880, 128000, 32, 64000
        parser.OUTPUT_BYTES = parser.CHARACTERS * 4 + parser.PDF_PAGES * 100 + 65536
    def tearDown(self):
        parser.PDF_BYTES, parser.TEXT_BYTES, parser.PDF_PAGES, parser.CHARACTERS, parser.OUTPUT_BYTES = self.original_limits
    def extract(self, data, mime='text/plain'):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / 'source.bin'; p.write_bytes(data)
            return parser.extract(p, {'mime': mime, 'sha256': hashlib.sha256(data).hexdigest()})
    def test_utf8_markdown_sections(self):
        r = self.extract(('# Início\nAção, informação.\n' + 'x' * 6500 + '\n# Final\nZirconium = 42.').encode())
        self.assertEqual('ready', r['status']); self.assertEqual(2, r['page_count']); self.assertIn('Zirconium', r['pages'][-1]['text'])
    def test_character_limit_explicit_partial(self):
        r = self.extract(b'x' * (parser.CHARACTERS + 1)); self.assertEqual('failed', r['status']); self.assertEqual('extracted_character_limit', r['reason']); self.assertEqual([], r['pages'])
    def test_binary_and_oversized_rejected(self):
        for raw in (b'bad\0text', b'x' * (parser.TEXT_BYTES + 1), b'\xff'):
            with self.assertRaises((ValueError, UnicodeError)): self.extract(raw)
    def test_pdf_facts_across_both_sections(self):
        r = self.extract(pdf(['Section A: cobalt = 17', 'Section B: zirconium = 42']), 'application/pdf')
        self.assertEqual('ready', r['status']); self.assertEqual(2, r['page_count']); self.assertIn('cobalt', r['pages'][0]['text']); self.assertIn('zirconium', r['pages'][1]['text'])
    def test_truly_blank_pdf_is_not_reported_as_ocr_failure(self):
        r = self.extract(pdf(['']), 'application/pdf'); self.assertEqual('failed', r['status']); self.assertEqual('empty_document', r['reason']); self.assertEqual([1], r['blank_pages']); self.assertEqual([], r['missing_text_pages'])
    def test_corrupt_and_active_pdf_rejected(self):
        for raw in (b'%PDF-corrupt', b'%PDF-1.4 /JavaScript fake'):
            with self.assertRaises((ValueError, parser.subprocess.SubprocessError)): self.extract(raw, 'application/pdf')
    def test_pdf_page_limit(self):
        with self.assertRaises(ValueError): self.extract(pdf(['text'] * (parser.PDF_PAGES + 1)), 'application/pdf')
    def image_bytes(self, text, fmt='PNG'):
        import io
        from PIL import Image, ImageDraw, ImageFont
        image = Image.new('RGB', (1200, 300), 'white')
        # Pillow's bundled scalable default font; original synthetic fixture.
        ImageDraw.Draw(image).text((40, 60), text, fill='black', font=ImageFont.load_default(size=40))
        out = io.BytesIO(); image.save(out, format=fmt); return out.getvalue()
    def test_ocr_supported_images_and_no_text(self):
        for fmt, mime in [('PNG', 'image/png'), ('JPEG', 'image/jpeg'), ('WEBP', 'image/webp')]:
            result = self.extract(self.image_bytes('Projeto Azul: total 427. Final report.', fmt), mime)
            self.assertEqual('ready', result['status']); self.assertIn('427', result['pages'][0]['text']); self.assertTrue(result['ocr'])
            self.assertFalse(result['page_results'][0]['visual_interpretation'])
        empty = self.extract(self.image_bytes(''), 'image/png')
        self.assertEqual('failed', empty['status']); self.assertEqual('no_readable_text', empty['reason'])
    def test_scanned_and_mixed_pdf_page_coverage(self):
        import io
        from PIL import Image
        # Raster-only PDF: actual image content, not empty PDF presented as scanned.
        images = [Image.open(io.BytesIO(self.image_bytes(text))).convert('RGB') for text in ['Inicio: cobalt 17.', 'Meio: zirconium 42.', 'Final: total 427.']]
        out = io.BytesIO(); images[0].save(out, format='PDF', save_all=True, append_images=images[1:])
        result = self.extract(out.getvalue(), 'application/pdf')
        self.assertEqual('ready', result['status']); self.assertEqual(3, result['page_count'])
        for index, fact in enumerate(['17', '42', '427']): self.assertIn(fact, result['pages'][index]['text'])
        # Native text PDF exercises the full-page OCR path too, not only empty text fallback.
        result = self.extract(pdf(['Native text 314']), 'application/pdf')
        self.assertEqual('native_text', result['page_results'][0]['method'])
        mixed = self.extract(mixed_pdf(self.image_bytes('Imagem: total 827.', 'JPEG')), 'application/pdf')
        self.assertEqual('ready', mixed['status']); self.assertEqual('native_text_and_image_region_ocr', mixed['page_results'][0]['method'])
        self.assertIn('314', mixed['pages'][0]['text']); self.assertIn('827', mixed['pages'][0]['text'])
    def test_native_text_survives_ocr_timeout_with_separate_visual_failure(self):
        data = mixed_pdf(self.image_bytes('Image fact 827.', 'JPEG'))
        with patch.object(parser, 'page_ocr', side_effect=parser.subprocess.TimeoutExpired('tesseract', 3)):
            result = self.extract(data, 'application/pdf')
        self.assertEqual('partial', result['status'])
        self.assertEqual([], result['missing_text_pages'])
        self.assertEqual([1], result['incomplete_visual_pages'])
        self.assertIn('314', result['pages'][0]['text'])
        row = result['page_results'][0]
        self.assertEqual('partial', row['state'])
        self.assertEqual('ocr_time_limit', row['reason'])
        self.assertGreater(row['usable_characters'], 0)

    def test_rendered_regions_only_are_ocr_input_and_cache_is_source_local(self):
        import io
        from PIL import Image
        data = mixed_pdf(self.image_bytes('Image fact 827.', 'JPEG'))
        seen = []
        def recognize(path):
            with Image.open(path) as image:
                seen.append(image.size)
            return 'Image fact 827.'
        with patch.object(parser, 'ocr', side_effect=recognize):
            first = self.extract(data, 'application/pdf')
            second = self.extract(data, 'application/pdf')
        self.assertEqual(2, len(seen))  # no cache across source jobs
        self.assertTrue(all(height < 1000 for width, height in seen))
        self.assertEqual(1, first['ocr_unique_regions'])
        self.assertIn('827', second['pages'][0]['text'])
        self.assertEqual('native_text_and_image_region_ocr', first['page_results'][0]['method'])

    def test_geometry_failure_retains_bounded_full_page_fallback(self):
        data = mixed_pdf(self.image_bytes('Image fact 827.', 'JPEG'))
        with patch.object(parser, 'image_regions', side_effect=ValueError('geometry')):
            result = self.extract(data, 'application/pdf')
        self.assertEqual('ready', result['status'])
        self.assertEqual('page_ocr', result['page_results'][0]['method'])
        self.assertIn('314', result['pages'][0]['text'])
        self.assertIn('827', result['pages'][0]['text'])

    def test_ocr_supplement_does_not_duplicate_native_lines(self):
        self.assertEqual('New fact 827.', parser.supplement('Native heading 314. Legal terms.', 'Native heading 314.\nNew fact 827.\nNew fact 827.'))

    def test_mixed_image_table_values_survive_without_semantic_table_claim(self):
        result = self.extract(mixed_pdf(self.image_bytes('Item  Quantity\nBlue  827\nTotal  941', 'JPEG')), 'application/pdf')
        self.assertEqual('ready', result['status'])
        for fact in ['314', '827', '941']:
            self.assertIn(fact, result['pages'][0]['text'])
        self.assertFalse(result['table_layout_verified'])
        self.assertFalse(result['visual_interpretation'])

    def test_rendered_opaque_overlay_does_not_expose_hidden_raw_image_text(self):
        result = self.extract(mixed_pdf(self.image_bytes('HIDDEN 827', 'JPEG'), overlay=True), 'application/pdf')
        self.assertEqual('ready', result['status'])
        self.assertIn('314', result['pages'][0]['text'])
        self.assertNotIn('827', result['pages'][0]['text'])
        self.assertEqual('native_text_and_image_region_ocr', result['page_results'][0]['method'])

    def test_dimension_limit(self):
        import io
        from PIL import Image
        out = io.BytesIO(); Image.new('RGB', (8001, 1)).save(out, format='PNG')
        with self.assertRaises(ValueError): self.extract(out.getvalue(), 'image/png')
    def test_quarantine_digest_mismatch(self):
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / 'source.bin'; p.write_text('hello')
            with self.assertRaises(ValueError): parser.extract(p, {'mime': 'text/plain', 'sha256': '0' * 64})

class ExpandedCapacityParserTest(BoundedParserTest):
    def setUp(self):
        super().setUp()
        parser.PDF_BYTES, parser.TEXT_BYTES, parser.PDF_PAGES, parser.CHARACTERS = 50 * 1024**2, 5 * 1024**2, 500, 5000000
        parser.OUTPUT_BYTES = parser.CHARACTERS * 4 + parser.PDF_PAGES * 100 + 65536
    def test_expanded_utf8_and_pdf_preserve_end_facts_beyond_legacy_bounds(self):
        text = ('ação ' * 30000 + ' END-FACT zirconium = 927.').encode()
        result = self.extract(text)
        self.assertEqual('ready', result['status'])
        self.assertIn('927', result['pages'][-1]['text'])
        result = self.extract(pdf(['Native text'] * 32 + ['END FACT: zirconium 927.']), 'application/pdf')
        self.assertEqual('ready', result['status'])
        self.assertEqual(33, result['page_count'])
        self.assertIn('927', result['pages'][-1]['text'])
    def test_document_boundaries_preserve_every_page_and_final_fact(self):
        for count in [49, 50, 51, 54, 500]:
            with self.subTest(pages=count):
                result = self.extract(pdf([f'Page {n}: fact {n * 17}.' for n in range(1, count + 1)]), 'application/pdf')
                self.assertEqual('ready', result['status'])
                self.assertEqual(list(range(1, count + 1)), result['usable_text_pages'])
                self.assertIn(str(count * 17), result['pages'][-1]['text'])
                self.assertEqual([], result['incomplete_visual_pages'])


if __name__ == '__main__': unittest.main(verbosity=2)
