"""Original tiny synthetic spreadsheet focals. NOT a PDF regression suite."""
import importlib.util
import json
from pathlib import Path
import struct
import tempfile
import unittest
from unittest.mock import patch
import zipfile

spec = importlib.util.spec_from_file_location('spreadsheet', Path(__file__).with_name('spreadsheet.py'))
sheet = importlib.util.module_from_spec(spec)
spec.loader.exec_module(sheet)


def xlsx(cells='<c r="A1" t="inlineStr"><is><t>Name</t></is></c><c r="B1"><v>9007199254740993.01</v></c>', sheets=1, external=False):
    from io import BytesIO
    out = BytesIO()
    main = sheet.NS
    relationship = sheet.RID
    with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED) as archive:
        archive.writestr('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>' + ''.join(f'<Override PartName="/xl/worksheets/sheet{i}.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>' for i in range(1, sheets + 1)) + '</Types>')
        archive.writestr('_rels/.rels', f'<Relationships xmlns="{sheet.REL}"><Relationship Id="rId1" Type="{relationship}/officeDocument" Target="xl/workbook.xml"/></Relationships>')
        archive.writestr('xl/workbook.xml', f'<workbook xmlns="{main}" xmlns:r="{relationship}"><sheets>' + ''.join(f'<sheet name="Synthetic {i}" sheetId="{i}" r:id="rId{i}"/>' for i in range(1, sheets + 1)) + '</sheets></workbook>')
        archive.writestr('xl/_rels/workbook.xml.rels', f'<Relationships xmlns="{sheet.REL}">' + ''.join(f'<Relationship Id="rId{i}" Type="{relationship}/worksheet" Target="worksheets/sheet{i}.xml"/>' for i in range(1, sheets + 1)) + (f'<Relationship Id="external" Type="{relationship}/externalLink" Target="https://example.invalid/x.xlsx" TargetMode="External"/>' if external else '') + '</Relationships>')
        for i in range(1, sheets + 1):
            archive.writestr(f'xl/worksheets/sheet{i}.xml', f'<worksheet xmlns="{main}"><sheetData><row r="1">{cells}</row></sheetData></worksheet>')
    return out.getvalue()


def xls():
    """Original CFB/BIFF8 container, one sheet/number, no licensed external fixture."""
    record = lambda code, data=b'': struct.pack('<HH', code, len(data)) + data
    bof = lambda kind: record(0x0809, struct.pack('<HHHHII', 0x0600, kind, 0x0DBB, 0x07CC, 0x41, 0x06))
    prefix = bof(5) + record(0x0042, struct.pack('<H', 1252)) + record(0x0022, b'\0\0') + record(0x00E0, bytes(20))
    name = b'Synthetic'
    bound = lambda offset: record(0x0085, struct.pack('<IBBB', offset, 0, 0, len(name)) + b'\0' + name)
    start = len(prefix) + len(bound(0)) + len(record(0x000A))
    stream = prefix + bound(start) + record(0x000A) + bof(0x10) + record(0x0200, struct.pack('<IIHHH', 0, 1, 0, 1, 0)) + record(0x0203, struct.pack('<HHHd', 0, 0, 0, 1.25)) + record(0x000A)
    stream = stream.ljust(4096, b'\0')
    free, end, fat = 0xFFFFFFFF, 0xFFFFFFFE, 0xFFFFFFFD
    header = b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1' + bytes(16) + struct.pack('<HHHHH', 0x3E, 3, 0xFFFE, 9, 6) + bytes(6) + struct.pack('<IIIIIIIII', 0, 1, 0, 0, 4096, end, 0, end, 0) + struct.pack('<109I', 9, *([free] * 108))
    def directory(name, kind, child, first, size):
        n = (name + '\0').encode('utf-16le')
        return n.ljust(64, b'\0') + struct.pack('<HBBIII', len(n), kind, 1, free, free, child) + bytes(16 + 4 + 8 + 8) + struct.pack('<IQ', first, size)
    entries = (directory('Root Entry', 5, 1, end, 0) + directory('Workbook', 2, free, 1, 4096)).ljust(512, b'\0')
    chain = [end] + list(range(2, 9)) + [end, fat] + [free] * 118
    return header + entries + stream + struct.pack('<128I', *chain)


class SpreadsheetTests(unittest.TestCase):
    def extract(self, raw, mime='text/csv', maximum=64000):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d) / 'source.bin'
            path.write_bytes(raw)
            return sheet.extract(path, mime, maximum)

    def test_csv_bom_delimiters_newlines_and_literal_precision(self):
        for delimiter in [',', ';', '\t', '|']:
            data = ('\ufeffname' + delimiter + 'value\n"line\nquoted"' + delimiter + '"1.234,56"\n').encode()
            result = self.extract(data)
            self.assertEqual('ready', result['status'])
            rows = [json.loads(line) for p in result['pages'] for line in p['text'].splitlines()]
            self.assertEqual('line\nquoted', rows[1]['cells'][0]['value'])
            self.assertEqual('1.234,56', rows[1]['cells'][1]['value'])
            self.assertFalse(rows[1]['cells'][1]['locale_inferred'])
            self.assertEqual(2, result['page_results'][0]['row_end'])

    def test_csv_formula_is_inert_and_long_rows_keep_all_text(self):
        value = '=' + 'x' * 8000
        result = self.extract(('label,value\nformula,' + value).encode())
        self.assertEqual('ready', result['status'])
        text = ''.join(p['text'] for p in result['pages'])
        self.assertIn(value, text)
        self.assertFalse(result['spreadsheet']['aggregate_verified'])
        self.assertTrue(all(len(p['text']) <= 6000 for p in result['pages']))

    def test_limits_are_partial_not_silent_complete(self):
        # Budget retains a usable header prefix before stopping subsequent rows.
        result = self.extract(b'Name,Value\nA,100\nB,200\n', maximum=500)
        self.assertEqual('partial', result['status'])
        self.assertFalse(result['spreadsheet']['complete_cell_extraction'])
        self.assertIn('spreadsheet_character_limit', result['spreadsheet']['limitations'])
        with patch.dict(sheet.CAPS, {'rows': 1}):
            result = self.extract(b'name,value\nA,1\n')
            self.assertEqual('spreadsheet_row_limit', result['reason'])

    def test_xlsx_multisheet_raw_decimal_and_formula_cache(self):
        data = xlsx('<c r="A1"><v>9007199254740993.01</v></c><c r="B1"><f>SUM(A1,2)</f><v>9007199254740995.01</v></c>', sheets=2)
        result = self.extract(data, list(sheet.MIMES)[2])
        self.assertEqual('ready', result['status'])
        self.assertEqual(2, len(result['spreadsheet']['sheets']))
        row = json.loads(result['pages'][0]['text'])
        self.assertEqual('9007199254740993.01', row['cells'][0]['raw_decimal'])
        self.assertFalse(row['cells'][1]['formula_executed'])
        self.assertEqual('SUM(A1,2)', row['cells'][1]['formula'])
        self.assertEqual('unverified', row['cells'][1]['cache_freshness'])

    def test_xlsx_formula_without_cache_is_explicitly_partial(self):
        result = self.extract(xlsx('<c r="A1"><f>1+1</f></c>'), list(sheet.MIMES)[2])
        self.assertEqual('partial', result['status'])
        self.assertEqual('spreadsheet_formula_cache_missing', result['reason'])

    def test_external_link_entity_archive_and_mislabeled_file_are_refused(self):
        with self.assertRaisesRegex(ValueError, 'spreadsheet_active_or_external_content'):
            self.extract(xlsx(external=True), list(sheet.MIMES)[2])
        with self.assertRaises(Exception):
            self.extract(b'not a workbook', list(sheet.MIMES)[2])
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / 'bomb.xlsx'
            with zipfile.ZipFile(p, 'w', zipfile.ZIP_DEFLATED) as z:
                z.writestr('xl/workbook.xml', b'x' * 100000)
            with self.assertRaisesRegex(ValueError, 'spreadsheet_archive_limit'):
                sheet.admit_xlsx(p, sheet.Output(64000))

    def test_shared_formula_provenance_booleans_styles_and_segment_partial(self):
        raw = xlsx('<c r="A1"><f t="array" ref="A1:A2">1+1</f><v>2</v></c><c r="B1" t="b"><v>0</v></c><c r="C1"><f t="shared" si="7" ref="C1:C2"/><v>2</v></c>')
        result = self.extract(raw, list(sheet.MIMES)[2])
        self.assertEqual('partial', result['status'])
        cells = json.loads(result['pages'][0]['text'])['cells']
        self.assertEqual({'ref': 'A1:A2'}, cells[0]['formula_attributes'])
        self.assertIs(False, cells[1]['value'])
        self.assertEqual('0', cells[1]['raw_value'])
        self.assertFalse(cells[2]['formula_expression_available'])
        self.assertTrue(cells[2]['unexpanded_formula_expression'])
        self.assertEqual({'si': '7', 'ref': 'C1:C2'}, cells[2]['formula_attributes'])
        self.assertIn('spreadsheet_formula_expression_unexpanded', result['spreadsheet']['limitations'])
        with self.assertRaisesRegex(ValueError, 'spreadsheet_invalid_format'):
            self.extract(xlsx('<c r="A1" s="1"><v>2</v></c>'), list(sheet.MIMES)[2])
        with patch.dict(sheet.CAPS, {'segments': 1}):
            result = self.extract(('Name,Value\nA,' + 'x' * 15000).encode())
            self.assertEqual('partial', result['status'])
            self.assertEqual(1, len(result['pages']))
            self.assertEqual('spreadsheet_segment_limit', result['reason'])
            self.assertFalse(result['spreadsheet']['complete_cell_extraction'])

    def test_xls_real_biff_binary_precision_and_no_formula_text_claim(self):
        result = self.extract(xls(), 'application/vnd.ms-excel')
        self.assertEqual('ready', result['status'])
        row = json.loads(result['pages'][0]['text'])
        self.assertEqual('1.25', row['cells'][0]['value'])
        self.assertEqual(float(1.25).hex(), row['cells'][0]['binary64_hex'])
        self.assertEqual('unavailable_cached_results_only', result['spreadsheet']['xls_formula_text'])


if __name__ == '__main__':
    unittest.main()
