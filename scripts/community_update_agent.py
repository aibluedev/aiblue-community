#!/usr/bin/env python3
"""Local update broker. Only this host process can invoke the fixed updater CLI."""

import argparse
import hashlib
import hmac
import json
import os
from pathlib import Path, PurePosixPath
import re
import secrets
import shutil
import socketserver
import subprocess
import sys
import tarfile
import tempfile
import threading
import time
from urllib.parse import urlsplit
from urllib.request import HTTPRedirectHandler, build_opener

from community_compatibility import verify_record, unique_fields
from community_upgrade import write
from provenance import Failure

MIB = 1024**2
HEADROOM = 8 * 1024**3
DIGEST = re.compile(r"[0-9a-f]{64}\Z")
SHA = re.compile(r"[0-9a-f]{40}\Z")
SAFE_TEXT = re.compile(r"[A-Za-z0-9_.+ -]{1,96}\Z")
STAGES = set("preflight quiesce backup load migrate switch health reopen".split())


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class Updates:
    def __init__(self, config):
        self.config = config
        self.root = Path(config["installation"]).resolve(strict=True)
        self.state = Path(config["state"]).resolve(strict=True)
        self.key = Path(config["key_file"]).read_bytes().strip()
        if not re.fullmatch(rb"[0-9a-f]{64}", self.key):
            raise ValueError("Expected a dedicated 32-byte bridge key in hex")
        self.public_key = Path(config["public_key"]).resolve(strict=True)
        self.fingerprint = config["fingerprint"]
        self.source = config["source"].rstrip("/")
        self.edition = config["edition"]
        if self.edition != "community":
            raise ValueError("This host adapter is approved for Community only")
        parsed = urlsplit(self.source)
        if self.source.startswith("/"):
            self.local = Path(self.source).resolve(strict=True)
        elif parsed.scheme == "https" and parsed.hostname and not any((parsed.username, parsed.password, parsed.query, parsed.fragment)):
            self.local = None
        else:
            raise ValueError("Trusted source must be a local directory or an HTTPS origin")
        self.opener = build_opener(NoRedirect())
        self.guard = threading.Lock()
        self.nonces = {}
        self.job_file = self.state / "job.json"
        self.job = json.loads(self.job_file.read_text()) if self.job_file.exists() else {}
        self.candidate = None
        self.blocker = None
        self.worker = None
        self.checking = False
        self.checked = False
        self.public_checking = False
        self.public_issue = None
        if self.job.get("state") in ("downloading", "applying"):
            self.save(state="interrupted", operation=self.job["state"])

    def save(self, **fields):
        from community_observation import record
        current = record(self.job_file) if self.job_file.exists() else self.job
        self.job = {**current, **fields}
        write(self.job_file, self.job)

    def runtime_workers(self):
        if self.edition == 'full':
            from full_upgrade import WORKERS
            return (*WORKERS, 'scheduler')
        from communityctl import WORKERS
        return WORKERS

    def independent_host(self, inputs, plan, workspace):
        from community_update_host import build_host
        return build_host(self, inputs, plan, workspace)

    def public_status(self):
        from community_update_public import PublicUpdates, Unavailable, unavailable
        if not isinstance(getattr(self, 'config', {}).get('independent_inputs'), str):
            return unavailable('coordinator_unavailable' if self.edition == 'full' else 'not_configured')
        if getattr(self, 'public_checking', False): return unavailable('operation_in_progress')
        if getattr(self, 'public_issue', None): return unavailable(self.public_issue)
        try: return PublicUpdates(self).status()
        except Unavailable as error: return unavailable(error.reason)
        except (OSError, ValueError, KeyError, TypeError):
            return unavailable(getattr(self, 'public_issue', None) or 'observation_unavailable')

    def collect_public(self):
        from community_paid_delivery import stage
        from community_update_public import PublicUpdates, Unavailable, command
        try:
            public = PublicUpdates(self)
            observed, inputs = public.observe()
            with self.guard:
                available = self.job.get('state') not in ('applying', 'downloading', 'interrupted')
            try:
                staged = available and stage(public, observed, inputs, lambda args, data=None: command(self, args, data))
            except (OSError, ValueError, RuntimeError, KeyError, TypeError, Failure):
                # A stale or invalid pending delivery must not hide other installed releases.
                staged = False
            if staged:
                public.observe()
            issue = None
        except Unavailable as error: issue = error.reason
        except OSError: issue = 'artifact_v2_unavailable'
        except ImportError: issue = 'coordinator_unavailable'
        except (ValueError, RuntimeError, KeyError, TypeError, Failure): issue = 'source_untrusted'
        except Exception: issue = 'source_untrusted'
        with self.guard:
            self.public_issue, self.public_checking = issue, False

    def run_public(self, request):
        from community_update_public import PublicUpdates, Unavailable
        try:
            public = PublicUpdates(self)
            if request['action'] == 'preview-update':
                public.preview(request['actor'], request['observation_sha256'], request['selection'])
            elif request['action'] == 'freeze-preview':
                public.frozen(request['actor'], request['preview_sha256'], freeze=True)
            elif request['action'] == 'apply-preview':
                public.execute(request['actor'], request['preview_sha256'], request['nonce'])
            issue = None
        except Unavailable as error: issue = error.reason
        except (OSError, ValueError, RuntimeError, KeyError, TypeError, Failure, subprocess.SubprocessError):
            issue = 'selection_stale'
        except ImportError: issue = 'coordinator_unavailable'
        except Exception: issue = 'source_untrusted'
        with self.guard:
            self.public_issue = issue
            if issue and self.job.get('state') == 'applying':
                self.save(state='interrupted', operation='applying')

    def recovery_status(self):
        from community_observation import ObservationPermits
        try:
            return ObservationPermits(self.root, self.state, edition=getattr(self, 'edition', 'community')).recovery_status()
        except (OSError, ValueError, KeyError, TypeError):
            return None

    def installed(self):
        marker = self.root / ".aiblue-install/current-release.json"
        if marker.exists():
            return json.loads(marker.read_text())["source_sha"]
        return json.loads((self.root / "community-installation.json").read_text())["source_sha"]

    def open_source(self, name):
        if not re.fullmatch(r"[a-zA-Z0-9._-]+", name):
            raise ValueError("Fixed release filenames required")
        if self.local:
            return (self.local / name).open("rb")
        return self.opener.open(self.source + "/" + name, timeout=15)

    def check(self):
        with self.guard:
            from community_observation import record
            if self.job_file.exists():
                self.job = record(self.job_file)
            if self.checking or getattr(self, 'public_checking', False) or (self.worker and self.worker.is_alive()):
                return
            recovery = self.recovery_status()
            if self.job.get('state') == 'applying' or (recovery and recovery['state'] == 'authorized'):
                return
            self.checking = True
        self.refresh_candidate()

    def refresh_candidate(self):
        candidate = None
        blocker = None
        collect = False
        try:
            with tempfile.TemporaryDirectory(dir=self.state) as directory:
                root = Path(directory)
                for name in ("channel.json", "channel.json.sig"):
                    with self.open_source(name) as response:
                        data = response.read(MIB + 1)
                    if len(data) > MIB:
                        raise ValueError("Release metadata exceeds limit")
                    (root / name).write_bytes(data)
                release, release_id = verify_record(root / "channel.json", root / "channel.json.sig", self.public_key, self.fingerprint)
            candidate = self.validate(release, release_id)
            installed = self.installed()
            if candidate["edition"] != self.edition or candidate["platform"] != "linux/amd64":
                blocker = "incompatible"
                candidate = None
            elif candidate["from_source"] != installed:
                blocker = None if candidate["to_source"] == installed else "incompatible"
                candidate = None
            elif shutil.disk_usage(self.state).free < HEADROOM + candidate["bytes"] + candidate["expanded_bytes"]:
                blocker = "disk"
        except OSError:
            blocker = "source_unavailable"
            candidate = None
        except (ValueError, RuntimeError, TypeError, KeyError, Failure):
            blocker = "source_untrusted"
            candidate = None
        finally:
            with self.guard:
                if candidate is not None and self.job.get('observation_intent'):
                    from community_observation import ObservationPermits
                    try:
                        ObservationPermits(self.root, self.state, edition=self.edition).bind_check(candidate)
                        self.job = json.loads(self.job_file.read_text())
                        collect = isinstance(self.config.get('independent_inputs'), str)
                    except (OSError, ValueError, KeyError, TypeError):
                        # Failure to establish snapshot authority never invents
                        # a complete inventory. The snapshot command stays closed.
                        pass
                self.candidate, self.blocker = candidate, blocker
                if candidate is None and isinstance(self.config.get('independent_inputs'), str):
                    intent = self.job.get('observation_intent', {})
                    collect = (type(intent) is dict and type(intent.get('issued_at')) is int
                               and intent['issued_at'] <= int(time.time()) < intent['issued_at'] + 300)
                self.checking = False
                self.checked = True
                self.public_checking = collect
        if collect:
            # Outside guard/handler: PHP redeems the read permit over this same
            # socket, so the agent must remain able to service that request.
            self.collect_public()

    def validate(self, release, release_id):
        required = {"schema", "edition", "platform", "from_source", "to_source", "version",
                    "downtime_minutes", "components", "archive_sha256", "bytes", "expanded_bytes"}
        if not isinstance(release, dict) or set(release) != required or release["schema"] != "aiblue.updates.channel.v1":
            raise ValueError("Unsupported release channel")
        if not all(SHA.fullmatch(release[k]) for k in ("from_source", "to_source")) or release["from_source"] == release["to_source"]:
            raise ValueError("Invalid source edge")
        if not DIGEST.fullmatch(release["archive_sha256"]) or not SAFE_TEXT.fullmatch(release["version"]):
            raise ValueError("Invalid release digest or version")
        for key, maximum in (("bytes", 20 * 1024**3), ("expanded_bytes", 30 * 1024**3), ("downtime_minutes", 1440)):
            if type(release[key]) is not int or not 1 <= release[key] <= maximum:
                raise ValueError("Invalid release bounds")
        components = release["components"]
        if not isinstance(components, list) or not 1 <= len(components) <= 48:
            raise ValueError("Invalid release inventory")
        for component in components:
            if set(component) != {"name", "from", "to"} or not all(SAFE_TEXT.fullmatch(v) for v in component.values()):
                raise ValueError("Invalid component metadata")
        return {**release, "id": release_id}

    def backup_times(self):
        private = "private" if self.edition == "full" else ".aiblue-install"
        path = self.root / private / "verified-backup-times.json"
        try:
            with path.open("rb") as handle:
                raw = handle.read(1025)
            if len(raw) > 1024:
                return None
            data = json.loads(raw)
            captured, verified = data["captured_at"], data["verified_at"]
            if type(captured) is int and type(verified) is int and 0 < captured <= verified <= time.time():
                return {"capturedAt": captured, "verifiedAt": verified}
        except (OSError, ValueError, KeyError, TypeError):
            pass
        return None

    def status(self):
        from community_observation import record
        if self.job_file.exists():
            self.job = record(self.job_file)
        public = {key: self.candidate[key] for key in ("id", "version", "downtime_minutes", "components")} if self.candidate else None
        job = {key: self.job[key] for key in ("state",) if key in self.job}
        if self.job.get("state") == "applying":
            journal = self.root / ("private" if self.edition == "full" else ".aiblue-install") / "upgrade.json"
            try:
                stage = json.loads(journal.read_text()).get("inflight")
                if stage in STAGES:
                    job["stage"] = stage
            except (OSError, ValueError):
                pass
        if self.job.get("state") in ("staged", "completed") and self.candidate and self.job.get("release") != self.candidate["id"]:
            job = {}
        recovery = self.recovery_status()
        return {"installed": self.installed(), "edition": self.edition, "platform": "linux/amd64",
                "backup": self.backup_times(), "candidate": public, "blocker": self.blocker, "job": job,
                "checking": self.checking or (not self.checked and not recovery), "recovery": recovery,
                "independent": self.public_status()}

    def request(self, frame):
        mac, body = frame.rstrip(b"\n").split(b" ", 1)
        if not hmac.compare_digest(mac, hmac.digest(self.key, body, "sha256").hex().encode()):
            return {"accepted": False}
        request = json.loads(body, object_pairs_hook=unique_fields)
        if isinstance(request, dict) and request.get("action") in ("installed-state-authorize", "installed-state-validate"):
            return self.authorize_observation(request)
        fields = {"action", "actor", "release", "time", "nonce"}
        if isinstance(request, dict) and request.get('action') == 'request-recovery':
            fields.add('operation')
        if isinstance(request, dict) and request.get('action') == 'preview-update':
            fields.update(('observation_sha256', 'selection'))
        if isinstance(request, dict) and request.get('action') in ('freeze-preview', 'apply-preview'):
            fields.add('preview_sha256')
        if not isinstance(request, dict) or set(request) != fields or type(request["actor"]) is not int or request["actor"] < 1:
            return {"accepted": False}
        timestamp = int(time.time())
        if type(request["time"]) is not int or abs(timestamp - request["time"]) > 30 or not re.fullmatch(r"[a-f0-9]{32}", request["nonce"]):
            return {"accepted": False}
        with self.guard:
            from community_observation import ObservationPermits, record
            if self.job_file.exists():
                self.job = record(self.job_file)
            if request["action"] == "status":
                return self.status()
            self.nonces = {nonce: stamp for nonce, stamp in self.nonces.items() if stamp >= timestamp - 60}
            if request["nonce"] in self.nonces:
                return {"accepted": False}
            self.nonces[request["nonce"]] = timestamp
            if self.checking or getattr(self, 'public_checking', False) or (self.worker and self.worker.is_alive()):
                return {"accepted": False}
            action = request["action"]
            if action in ('preview-update', 'freeze-preview', 'apply-preview'):
                if request['release'] is not None or self.job.get('state') in ('applying', 'downloading'):
                    return {'accepted': False}
                if action == 'preview-update':
                    selected = request['selection']
                    if (not isinstance(request['observation_sha256'], str) or not DIGEST.fullmatch(request['observation_sha256'])
                            or type(selected) is not list or not 1 <= len(selected) <= 32
                            or not all(isinstance(v, str) and DIGEST.fullmatch(v) for v in selected)
                            or len(set(selected)) != len(selected)):
                        return {'accepted': False}
                elif not isinstance(request['preview_sha256'], str) or not DIGEST.fullmatch(request['preview_sha256']):
                    return {'accepted': False}
                if action == 'apply-preview':
                    from community_update_public import PublicUpdates
                    try:
                        admitted = PublicUpdates(self).admit_platform_request(request['actor'], request['preview_sha256'])
                    except (OSError, ValueError, KeyError, TypeError):
                        admitted = False
                    if not admitted:
                        return {'accepted': False, 'reason': 'native_execution_unqualified'}
                self.public_issue = 'operation_in_progress'
                self.worker = threading.Thread(target=self.run_public, args=(request,), daemon=True)
                self.worker.start()
                return {'accepted': True}
            if action == 'request-recovery':
                try:
                    decision = ObservationPermits(self.root, self.state,
                                                  edition=getattr(self, 'edition', 'community')).enroll_recovery(
                        request['actor'], request['release'], request['operation'], request['nonce'])
                except (OSError, ValueError, KeyError, TypeError):
                    return {'accepted': False}
                self.job = record(self.job_file)
                # Enrollment is the entire action. No worker/CLI or recovery
                # execution is dispatched from an unqualified host path.
                return {'accepted': True, 'recovery': decision}
            recovery = self.recovery_status()
            if self.job.get('state') == 'applying' or (recovery and recovery['state'] == 'authorized'):
                return {'accepted': False}
            if action == "check":
                if request["release"] is not None:
                    return {"accepted": False}
                self.save(observation_intent={"operation_id": secrets.token_hex(16), "issued_at": timestamp})
                self.checking = True
                threading.Thread(target=self.refresh_candidate, daemon=True).start()
                return {"accepted": True}
            release = self.candidate
            if not release or self.blocker or request["release"] != release["id"] or release["from_source"] != self.installed():
                return {"accepted": False}
            state = self.job.get("state")
            retry_download = state == "interrupted" and self.job.get("operation") == "downloading"
            if action == "download" and (state in (None, "completed") or retry_download):
                self.save(state="downloading", release=release["id"], actor=request["actor"],
                          approval_nonce=request["nonce"], operation_kind=None)
                task = self.download
            elif action == "apply" and state == "staged" and self.job["release"] == release["id"]:
                if self.job.get("approval_nonce") == request["nonce"]:
                    return {"accepted": False}
                self.save(state="applying", actor=request["actor"], approval_nonce=request["nonce"],
                          operation_id=secrets.token_hex(16), operation_kind=None)
                task = self.apply
            else:
                return {"accepted": False}
            self.worker = threading.Thread(target=self.run_job, args=(task, release), daemon=True)
            self.worker.start()
            return {"accepted": True}

    def authorize_observation(self, request):
        """Redeem only a host-issued permit; no app actor or scope assertion."""
        from community_observation import ObservationPermits
        decision = 'active' if request['action'] == 'installed-state-validate' else 'authorized'
        now = int(time.time())
        if (set(request) != {'action', 'capability', 'time', 'nonce'}
                or type(request.get('time')) is not int or abs(now - request['time']) > 30
                or not isinstance(request.get('nonce'), str)
                or not re.fullmatch(r'[a-f0-9]{32}', request['nonce'])):
            return {decision: False}
        try:
            with self.guard:
                permits = ObservationPermits(self.root, self.state, edition=getattr(self, 'edition', 'community'))
                if decision == 'active':
                    return permits.validate(request['capability'])
                return permits.consume(request['capability'])
        except (OSError, ValueError, KeyError, TypeError):
            return {decision: False}

    def run_job(self, task, release):
        try:
            task(release)
        except (OSError, ValueError, RuntimeError, KeyError, TypeError, Failure, subprocess.SubprocessError, tarfile.TarError):
            with self.guard:
                self.save(state="interrupted", operation=self.job["state"])

    def download(self, release):
        from community_package_provenance import FILES, MANIFEST, subject_files, verify
        permitted = {"target/" + name for name in FILES | {MANIFEST}}
        permitted.add("compatibility.json")
        final = self.state / release["id"]
        if final.exists():
            self.verify_staged(release, final, verify)
            with self.guard:
                self.save(state="staged")
            return
        with tempfile.TemporaryDirectory(dir=self.state) as directory:
            root = Path(directory)
            archive = root / "update.tar.gz"
            digest = hashlib.sha256()
            size = 0
            with self.open_source(release["archive_sha256"] + ".tar.gz") as response, archive.open("xb") as out:
                for chunk in iter(lambda: response.read(MIB), b""):
                    size += len(chunk)
                    if size > release["bytes"]:
                        raise ValueError("Archive larger than signed release")
                    digest.update(chunk)
                    out.write(chunk)
            if size != release["bytes"] or digest.hexdigest() != release["archive_sha256"]:
                raise ValueError("Archive digest or size differs")
            package = root / "package"
            package.mkdir(mode=0o700)
            seen = set()
            expanded = 0
            with tarfile.open(archive, "r:gz") as bundle:
                for item in bundle:
                    path = PurePosixPath(item.name)
                    expanded += item.size
                    if str(path) != item.name or item.name not in permitted or item.name in seen or not item.isfile() or expanded > release["expanded_bytes"]:
                        raise ValueError("Unexpected upgrade package entry")
                    destination = package.joinpath(*path.parts)
                    destination.parent.mkdir(parents=True, exist_ok=True)
                    with destination.open("xb") as out, bundle.extractfile(item) as data:
                        shutil.copyfileobj(data, out, MIB)
                        out.flush()
                        os.fsync(out.fileno())
                    seen.add(item.name)
            manifest = package / "target" / MANIFEST
            if not manifest.is_file() or manifest.stat().st_size >= MIB:
                raise ValueError("Bounded package manifest required")
            subjects = subject_files(json.loads(manifest.read_text()))
            expected = {"target/" + name for name in subjects | {MANIFEST}} | {"compatibility.json"}
            if seen != expected:
                raise ValueError("Missing upgrade package entries")
            signatures = package / "signatures"
            signatures.mkdir()
            shutil.copyfile(package / "target" / MANIFEST, signatures / MANIFEST)
            shutil.copyfile(self.public_key, signatures / "signer.pub")
            for suffix, destination in (
                (".manifest.sig", signatures / (MANIFEST + ".sig")),
                (".compatibility.sig", package / "compatibility.json.sig"),
            ):
                with self.open_source(release["archive_sha256"] + suffix) as response:
                    signature = response.read(16385)
                if not signature or len(signature) > 16384:
                    raise ValueError("Invalid detached release signature size")
                destination.write_bytes(signature)
            self.verify_staged(release, package, verify)
            write(package / "approved-release.json", release)
            package.rename(final)
            with self.guard:
                self.save(state="staged")

    def verify_staged(self, release, package, verify):
        metadata = json.loads((package / "target/community-installation.json").read_text())
        if metadata["source_sha"] != release["to_source"] or metadata["platform"] != release["platform"]:
            raise ValueError("Unsupported installed or target identity")
        verify(package / "target", package / "signatures", release["to_source"], self.fingerprint)
        proof, _ = verify_record(package / "compatibility.json", package / "compatibility.json.sig", self.public_key, self.fingerprint)
        if (proof["from_source"], proof["to_source"], proof["platform"]) != (release["from_source"], release["to_source"], release["platform"]):
            raise ValueError("Compatibility record differs from signed channel")

    def apply(self, release, reconciled=False):
        from community_package_provenance import verify
        package = self.state / release["id"]
        self.verify_staged(release, package, verify)
        if self.installed() not in (release["from_source"], release["to_source"]):
            raise ValueError("Installed source changed")
        coordinator = Path(__file__).resolve().with_name("communityctl.py")
        args = [sys.executable, str(coordinator), "upgrade", "--directory", str(self.root),
                "--target", str(package / "target"), "--record", str(package / "signatures"),
                "--fingerprint", self.fingerprint, "--compatibility-record", str(package / "compatibility.json"),
                "--compatibility-signature", str(package / "compatibility.json.sig"), "--compatibility-key", str(self.public_key)]
        if reconciled:
            args.append("--migration-reconciled")
        subprocess.run(args, check=True)
        with self.guard:
            self.save(state="completed")
            self.candidate, self.blocker = None, None


class Handler(socketserver.StreamRequestHandler):
    def handle(self):
        self.request.settimeout(3)
        try:
            line = self.rfile.readline(4096)
            result = self.server.updates.request(line) if line.endswith(b"\n") else {"accepted": False}
        except (OSError, ValueError, TypeError, KeyError):
            result = {"accepted": False}
        raw = json.dumps(result).encode() + b"\n"
        if len(raw) > 262144:
            raw = b'{"accepted":false,"reason":"projection_too_large"}\n'
        self.wfile.write(raw)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("config", type=Path)
    parser.add_argument("--resume", action="store_true", help="resume an already approved, interrupted apply")
    parser.add_argument("--migration-reconciled", action="store_true")
    args = parser.parse_args()
    os.umask(0o077)
    updates = Updates(json.loads(args.config.read_text()))
    address = Path(updates.config["socket"])
    with (updates.state / "agent.lock").open("a") as lock:
        import fcntl
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        if args.resume:
            if updates.job.get("state") != "interrupted" or updates.job.get("operation") != "applying":
                raise ValueError("No approved interrupted apply")
            from community_observation import INDEPENDENT_EXTENSION
            if updates.job.get("operation_kind") == INDEPENDENT_EXTENSION:
                raise ValueError("Independent extension interruption requires the original transaction and recovery approval")
            release = json.loads((updates.state / updates.job["release"] / "approved-release.json").read_text())
            updates.apply(release, args.migration_reconciled)
            return
        if address.is_socket():
            address.unlink()
        with socketserver.UnixStreamServer(str(address), Handler) as server:
            server.updates = updates
            if "socket_gid" in updates.config:
                os.chown(address, -1, int(updates.config["socket_gid"]))
            address.chmod(0o660)

            def refresh():
                while True:
                    updates.check()
                    time.sleep(900)

            threading.Thread(target=refresh, daemon=True).start()
            server.serve_forever()


if __name__ == "__main__":
    main()
