"""Expanded resource boundaries with original synthetic content; no AI calls."""
import hashlib
import importlib.util
from pathlib import Path
import tempfile
import unittest
from test_parser import pdf

spec = importlib.util.spec_from_file_location('capacity_parser', '/parser.py')
parser = importlib.util.module_from_spec(spec)
spec.loader.exec_module(parser)

class CapacityParserTest(unittest.TestCase):
    def extract(self, data, mime='text/plain'):
        # Fixture input occupies a separate mount, like production /exchange;
        # parser working files retain the production 32-MiB /tmp bound.
        with tempfile.TemporaryDirectory(dir='/fixtures') as directory:
            path = Path(directory) / 'source.bin'
            path.write_bytes(data)
            return parser.extract(path, {'mime': mime, 'sha256': hashlib.sha256(data).hexdigest()})

    def test_five_million_characters_and_explicit_overflow(self):
        data = ('x' * 4999975 + ' FIMCAPACIDADE total 731.').encode()
        data += b' ' * (5000000 - len(data))
        result = self.extract(data)
        self.assertEqual('ready', result['status'])
        self.assertEqual(5000000, sum(len(p['text']) for p in result['pages']))
        self.assertIn('731', result['pages'][-1]['text'])
        rejected = self.extract(data + b'x')
        self.assertEqual('extracted_character_limit', rejected['reason'])
        self.assertEqual([], rejected['pages'])

    def test_multibyte_bytes_and_characters_are_separate(self):
        result = self.extract(('á' * 2621440).encode())  # Exactly 5 MiB UTF-8.
        self.assertEqual('ready', result['status'])
        self.assertEqual(2621440, sum(len(p['text']) for p in result['pages']))
        with self.assertRaises(ValueError):
            self.extract(b'x' * (5242880 + 1))

    def test_pdf_50_mib_500_pages_and_rejections(self):
        data = pdf(['Native synthetic page'] * 499 + ['PDFTAILCAPACIDADE total 827'])
        data += b' ' * (52428800 - len(data))
        result = self.extract(data, 'application/pdf')
        self.assertEqual('ready', result['status'])
        self.assertEqual(500, result['page_count'])
        self.assertIn('827', result['pages'][-1]['text'])
        with self.assertRaises(ValueError):
            self.extract(data + b'x', 'application/pdf')
        with self.assertRaises(ValueError):
            self.extract(pdf(['Native synthetic page'] * 501), 'application/pdf')

if __name__ == '__main__':
    unittest.main()
