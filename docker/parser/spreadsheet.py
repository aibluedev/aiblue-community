"""Bounded data-only spreadsheet branch of the existing isolated source parser.

Only the fixed parser parent invokes this child. No evaluation, writes to source,
network, external links, macros, locale guessing, or workbook-wide calculations.
"""
import csv
import hashlib
import io
import json
import math
import os
from pathlib import Path, PurePosixPath
import posixpath
import re
import resource
import signal
import sys
import time
import zipfile

MIMES = {'text/csv': 'csv', 'application/vnd.ms-excel': 'xls',
         'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'xlsx'}
CAPS = {'input_bytes': 5 * 1024**2, 'sheets': 32, 'rows': 10000, 'columns': 256, 'cells': 100000,
        'characters': 500000, 'segments': 512, 'field_characters': 32768,
        'zip_members': 256, 'zip_unpacked_bytes': 32 * 1024**2,
        'zip_member_bytes': 8 * 1024**2, 'zip_ratio': 200, 'xml_elements': 300000}
NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main'
REL = 'http://schemas.openxmlformats.org/package/2006/relationships'
RID = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships'
CELL = re.compile(r'^([A-Z]{1,3})([1-9][0-9]{0,6})$')
NUMERIC = re.compile(r'^[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[Ee][+-]?[0-9]+)?$')


class Incomplete(Exception):
    pass


def clean_text(value):
    if not isinstance(value, str) or len(value) > CAPS['field_characters']:
        raise Incomplete('spreadsheet_cell_limit')
    if any(ord(c) < 32 and c not in '\r\n\t' for c in value):
        raise ValueError('spreadsheet_invalid_format')
    return value


def col_index(letters):
    value = 0
    for c in letters:
        value = value * 26 + ord(c) - 64
    return value


def column(number):
    value = ''
    while number:
        number, digit = divmod(number - 1, 26)
        value = chr(65 + digit) + value
    return value


class Output:
    def __init__(self, maximum):
        self.maximum = min(maximum, CAPS['characters'])
        self.pages, self.sheets, self.reasons = [], [], []
        self.declared_sheets = None
        self.characters = self.rows = self.cells = self.formula_missing = self.formula_unexpanded = 0
        self.pending, self.reference = '', None
        self.deadline = time.monotonic() + 50

    def check(self):
        if time.monotonic() >= self.deadline:
            raise Incomplete('spreadsheet_time_limit')

    def flush(self):
        if self.pending:
            if len(self.pages) >= CAPS['segments']:
                raise Incomplete('spreadsheet_segment_limit')
            self.pages.append({'page': len(self.pages) + 1, 'text': self.pending,
                               'reference': dict(self.reference)})
            self.pending, self.reference = '', None

    def row(self, sheet, name, number, cells):
        self.check()
        if self.rows >= CAPS['rows'] or number > 1048576:
            raise Incomplete('spreadsheet_row_limit')
        if len(cells) > CAPS['columns'] or any(col_index(CELL.fullmatch(c['cell'])[1]) > CAPS['columns'] for c in cells):
            raise Incomplete('spreadsheet_column_limit')
        if self.cells + len(cells) > CAPS['cells']:
            raise Incomplete('spreadsheet_cell_limit')
        # The first row remains data; it is only a possible header, never inferred.
        line = json.dumps({'sheet': name, 'sheet_index': sheet, 'row': number,
                           'possible_header': number == 1, 'cells': cells},
                          ensure_ascii=False, separators=(',', ':')) + '\n'
        if self.characters + len(line) > self.maximum:
            raise Incomplete('spreadsheet_character_limit')
        if self.reference and self.reference['sheet_index'] != sheet:
            self.flush()
        # Fragment long rows without losing data; every fragment retains row refs.
        for start in range(0, len(line), 6000):
            fragment = line[start:start + 6000]
            if self.pending and len(self.pending) + len(fragment) > 6000:
                self.flush()
            if not self.reference:
                self.reference = {'sheet_index': sheet, 'sheet': name, 'row_start': number,
                                  'row_end': number, 'column_start': cells[0]['cell'] if cells else None,
                                  'column_end': cells[-1]['cell'] if cells else None}
            self.reference['row_end'] = number
            self.reference['column_end'] = cells[-1]['cell'] if cells else None
            self.pending += fragment
        self.characters += len(line)
        self.rows += 1
        self.cells += len(cells)

    def result(self, format_name, source_sha):
        try:
            self.flush()
        except Incomplete as failure:
            # Keep already emitted valid ranges; an over-budget pending segment
            # must not erase the complete prefix after the original limit caught.
            self.reasons.append(str(failure))
            self.pending, self.reference = '', None
        if self.formula_unexpanded:
            self.reasons.append('spreadsheet_formula_expression_unexpanded')
        if self.formula_missing:
            self.reasons.append('spreadsheet_formula_cache_missing')
        reasons = list(dict.fromkeys(self.reasons))
        usable = bool(self.pages)
        return {'status': 'partial' if usable and reasons else ('ready' if usable else 'failed'),
                'reason': reasons[0] if reasons else (None if usable else 'spreadsheet_empty'),
                'source_sha256': source_sha, 'spreadsheet_parser': 'bounded-spreadsheet-v1', 'page_unit': 'spreadsheet_row_range',
                'verified_page_mapping': False, 'page_count': len(self.pages), 'pages': self.pages,
                'page_results': [{'page': p['page'], 'method': 'spreadsheet_data',
                                  'status': 'text_extracted', **p['reference']} for p in self.pages],
                'spreadsheet': {'format': format_name, 'sheets': self.sheets, 'declared_sheet_count': self.declared_sheets, 'rows_extracted': self.rows,
                                'cells_extracted': self.cells, 'complete_cell_extraction': usable and not reasons,
                                'limits': {**CAPS, 'characters': self.maximum}, 'limitations': reasons,
                                'formula_cells_without_cache': self.formula_missing,
                                'unexpanded_formula_expressions': self.formula_unexpanded,
                                'text_characters_decoded': self.characters,
                                'text_characters_emitted': sum(len(p['text']) for p in self.pages),
                                'count_meaning': 'decoded rows/cells; emitted ranges and completeness determine available text',
                                'formula_policy': 'literal_and_stored_cache_only_never_calculated',
                                'xls_formula_text': 'unavailable_cached_results_only' if format_name == 'xls' else 'not_applicable',
                                'numeric_policy': 'raw_xml_decimal_or_exact_xls_binary64; CSV_literal_strings',
                                'date_policy': 'preserve_raw_serial_and_epoch_no_locale_guess',
                                'uninterpreted': ['charts', 'images', 'macros', 'visual_layout', 'external_links'],
                                'model_analysis_verified': False, 'aggregate_verified': False},
                'warning': 'Cell extraction is not model-context coverage or verified calculation. Formulas are inert; cached results may be missing or stale. CSV numeric/date locale is not inferred. Charts/images/macros are not interpreted. No whole-workbook aggregate is established.'}


def read_csv(path, out):
    # UTF-8 BOM is a signature, not the first header's content.
    with path.open(encoding='utf-8-sig', newline='') as handle:
        sample = handle.read(16384)
        if '\0' in sample:
            raise ValueError('spreadsheet_invalid_format')
        try:
            dialect = csv.Sniffer().sniff(sample, delimiters=',;\t|')
        except csv.Error:
            # A one-column file needs no guessed delimiter; otherwise fail closed.
            if any(delimiter in sample for delimiter in ',;\t|'):
                raise ValueError('spreadsheet_csv_dialect_unverifiable') from None
            dialect = csv.excel
        handle.seek(0)
        csv.field_size_limit(CAPS['field_characters'])
        out.declared_sheets = 1
        out.sheets.append({'index': 1, 'name': 'CSV', 'visibility': 'not_applicable',
                           'delimiter': dialect.delimiter, 'row_count': None, 'header_inferred': False})
        for number, values in enumerate(csv.reader(handle, dialect=dialect, strict=True), 1):
            if len(values) > CAPS['columns']:
                raise Incomplete('spreadsheet_column_limit')
            cells = [{'cell': column(i + 1) + str(number), 'type': 'text',
                      'value': clean_text(v), 'locale_inferred': False} for i, v in enumerate(values)]
            out.row(1, 'CSV', number, cells)


def xml_root(archive, name):
    from defusedxml import ElementTree as SafeET
    raw = archive.read(name)
    return SafeET.fromstring(raw, forbid_dtd=True, forbid_entities=True, forbid_external=True)


def admit_xlsx(path, out):
    from defusedxml import ElementTree as SafeET
    archive = zipfile.ZipFile(path)
    total, names, elements = 0, set(), 0
    try:
        if len(archive.infolist()) > CAPS['zip_members']:
            raise ValueError('spreadsheet_archive_limit')
        for info in archive.infolist():
            out.check()
            name = info.filename
            if name in names or '\\' in name or name.startswith('/') or '..' in PurePosixPath(name).parts or ':' in name or (info.external_attr >> 16) & 0o170000 == 0o120000:
                raise ValueError('spreadsheet_invalid_format')
            names.add(name)
            if info.flag_bits & 1:
                raise ValueError('spreadsheet_encrypted_not_supported')
            if info.compress_type not in [zipfile.ZIP_STORED, zipfile.ZIP_DEFLATED]:
                raise ValueError('spreadsheet_invalid_format')
            total += info.file_size
            if total > CAPS['zip_unpacked_bytes'] or info.file_size > CAPS['zip_member_bytes'] or info.file_size > max(1, info.compress_size) * CAPS['zip_ratio']:
                raise ValueError('spreadsheet_archive_limit')
            if any(part in name.lower() for part in ['vbaproject', 'activex/', 'embeddings/', 'externallinks/', 'macrosheets/']) or name.lower().endswith('.bin'):
                raise ValueError('spreadsheet_active_or_external_content')
            if name.endswith(('.xml', '.rels')):
                with archive.open(info) as stream:
                    for _, element in SafeET.iterparse(stream, events=('end',), forbid_dtd=True, forbid_entities=True, forbid_external=True):
                        out.check()
                        elements += 1
                        if elements > CAPS['xml_elements']:
                            raise ValueError('spreadsheet_archive_limit')
                        if element.tag.endswith('}Relationship') and element.get('TargetMode', '').lower() == 'external':
                            raise ValueError('spreadsheet_active_or_external_content')
                        element.clear()
        if not {'[Content_Types].xml', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels'} <= names:
            raise ValueError('spreadsheet_invalid_format')
        for node in xml_root(archive, '[Content_Types].xml'):
            if 'macroEnabled' in node.get('ContentType', ''):
                raise ValueError('spreadsheet_active_or_external_content')
        return archive
    except Exception:
        archive.close()
        raise


def read_xlsx(path, out):
    # openpyxl validates the workbook using its licensed read-only implementation.
    # Raw XML values below avoid its automatic float/date conversions losing data.
    # Force the installed hardened XML reader; do not opportunistically use lxml.
    os.environ['OPENPYXL_LXML'] = 'False'
    os.environ['OPENPYXL_DEFUSEDXML'] = 'True'
    from openpyxl import load_workbook
    from openpyxl.styles.numbers import BUILTIN_FORMATS, is_date_format
    from defusedxml import ElementTree as SafeET
    with admit_xlsx(path, out) as archive, path.open('rb') as handle:
        book = load_workbook(handle, read_only=True, data_only=True, keep_links=False, keep_vba=False)
        try:
            root = xml_root(archive, 'xl/workbook.xml')
            relationships = {r.get('Id'): r for r in xml_root(archive, 'xl/_rels/workbook.xml.rels')}
            formats, styles = {}, []
            if 'xl/styles.xml' in archive.namelist():
                style_root = xml_root(archive, 'xl/styles.xml')
                formats = {int(n.get('numFmtId')): n.get('formatCode', '') for n in style_root.findall(f'{{{NS}}}numFmts/{{{NS}}}numFmt')}
                styles = [int(n.get('numFmtId', '0')) for n in style_root.findall(f'{{{NS}}}cellXfs/{{{NS}}}xf')]
            strings = []
            if 'xl/sharedStrings.xml' in archive.namelist():
                shared = xml_root(archive, 'xl/sharedStrings.xml')
                for si in shared:
                    strings.append(clean_text(''.join(t.text or '' for t in si.iter(f'{{{NS}}}t'))))
                    if len(strings) > CAPS['cells']:
                        raise ValueError('spreadsheet_archive_limit')
            sheets = root.findall(f'{{{NS}}}sheets/{{{NS}}}sheet')
            if len(sheets) != len(book.sheetnames) or not sheets:
                raise ValueError('spreadsheet_invalid_format')
            out.declared_sheets = len(sheets)
            for index, sheet in enumerate(sheets, 1):
                name = clean_text(sheet.get('name', ''))
                if len(name) > 128:
                    raise ValueError('spreadsheet_invalid_format')
                out.sheets.append({'index': index, 'name': name, 'visibility': sheet.get('state', 'visible'),
                                   'row_count': None, 'header_inferred': False, 'date_epoch': book.epoch.isoformat()})
                if index > CAPS['sheets']:
                    raise Incomplete('spreadsheet_sheet_limit')
                rel = relationships.get(sheet.get(f'{{{RID}}}id'))
                if rel is None or not rel.get('Type', '').endswith('/worksheet'):
                    raise ValueError('spreadsheet_invalid_format')
                target = rel.get('Target', '')
                if '\\' in target or ':' in target:
                    raise ValueError('spreadsheet_active_or_external_content')
                member = posixpath.normpath(target.lstrip('/') if target.startswith('/') else 'xl/' + target)
                if not member.startswith('xl/worksheets/') or member not in archive.namelist():
                    raise ValueError('spreadsheet_invalid_format')
                previous = 0
                with archive.open(member) as stream:
                    for _, row in SafeET.iterparse(stream, events=('end',), forbid_dtd=True, forbid_entities=True, forbid_external=True):
                        out.check()
                        if row.tag != f'{{{NS}}}row':
                            continue
                        number = int(row.get('r', '0'))
                        if not previous < number <= 1048576:
                            raise ValueError('spreadsheet_invalid_format')
                        previous = number
                        cells, last_column = [], 0
                        for cell in row.findall(f'{{{NS}}}c'):
                            address = cell.get('r', '')
                            match = CELL.fullmatch(address)
                            if not match or int(match[2]) != number or col_index(match[1]) <= last_column:
                                raise ValueError('spreadsheet_invalid_format')
                            last_column = col_index(match[1])
                            if last_column > CAPS['columns']:
                                raise Incomplete('spreadsheet_column_limit')
                            kind = cell.get('t', 'n')
                            style = int(cell.get('s', '0'))
                            if style < 0 or (styles and style >= len(styles)) or (not styles and style != 0):
                                raise ValueError('spreadsheet_invalid_format')
                            raw = cell.findtext(f'{{{NS}}}v')
                            item = {'cell': address, 'type': {'n': 'empty', 'b': 'boolean', 'e': 'error', 'd': 'iso_date_literal', 'str': 'text'}.get(kind, kind), 'value': raw}
                            if kind == 'b':
                                if raw not in [None, '0', '1']:
                                    raise ValueError('spreadsheet_invalid_format')
                                item['raw_value'] = raw
                                item['value'] = None if raw is None else raw == '1'
                            if kind == 's':
                                string_index = int(raw)
                                if not 0 <= string_index < len(strings):
                                    raise ValueError('spreadsheet_invalid_format')
                                item['type'], item['value'] = 'text', strings[string_index]
                            elif kind == 'inlineStr':
                                item['type'], item['value'] = 'text', clean_text(''.join(n.text or '' for n in cell.iter(f'{{{NS}}}t')))
                            elif kind == 'n' and raw is not None:
                                if not NUMERIC.fullmatch(raw):
                                    raise ValueError('spreadsheet_invalid_format')
                                fmt = styles[style] if style < len(styles) else 0
                                item['type'] = 'date_serial' if is_date_format(formats.get(fmt, BUILTIN_FORMATS.get(fmt, ''))) else 'number'
                                item['raw_decimal'] = raw
                            elif kind not in ['n', 'b', 'e', 'd', 'str']:
                                raise ValueError('spreadsheet_invalid_format')
                            if isinstance(item['value'], str):
                                item['value'] = clean_text(item['value'])
                            formula = cell.find(f'{{{NS}}}f')
                            if formula is not None:
                                item.update({'formula': clean_text(formula.text or ''), 'formula_executed': False,
                                             'formula_kind': formula.get('t', 'normal'),
                                             'formula_attributes': {key: clean_text(formula.get(key)) for key in ['si', 'ref'] if formula.get(key) is not None},
                                             'formula_expression_available': bool(formula.text),
                                             'unexpanded_formula_expression': not bool(formula.text),
                                             'stored_cache': item['value'],
                                             'cache_freshness': 'unverified'})
                                if not formula.text:
                                    out.formula_unexpanded += 1
                                if raw is None:
                                    out.formula_missing += 1
                            cells.append(item)
                        out.row(index, name, number, cells)
                        row.clear()
                out.flush()
                out.sheets[-1]['row_count'] = previous
        finally:
            book.close()


def read_xls(path, out):
    import xlrd
    if path.read_bytes()[:8] != b'\xd0\xcf\x11\xe0\xa1\xb1\x1a\xe1':
        raise ValueError('spreadsheet_invalid_format')
    # xlrd reads BIFF stored cell/formula results only. It never evaluates macros,
    # formulas or links; formula text/provenance cannot be recovered by this API.
    with open(os.devnull, 'w') as quiet:
        book = xlrd.open_workbook(str(path), on_demand=True, ragged_rows=True,
                                  formatting_info=False, logfile=quiet, ignore_workbook_corruption=False)
    try:
        out.declared_sheets = book.nsheets
        for index in range(book.nsheets):
            if index >= CAPS['sheets']:
                raise Incomplete('spreadsheet_sheet_limit')
            sheet = book.sheet_by_index(index)
            out.sheets.append({'index': index + 1, 'name': clean_text(sheet.name),
                               'visibility': sheet.visibility, 'row_count': sheet.nrows,
                               'header_inferred': False, 'date_epoch': '1904' if book.datemode else '1900',
                               'formula_provenance': 'cached_results_only_formula_text_unavailable'})
            for number in range(sheet.nrows):
                out.check()
                if sheet.row_len(number) > CAPS['columns']:
                    raise Incomplete('spreadsheet_column_limit')
                cells = []
                for c in range(sheet.row_len(number)):
                    cell = sheet.cell(number, c)
                    item = {'cell': column(c + 1) + str(number + 1), 'type': {0: 'empty', 1: 'text', 2: 'number', 3: 'date_serial', 4: 'boolean', 5: 'error', 6: 'blank'}.get(cell.ctype, 'unknown'),
                            'value': cell.value, 'formula_provenance': 'not_available'}
                    if cell.ctype in [xlrd.XL_CELL_NUMBER, xlrd.XL_CELL_DATE]:
                        if not math.isfinite(cell.value):
                            raise ValueError('spreadsheet_invalid_format')
                        item.update({'type': 'date_serial' if cell.ctype == xlrd.XL_CELL_DATE else 'number',
                                     'value': repr(cell.value), 'binary64_hex': cell.value.hex()})
                    elif cell.ctype == xlrd.XL_CELL_BOOLEAN:
                        item['value'] = bool(cell.value)
                    elif cell.ctype == xlrd.XL_CELL_ERROR:
                        item['value'] = xlrd.error_text_from_code.get(cell.value, 'unknown_excel_error')
                    elif isinstance(cell.value, str):
                        item['value'] = clean_text(cell.value)
                    cells.append(item)
                out.row(index + 1, sheet.name, number + 1, cells)
            out.flush()
            book.unload_sheet(index)
    finally:
        book.release_resources()


def extract(path, mime, maximum):
    out = Output(maximum)
    if path.is_symlink() or path.stat().st_size > CAPS['input_bytes']:
        raise ValueError('spreadsheet_input_limit')
    try:
        if mime not in MIMES:
            raise ValueError('spreadsheet_invalid_format')
        {'csv': read_csv, 'xls': read_xls, 'xlsx': read_xlsx}[MIMES[mime]](path, out)
    except Incomplete as failure:
        out.reasons.append(str(failure))
    return out.result(MIMES[mime], hashlib.sha256(path.read_bytes()).hexdigest())


def main():
    maximum = int(sys.argv[3])
    resource.setrlimit(resource.RLIMIT_AS, (640 * 1024**2, 640 * 1024**2))
    resource.setrlimit(resource.RLIMIT_CPU, (120, 120))
    # The parent may impose a tighter hard output cap; a child must never raise it.
    _, inherited_hard = resource.getrlimit(resource.RLIMIT_FSIZE)
    file_limit = maximum * 4 + 1024**2
    if inherited_hard != resource.RLIM_INFINITY:
        file_limit = min(file_limit, inherited_hard)
    resource.setrlimit(resource.RLIMIT_FSIZE, (file_limit, file_limit))
    signal.alarm(55)
    # All reader exceptions are bounded/sanitized. Never export stack/content/path.
    try:
        path = Path(sys.argv[1])
        if path.is_symlink() or not path.is_file():
            raise ValueError('spreadsheet_invalid_format')
        result = extract(path, sys.argv[2], maximum)
    except Exception as error:
        reason = str(error) if isinstance(error, ValueError) and re.fullmatch(r'spreadsheet_[a-z_]+', str(error)) else 'spreadsheet_invalid_or_limit'
        result = {'status': 'failed', 'reason': reason, 'pages': [], 'page_unit': 'spreadsheet_row_range', 'verified_page_mapping': False}
    sys.stdout.write(json.dumps(result, ensure_ascii=False))


if __name__ == '__main__':
    main()
