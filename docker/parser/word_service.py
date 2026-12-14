"""Offline format worker on a dedicated private exchange; same source/job protocol."""
import hashlib
import json
import os
from pathlib import Path
import re
import time
import xml.etree.ElementTree as ET
import word
from revision_export import process_exports

ROOT = Path('/exchange')
BYTES = int(os.environ.get('SOURCE_WORD_BYTES', 50 * 1024**2))
CHARACTERS = int(os.environ.get('SOURCE_EXTRACTED_CHARACTERS', 5000000))
if os.environ.get('SOURCE_CAPACITY_ENABLED', 'false').lower() != 'true':
    CHARACTERS = 64000
REASONS = {'word_invalid_format', 'word_invalid_or_oversized_package', 'word_encrypted_not_supported', 'word_active_or_external_content', 'word_resource_limit', 'word_processing_timeout', 'word_conversion_failed', 'extracted_character_limit'}


def process(job):
    if job.is_symlink() or not re.fullmatch(r'[a-f0-9-]{36}\.job', job.name) or job.with_suffix('.result').exists():
        return
    try:
        if job.stat().st_size > 1000:
            raise ValueError('word_resource_limit')
        request=json.loads(job.read_text()); source=job.with_suffix('.bin')
        if request['id'] != job.stem or request['mime'] not in (word.DOC, word.DOCX) or source.is_symlink() or source.stat().st_size > BYTES:
            raise ValueError('word_invalid_or_oversized_package')
        raw=source.read_bytes()
        if hashlib.sha256(raw).hexdigest() != request['sha256']:
            raise ValueError('word_invalid_format')
        deadline=time.monotonic()+180
        result=word.docx(raw,CHARACTERS,deadline) if request['mime'] == word.DOCX else word.legacy(raw,CHARACTERS,deadline)
        result['source_sha256']=request['sha256']
    except (ValueError, KeyError, UnicodeError, OSError, ET.ParseError) as error:
        reason=str(error) if isinstance(error,ValueError) and str(error) in REASONS else 'word_invalid_format'
        result={'status':'failed','reason':reason,'pages':[],'page_unit':'word_text_segment','verified_page_mapping':False}
    result['parser']='bounded-word-v1'
    encoded=json.dumps(result,ensure_ascii=False)
    if len(encoded.encode('utf-8')) > CHARACTERS*6+1000000:
        encoded=json.dumps({'status':'failed','reason':'word_resource_limit','pages':[],'page_unit':'word_text_segment','verified_page_mapping':False,'parser':'bounded-word-v1'})
    temp=job.with_suffix('.writing');temp.write_text(encoded);os.replace(temp,job.with_suffix('.result'))


if __name__=='__main__':
    while True:
        (ROOT / 'word-heartbeat').write_text(str(time.time()))
        process_exports(ROOT / 'exports')
        for job in sorted(ROOT.glob('*.job'))[:20]:
            process(job)
        time.sleep(0.25)
