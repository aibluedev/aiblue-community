"""Drive the actual export protocol with the local LibreOffice executable."""
import os
from pathlib import Path
import subprocess
import sys
import time

sys.path.insert(0, str(Path(__file__).resolve().parents[3] / 'docker' / 'parser'))
from revision_export import process_exports

popen = subprocess.Popen


def local_office(argv, *args, **kwargs):
    return popen([os.environ['COUNSEL_TEST_SOFFICE'], *argv[1:]], *args, **kwargs)


subprocess.Popen = local_office
root = Path(os.environ['COUNSEL_TEST_EXPORTS'])
root.mkdir(parents=True, exist_ok=True)
try:
    while True:
        (root / 'word-heartbeat').touch()
        process_exports(root / 'exports')
        time.sleep(0.2)
finally:
    (root / 'word-heartbeat').unlink(missing_ok=True)
