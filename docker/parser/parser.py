"""Private bounded extraction. Offline OCR and bounded text extraction; no credentials or networking."""
import hashlib
import json
import os
from pathlib import Path
import re
import resource
import subprocess
import time
import tempfile
import warnings
import math
import xml.etree.ElementTree as ET
from PIL import Image
Image.MAX_IMAGE_PIXELS = 12000000
warnings.simplefilter("error", Image.DecompressionBombWarning)

ROOT = Path('/exchange')

PDF_BYTES = int(os.environ.get('SOURCE_PDF_BYTES', 50 * 1024**2))
TEXT_BYTES = int(os.environ.get('SOURCE_TEXT_BYTES', 5 * 1024**2))
PDF_PAGES = int(os.environ.get('SOURCE_PDF_PAGES', 500))
CHARACTERS = int(os.environ.get('SOURCE_EXTRACTED_CHARACTERS', 5000000))
if os.environ.get('SOURCE_CAPACITY_ENABLED', 'false').lower() != 'true':
    PDF_BYTES, TEXT_BYTES, PDF_PAGES, CHARACTERS = 5242880, 128000, 32, 64000
OUTPUT_BYTES = CHARACTERS * 4 + PDF_PAGES * 100 + 65536
PDF_FAILURES = {'active_pdf_not_supported', 'encrypted_or_invalid_pdf', 'pdf_structure_unverifiable',
                'pdf_structure_limit', 'pdf_page_limit', 'pdf_page_coverage_unverifiable'}

def limits(file_limit=OUTPUT_BYTES):
    resource.setrlimit(resource.RLIMIT_AS, (640 * 1024**2, 640 * 1024**2))
    resource.setrlimit(resource.RLIMIT_CPU, (120, 120))
    resource.setrlimit(resource.RLIMIT_FSIZE, (file_limit, file_limit))

DEADLINE = None

def command(args, *, file_limit=OUTPUT_BYTES):
    # Spool into bounded tmpfs rather than collecting unbounded subprocess output.
    import tempfile
    with tempfile.TemporaryFile() as output:
        subprocess.run(args, stdout=output, stderr=subprocess.DEVNULL, timeout=max(1, min(60, (DEADLINE or (time.monotonic() + 180)) - time.monotonic())), check=True, preexec_fn=lambda: limits(file_limit))
        output.seek(0)
        raw = output.read(OUTPUT_BYTES + 1)
    if len(raw) > OUTPUT_BYTES:
        raise ValueError('parser_output_limit')
    return raw.decode('utf-8', errors='strict')

def ocr(path):
    with Image.open(path) as image:
        if image.format not in ('JPEG', 'PNG', 'WEBP') or getattr(image, 'n_frames', 1) != 1:
            raise ValueError('unsupported_or_animated_image')
        if image.width > 8000 or image.height > 8000 or image.width * image.height > 12000000:
            raise ValueError('image_dimension_limit')
        image.load()
        with tempfile.TemporaryDirectory() as directory:
            clean = Path(directory) / 'image.png'
            image.convert('RGB').save(clean)
            return command(['tesseract', str(clean), 'stdout', '-l', 'por+eng', '--psm', '11']).strip()

def image_regions(path, count):
    """Visible raster rectangles only. OCR rendered crops, never hidden raw image pixels.

    Geometry failure falls back to full-page OCR rather than silently dropping visuals.
    No cross-job/source/tenant cache; geometry and crop cache exist only in extract().
    """
    with tempfile.TemporaryDirectory() as directory:
        raw = command(['pdftohtml', '-xml', '-stdout', '-zoom', '1', str(path), str(Path(directory) / 'geometry')])
        root = ET.fromstring(raw)
    geometry = {}
    for page in root.findall('page'):
        number = int(page.attrib['number'])
        width, height = float(page.attrib['width']), float(page.attrib['height'])
        if not 1 <= number <= count or not all(math.isfinite(v) and 0 < v <= 100000 for v in (width, height)):
            raise ValueError('image_geometry_invalid')
        rectangles = []
        for image in page.findall('image'):
            values = [float(image.attrib[k]) for k in ['left', 'top', 'width', 'height']]
            if not all(math.isfinite(v) and abs(v) <= 100000 for v in values) or values[2] <= 0 or values[3] <= 0:
                raise ValueError('image_geometry_invalid')
            rectangles.append(values)
        geometry[number] = (width, height, rectangles)
    return geometry


def supplement(native, recognized):
    """Remove only normalized OCR lines already present in this page's native text."""
    normalize = lambda t: ' '.join(re.findall(r'\w+', t.casefold()))
    original = normalize(native)
    seen, lines = set(), []
    for line in recognized.splitlines():
        key = normalize(line)
        if key and key not in seen and key not in original:
            seen.add(key)
            lines.append(line)
    return '\n'.join(lines)


def page_ocr(path, page, native, geometry, cache, budget):
    with tempfile.TemporaryDirectory() as directory:
        prefix = str(Path(directory) / 'page')
        command(['pdftoppm', '-f', str(page), '-l', str(page), '-singlefile', '-scale-to', '2400', '-png', str(path), prefix])
        with Image.open(prefix + '.png') as opened:
            opened.load()
            image = opened.convert('RGB')
        try:
            if not native.strip() and all(lo >= 254 for lo, hi in image.getextrema()):
                return '', 'blank', 0, 0
            boxes = [(0, 0, image.width, image.height)]
            method = 'page_ocr'
            if native.strip() and geometry and geometry[2]:
                w, h, rectangles = geometry
                if len(rectangles) > 64:
                    raise ValueError('ocr_region_limit')
                boxes = []
                for left, top, width, height in rectangles:
                    box = (max(0, math.floor(left * image.width / w) - 2), max(0, math.floor(top * image.height / h) - 2), min(image.width, math.ceil((left + width) * image.width / w) + 2), min(image.height, math.ceil((top + height) * image.height / h) + 2))
                    if box[2] > box[0] and box[3] > box[1]:
                        boxes.append(box)
                method = 'native_text_and_image_region_ocr'
            recognized, reused = [], 0
            for i, box in enumerate(boxes):
                if time.monotonic() >= DEADLINE:
                    raise ValueError('ocr_time_limit')
                crop = image.crop(box)
                try:
                    key = hashlib.sha256(str(crop.size).encode() + crop.tobytes()).hexdigest()
                    if key in cache:
                        recognized.append(cache[key]); reused += 1
                        continue
                    if budget['calls'] >= 128:
                        raise ValueError('ocr_region_limit')
                    budget['calls'] += 1
                    file = Path(directory) / ('region-%d.png' % i)
                    crop.save(file)
                    text = ocr(file)
                    cache[key] = text
                    recognized.append(text)
                finally:
                    crop.close()
            raw = '\n'.join(recognized)
            return supplement(native, raw) if native.strip() else raw, method, len(raw), reused
        finally:
            image.close()


def extraction_failure(error):
    if isinstance(error, subprocess.TimeoutExpired):
        return 'ocr_time_limit'
    if isinstance(error, (Image.DecompressionBombError, Image.DecompressionBombWarning)):
        return 'image_dimension_limit'
    if isinstance(error, ValueError) and str(error) in ['ocr_time_limit', 'ocr_region_limit', 'image_dimension_limit', 'parser_output_limit']:
        return str(error)
    return 'ocr_processing_failed'

def extract(path, request):
    global DEADLINE
    DEADLINE = time.monotonic() + 180
    maximum = 24000000 if request['mime'].startswith('audio/') else (5242880 if request['mime'].startswith('image/') else (PDF_BYTES if request['mime'] == 'application/pdf' else TEXT_BYTES))
    if path.is_symlink() or path.stat().st_size > maximum:
        raise ValueError('invalid_size_or_path')
    raw = path.read_bytes()
    if hashlib.sha256(raw).hexdigest() != request['sha256']:
        raise ValueError('source_digest_mismatch')
    if request['mime'] in ('text/csv', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'):
        # Same trusted parent, fixed child and inherited RLIMIT/time/output bounds.
        return json.loads(command(['/usr/bin/python3', '/spreadsheet.py', str(path), request['mime'], str(CHARACTERS)]))
    if request['mime'].startswith('audio/'):
        if not (raw.startswith((b'RIFF', b'OggS', b'\x1aE\xdf\xa3')) or raw[4:8] == b'ftyp'):
            raise ValueError('unsupported_audio_container')
        probe = json.loads(command(['ffprobe', '-v', 'error', '-protocol_whitelist', 'file,pipe', '-show_entries', 'format=duration:stream=codec_type', '-of', 'json', str(path)]))
        duration = float(probe['format']['duration'])
        kinds = [stream['codec_type'] for stream in probe['streams']]
        if not 0 < duration <= 120 or 'audio' not in kinds or 'video' in kinds:
            raise ValueError('audio_duration_or_stream_limit')
        return {'status': 'ready', 'audio_seconds': duration}
    if request['mime'] in ('image/jpeg', 'image/png', 'image/webp'):
        text = ocr(path)
        if len(text) > CHARACTERS:
            raise ValueError('extracted_character_limit')
        return {'status': 'ready' if text else 'failed', 'reason': None if text else 'no_readable_text', 'page_count': 1, 'pages': [{'page': 1, 'text': text}] if text else [], 'ocr': True, 'page_unit': 'image', 'page_results': [{'page': 1, 'method': 'ocr', 'status': 'text_extracted' if text else 'unreadable', 'visual_interpretation': False}], 'warning': 'OCR may miss or misread words. Extraction is not proof of complete visual review.'}
    if request['mime'] == 'application/pdf':
        if not raw.startswith(b'%PDF-'):
            raise ValueError('invalid_pdf')
        with tempfile.TemporaryDirectory(prefix='pdf-extraction-') as directory:
            copy = Path(directory)/'extraction.pdf'
            try:
                admission = json.loads(command(
                    ['/usr/bin/python3', '/pdf_security.py', str(path), str(copy), str(PDF_PAGES)],
                    file_limit=PDF_BYTES,
                ))
            except (ValueError, OSError, subprocess.SubprocessError):
                raise ValueError('pdf_structure_unverifiable') from None
            reason = admission.get('admission')
            if reason == 'normalized':
                if copy.is_symlink() or not copy.is_file() or copy.stat().st_size > PDF_BYTES:
                    raise ValueError('pdf_structure_unverifiable')
                return extract_pdf(copy)
            if reason != 'safe':
                raise ValueError(reason if reason in PDF_FAILURES else 'pdf_structure_unverifiable')
            return extract_pdf(path)
    if b'\x00' in raw:
        raise ValueError('text_limit_or_binary')
    text = raw.decode('utf-8', errors='strict')
    if any(ord(c) < 32 and c not in '\n\r\t' for c in text):
        raise ValueError('unsupported_control_characters')
    if len(text) > CHARACTERS:
        return {'status': 'failed', 'reason': 'extracted_character_limit', 'observed_characters': len(text), 'pages': [], 'page_count': 0}
    pages = [{'page': i // 6000 + 1, 'text': text[i:i+6000]} for i in range(0, len(text), 6000)]
    return {'status': 'ready' if pages else 'failed', 'reason': None if pages else 'empty_text', 'page_count': len(pages), 'pages': pages, 'page_unit': 'logical_text_segment'}


def extract_pdf(path):
    info = command(['pdfinfo', str(path)])
    match = re.search(r'^Pages:\s+(\d+)', info, re.M)
    if not match or re.search(r'^Encrypted:\s+yes', info, re.M):
        raise ValueError('encrypted_or_invalid_pdf')
    count = int(match[1])
    if not 1 <= count <= PDF_PAGES:
        raise ValueError('pdf_page_limit')
    extracted = command(['pdftotext', '-enc', 'UTF-8', '-layout', str(path), '-'])
    texts = extracted.split('\f')
    if len(texts) == count + 1 and not texts[-1].strip():
        texts.pop()
    if len(texts) != count:
        raise ValueError('pdf_page_coverage_unverifiable')
    image_listing = command(['pdfimages', '-list', str(path)])
    image_pages = {int(n) for n in re.findall(r'^\s*(\d+)\s+\d+\s+(?:image|mask|smask)\s', image_listing, re.M)}
    geometry = {}
    if image_pages:
        try:
            geometry = image_regions(path, count)
        except (ValueError, KeyError, ET.ParseError, OSError, subprocess.SubprocessError):
            geometry = {}  # Preserve the bounded full-page fallback when region coverage is not verifiable.
    page_results, cache, budget = [], {}, {'calls': 0}
    for index in range(count):
        original = texts[index]
        native = bool(original.strip())
        base = {'page': index + 1, 'native_characters': len(original) if native else 0, 'visual_interpretation': False}
        if native and index + 1 not in image_pages:
            page_results.append({**base, 'method': 'native_text', 'status': 'text_extracted', 'state': 'usable_text', 'ocr_status': 'not_required', 'usable_characters': len(original)})
            continue
        try:
            visual, method, recognized, reused = page_ocr(path, index + 1, original, geometry.get(index + 1), cache, budget)
            texts[index] = original + ('\n[OCR page %d; may contain recognition errors]\n' % (index + 1) + visual if native and visual else (visual if not native else ''))
            status = 'text_extracted' if texts[index].strip() else ('blank' if method == 'blank' else 'unreadable')
            page_results.append({**base, 'method': method, 'status': status, 'state': 'usable_text' if status == 'text_extracted' else status, 'ocr_status': 'not_required' if method == 'blank' else ('completed' if visual else 'no_additional_text'), 'ocr_characters_observed': recognized, 'ocr_characters_added': len(visual), 'ocr_cached_regions': reused, 'usable_characters': len(texts[index]) if texts[index].strip() else 0})
        except (ValueError, OSError, subprocess.SubprocessError, Image.DecompressionBombError, Image.DecompressionBombWarning) as error:
            reason = extraction_failure(error)
            page_results.append({**base, 'method': 'native_text_with_incomplete_ocr' if native else 'page_ocr', 'status': 'partial' if native else 'failed', 'state': 'partial' if native else ('ocr_required' if reason in ['ocr_time_limit', 'ocr_region_limit'] else 'failed'), 'ocr_status': 'incomplete', 'reason': reason, 'usable_characters': len(original) if native else 0})
    total = sum(len(t) for t in texts)
    if total > CHARACTERS:
        return {'status': 'failed', 'reason': 'extracted_character_limit', 'observed_characters': total, 'page_count': count, 'pages': []}
    pages = [{'page': n + 1, 'text': text} for n, text in enumerate(texts) if text.strip()]
    missing = [r['page'] for r in page_results if not r['usable_characters'] and r['status'] != 'blank']
    blank = [r['page'] for r in page_results if r['status'] == 'blank']
    visual_incomplete = [r['page'] for r in page_results if r['ocr_status'] == 'incomplete']
    incomplete = bool(missing or visual_incomplete)
    return {'status': ('ready' if pages and not incomplete else ('partial' if pages else 'failed')), 'reason': ('empty_document' if not pages and not missing else ('ocr_incomplete' if visual_incomplete else ('unreadable_pages' if missing else None))), 'page_count': count, 'pages': pages, 'missing_text_pages': missing, 'blank_pages': blank, 'usable_text_pages': [x['page'] for x in pages], 'incomplete_visual_pages': visual_incomplete, 'evaluated_pages': len(page_results), 'ocr_unique_regions': budget['calls'], 'ocr_budget_seconds': 180, 'ocr': bool(image_pages or any(not t.strip() for t in texts)), 'page_results': page_results, 'visual_interpretation': False, 'table_layout_verified': False, 'warning': 'Text and bounded OCR are not visual interpretation or verified table semantics. Extraction and supplied text do not prove model analysis.'}

def process(job):
    if job.is_symlink() or not re.fullmatch(r'[a-f0-9-]{36}\.job', job.name):
        return
    result_path = job.with_suffix('.result')
    if result_path.exists():
        return
    try:
        if job.stat().st_size > 1000:
            raise ValueError('request_limit')
        request = json.loads(job.read_text())
        if request['id'] != job.stem:
            raise ValueError('invalid_job')
        result = extract(job.with_suffix('.bin'), request)
    except (ValueError, KeyError, UnicodeError, subprocess.SubprocessError, OSError, Image.DecompressionBombError, Image.DecompressionBombWarning) as error:
        reason = str(error) if isinstance(error, ValueError) and str(error) in PDF_FAILURES else 'invalid_unsupported_or_parser_limit'
        result = {'status': 'failed', 'reason': reason, 'pages': []}
    result['parser'] = 'bounded-spreadsheet-v1' if result.get('page_unit') == 'spreadsheet_row_range' else 'bounded-poppler-tesseract-v4'
    temp = result_path.with_suffix('.writing')
    temp.write_text(json.dumps(result, ensure_ascii=False))
    os.replace(temp, result_path)

if __name__ == '__main__':
    while True:
        (ROOT / 'document-heartbeat').write_text(str(time.time()))
        for job in sorted(ROOT.glob('*.job'))[:20]:
            process(job)
        time.sleep(0.25)
