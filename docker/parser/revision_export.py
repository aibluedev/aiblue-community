"""Convert platform-rendered HTML in the network-disabled Word worker."""
import contextlib
import os
from pathlib import Path
import re
import signal
import subprocess
import tempfile
import time

FILTERS = {
    'pdf': 'writer_pdf_Export:{"UseTaggedPDF":{"type":"boolean","value":"true"}}',
    'docx': 'Office Open XML Text',
}
JOB = re.compile(r'[a-f0-9-]{36}\.(pdf|docx)\.(request|result|failed|input|writing)')
MAX_OUTPUT = 8 * 1024 * 1024


def convert(html, format):
    with tempfile.TemporaryDirectory(prefix='aiblue-export-', dir='/tmp') as directory:
        home = Path(directory)
        source = home / 'document.html'
        source.write_bytes(html)
        process = subprocess.Popen([
            '/usr/bin/libreoffice', '-env:UserInstallation=' + (home / 'profile').as_uri(),
            '--headless', '--nologo', '--nodefault', '--norestore',
            '--infilter=HTML (StarWriter)', '--convert-to', format + ':' + FILTERS[format],
            '--outdir', directory, str(source),
        ], start_new_session=True, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL,
            env={**os.environ, 'HOME': directory, 'TMPDIR': directory})
        try:
            if process.wait(timeout=18) != 0:
                raise ValueError('conversion failed')
        except subprocess.TimeoutExpired:
            with contextlib.suppress(ProcessLookupError):
                os.killpg(process.pid, signal.SIGKILL)
            process.wait()
            raise
        target = home / ('document.' + format)
        with target.open('rb') as stream:
            result = stream.read(MAX_OUTPUT + 1)
        signature = b'%PDF-' if format == 'pdf' else b'PK\x03\x04'
        if len(result) > MAX_OUTPUT or not result.startswith(signature):
            raise ValueError('invalid output')
        return result


def process_exports(root):
    if not root.is_dir() or root.is_symlink():
        return
    for path in root.iterdir():
        match = JOB.fullmatch(path.name)
        if not match or path.is_symlink():
            continue
        try:
            age = time.time() - path.stat().st_mtime
        except FileNotFoundError:
            continue
        if age > 60:
            path.unlink(missing_ok=True)
            continue
        if match[2] != 'request' or age > 25:
            continue
        result, failed, writing = (path.with_suffix(suffix) for suffix in ('.result', '.failed', '.writing'))
        if result.exists() or failed.exists():
            continue
        try:
            with path.open('rb') as stream:
                html = stream.read(1024 * 1024 + 1)
            if len(html) > 1024 * 1024:
                raise ValueError('input too large')
            output = convert(html, match[1])
            fd = os.open(writing, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
            with os.fdopen(fd, 'wb') as stream:
                stream.write(output)
            if path.is_file():
                writing.replace(result)
        except (OSError, ValueError, subprocess.TimeoutExpired):
            if path.is_file():
                with contextlib.suppress(OSError):
                    fd = os.open(failed, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
                    os.close(fd)
        finally:
            writing.unlink(missing_ok=True)
        return
