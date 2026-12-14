"""Outstanding release bounds only; the eight accepted reader cases are not run."""
import hashlib
import importlib.util
import io
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
import uuid
import warnings
import zipfile

import spreadsheet as sheet
from test_spreadsheet import xlsx

MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'


def rewrite(raw, replacements=None, additions=None):
    replacements, additions = replacements or {}, additions or []
    target = io.BytesIO()
    with zipfile.ZipFile(io.BytesIO(raw)) as original, zipfile.ZipFile(target, 'w', zipfile.ZIP_DEFLATED) as out:
        for member in original.infolist():
            value = original.read(member.filename)
            if member.filename in replacements:
                value = replacements[member.filename](value)
            out.writestr(member.filename, value)
        for name, value in additions:
            with warnings.catch_warnings():
                warnings.simplefilter('ignore', UserWarning)
                out.writestr(name, value)
    return target.getvalue()


class SpreadsheetReleaseBoundsTest(unittest.TestCase):
    def parse(self, raw):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / 'SIMULATED.xlsx'
            path.write_bytes(raw)
            return sheet.extract(path, MIME, 64000)

    def test_1900_and_1904_date_epochs_preserve_the_raw_serial(self):
        styles = f'<styleSheet xmlns="{sheet.NS}"><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>'
        for year in (1900, 1904):
            with self.subTest(epoch=year):
                raw = xlsx('<c r="A1" s="1"><v>60.5</v></c>')
                raw = rewrite(raw, {'xl/workbook.xml': lambda b: b.replace(b'<sheets>', (f'<workbookPr date1904="{int(year == 1904)}"/><sheets>').encode())}, [('xl/styles.xml', styles.encode())])
                result = self.parse(raw)
                cell = json.loads(result['pages'][0]['text'])['cells'][0]
                self.assertEqual('date_serial', cell['type'])
                self.assertEqual('60.5', cell['raw_decimal'])
                epoch = result['spreadsheet']['sheets'][0]['date_epoch']
                self.assertTrue(epoch.startswith('1904-01-01') if year == 1904 else epoch.startswith('1899-12-30'))

    def test_dtd_entities_macro_paths_and_duplicate_zip_entries_are_refused(self):
        normal = xlsx()
        variants = [
            rewrite(normal, {'xl/workbook.xml': lambda b: b'<!DOCTYPE workbook [<!ENTITY x "SIMULATED">]>'+b}),
            rewrite(normal, additions=[('xl/vbaProject.bin', b'SIMULATED')]),
            rewrite(normal, additions=[('../SIMULATED.xml', b'data')]),
            rewrite(normal, additions=[('xl/workbook.xml', b'duplicate')]),
        ]
        for raw in variants:
            with self.subTest(bytes=len(raw)):
                with self.assertRaises(Exception):
                    self.parse(raw)

    def test_sheet_limit_reports_partial_coverage_and_retains_valid_prefix(self):
        result = self.parse(xlsx(sheets=33))
        self.assertEqual('partial', result['status'])
        self.assertEqual('spreadsheet_sheet_limit', result['reason'])
        self.assertEqual(33, result['spreadsheet']['declared_sheet_count'])
        self.assertEqual(32, result['spreadsheet']['rows_extracted'])
        self.assertFalse(result['spreadsheet']['complete_cell_extraction'])

    def test_column_limit_does_not_discard_previous_complete_rows(self):
        raw = rewrite(xlsx(), {'xl/worksheets/sheet1.xml': lambda b: b.replace(b'</sheetData>', b'<row r="2"><c r="IW2"><v>1</v></c></row></sheetData>')})
        result = self.parse(raw)
        self.assertEqual('partial', result['status'])
        self.assertEqual('spreadsheet_column_limit', result['reason'])
        self.assertEqual(1, result['spreadsheet']['rows_extracted'])
        self.assertTrue(result['pages'])

    def test_child_failure_frame_does_not_leak_source_paths_or_stack(self):
        value = subprocess.run(['/usr/bin/python3', '-B', '/spreadsheet.py', '/tmp/PRIVATE-SIMULATED-NOT-A-FILE', MIME, '64000'], capture_output=True, timeout=10)
        self.assertEqual(0, value.returncode)
        result = json.loads(value.stdout)
        self.assertEqual('failed', result['status'])
        self.assertEqual([], result['pages'])
        self.assertNotIn(b'PRIVATE-SIMULATED', value.stdout + value.stderr)
        self.assertNotIn(b'Traceback', value.stdout + value.stderr)

    def test_actual_parent_rejects_bad_hash_and_enforces_output_file_limit(self):
        spec = importlib.util.spec_from_file_location('release_parser_parent', Path(__file__).with_name('parser.py'))
        parent = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(parent)
        with tempfile.TemporaryDirectory() as directory:
            base = Path(directory) / str(uuid.uuid4())
            base.with_suffix('.bin').write_bytes(b'a,b\n1,2\n')
            job = base.with_suffix('.job')
            job.write_text(json.dumps({'id':base.name, 'sha256':'0'*64, 'mime':'text/csv'}))
            parent.process(job)
            result = json.loads(base.with_suffix('.result').read_text())
            self.assertEqual('failed', result['status'])
            self.assertEqual([], result['pages'])
            self.assertNotIn(directory, json.dumps(result))
        with self.assertRaises(subprocess.SubprocessError):
            parent.command(['/usr/bin/python3', '-c', 'print("X"*4096)'], file_limit=128)


if __name__ == '__main__':
    unittest.main()
