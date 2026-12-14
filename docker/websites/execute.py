"""One public-site job in a killable child. Fixed bounds, no command execution."""
import hashlib
import json
import signal
import sys
from fetch import Crawl, Refused, MAX_SECONDS


def stop(_signum, _frame):
    raise Refused("crawl_time_limit")


if __name__ == "__main__":
    signal.signal(signal.SIGALRM, stop)
    signal.alarm(MAX_SECONDS + 5)
    raw = b''
    try:
        raw = sys.stdin.buffer.read(8193)
        if len(raw) > 8192:
            raise Refused("invalid_job_size")
        data = json.loads(raw)
        if set(data) != {"url", "mode", "pages", "depth", "path_prefix"}:
            raise Refused("invalid_job_fields")
        result = Crawl().run(**data)
    except Refused as error:
        result = {"status": "failed", "reason": str(error), "pages": []}
    except Exception:
        result = {"status": "failed", "reason": "website_worker_failed", "pages": []}
    finally:
        signal.alarm(0)
    result["request_sha256"] = hashlib.sha256(raw).hexdigest()
    sys.stdout.write(json.dumps(result, ensure_ascii=False))
