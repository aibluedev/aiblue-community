"""Dedicated narrow exchange. No app files, database, Core, keys or private uploads.

A separate child and hard deadline keep malformed HTTP/DNS/HTML bounded. No raw
exception, URL, source text, HTTP body or prompt is written to stdout/stderr.
"""
import hashlib
import json
import os
import re
import subprocess
import time
from pathlib import Path

ROOT = Path('/exchange')
NAME = re.compile(r'[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}\.job\Z')


def execute(raw):
    def failure(reason):
        return {"status": "failed", "reason": reason, "pages": [], "request_sha256": hashlib.sha256(raw).hexdigest()}

    if len(raw) > 8192:
        return failure("invalid_job_size")
    try:
        result = subprocess.run(['python3', '-B', '/worker/execute.py'], input=raw, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, timeout=105, check=False)
        if result.returncode or len(result.stdout) > 8000000:
            raise ValueError()
        return json.loads(result.stdout)
    except subprocess.TimeoutExpired:
        return failure("crawl_time_limit")
    except Exception:
        return failure("website_worker_failed")


def main():
    os.umask(0o007)
    while True:
        (ROOT / 'website-heartbeat').write_text(str(time.time()))
        for request in ROOT.glob('*.job'):
            if not NAME.fullmatch(request.name) or request.is_symlink():
                continue
            claimed = request.with_suffix('.working')
            try:
                request.rename(claimed)
            except FileNotFoundError:
                continue
            try:
                if claimed.stat().st_size > 8192 or claimed.is_symlink():
                    result = {"status": "failed", "reason": "invalid_job_size", "pages": []}
                else:
                    result = execute(claimed.read_bytes())
                temp = request.with_suffix('.tmp-result')
                temp.write_text(json.dumps(result, ensure_ascii=False), encoding='utf-8')
                temp.rename(request.with_suffix('.result'))
            finally:
                claimed.unlink(missing_ok=True)
        time.sleep(0.25)


if __name__ == '__main__':
    main()
