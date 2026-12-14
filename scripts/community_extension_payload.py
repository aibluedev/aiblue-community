"""Stage exact files from an already authenticated official extension package."""

from dataclasses import dataclass, field
import hashlib
import os
from pathlib import Path, PurePosixPath
import re
import shutil
import stat
import tarfile
import tempfile


@dataclass(frozen=True)
class Subject:
    bytes: int
    sha256: str


def require(condition, message):
    if not condition:
        raise ValueError(message)


def checked_subject(subject):
    require(type(subject.bytes) is int and subject.bytes >= 0
            and re.fullmatch(r'[a-f0-9]{64}', subject.sha256), 'Invalid authenticated subject')


def sha(stream, output=None):
    digest = hashlib.sha256()
    length = 0
    for block in iter(lambda: stream.read(1024 * 1024), b''):
        digest.update(block)
        length += len(block)
        if output is not None:
            output.write(block)
    return Subject(length, digest.hexdigest())


def stage_payload(archive, payload, files, parent):
    """Return a private staged root. The signed-plan verifier owns all descriptors.

    Only named regular files are materialized. The returned directory is a
    candidate for further host admission, never installed or loaded here.
    """
    checked_subject(payload)
    require(bool(files), 'Empty extension file inventory')
    for name, subject in files.items():
        checked_subject(subject)
        path = PurePosixPath(name)
        require(path.parts and not path.is_absolute() and str(path) == name
                and all(re.fullmatch(r'[A-Za-z0-9_][A-Za-z0-9_.-]*', part) for part in path.parts),
                'Noncanonical extension path')
        require(not any(str(ancestor) in files for ancestor in path.parents), 'Extension path collision')
    info = parent.lstat()
    require(parent.resolve() == parent and stat.S_ISDIR(info.st_mode)
            and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
            'Owner-only canonical staging parent required')

    staging = Path(tempfile.mkdtemp(prefix='extension-payload-', dir=parent))
    try:
        with os.fdopen(os.open(archive, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
            info = os.fstat(stream.fileno())
            require(stat.S_ISREG(info.st_mode) and info.st_size == payload.bytes
                    and sha(stream) == payload, 'Extension payload digest or size differs')
            stream.seek(0)
            remaining = set(files)
            with tarfile.open(fileobj=stream, mode='r|*') as package:
                for entry in package:
                    require(entry.name in remaining and entry.type == tarfile.REGTYPE
                            and not entry.issparse(), 'Unexpected extension archive entry')
                    subject = files[entry.name]
                    require(entry.size == subject.bytes, 'Extension file size differs')
                    path = staging / entry.name
                    path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
                    with package.extractfile(entry) as content, path.open('xb') as output:
                        require(sha(content, output) == subject, 'Extension file digest differs')
                        output.flush()
                        os.fsync(output.fileno())
                    path.chmod(0o400)
                    remaining.remove(entry.name)
            require(not remaining, 'Missing authenticated extension file')
            final = os.fstat(stream.fileno())
            require((final.st_size, final.st_mtime_ns, final.st_ctime_ns)
                    == (info.st_size, info.st_mtime_ns, info.st_ctime_ns), 'Extension payload changed during staging')
    except BaseException:
        shutil.rmtree(staging)
        raise
    return staging


@dataclass(frozen=True)
class Package:
    archive: Path
    manifest_sha256: str
    payload: Subject
    files: dict
    registrations: dict
    autoload: dict = field(default_factory=dict)


def stage_composition(installed, packages, parent):
    """Stage namespaced official packages and return their exact registration map.

    Call only with the package set selected by the authenticated host plan.
    This is a deployment candidate directory, not an alternate release.
    """
    info = parent.lstat()
    require(parent.resolve() == parent and stat.S_ISDIR(info.st_mode)
            and info.st_uid == os.geteuid() and not info.st_mode & 0o077,
            'Owner-only canonical staging parent required')
    require(set(installed) == set(packages), 'Staged extension set differs from the approved inventory')
    registration = {}
    all_classes = {}
    for sku, package in sorted(packages.items()):
        require(re.fullmatch(r'[a-z][a-z0-9_-]*(?:\.[a-z][a-z0-9_-]*)+', sku),
                'Invalid official extension SKU')
        expected = installed[sku]
        require(re.fullmatch(r'[a-f0-9]{64}', package.manifest_sha256)
                and package.manifest_sha256 == expected['manifest_sha256']
                and package.payload.sha256 == expected['payload_sha256']
                and type(expected['active']) is bool, 'Staged extension differs from the approved inventory')
        require(type(package.autoload) is dict and type(package.registrations) is dict,
                'Explicit authenticated registration maps required')
        mapping = {**package.autoload, **package.registrations}
        require(all(package.autoload.get(name, path) == path
                    for name, path in package.registrations.items()), 'Provider autoload conflict')
        for entrypoint, path in sorted(mapping.items()):
            require(isinstance(entrypoint, str) and isinstance(path, str)
                    and re.fullmatch(r'[A-Za-z_][A-Za-z0-9_]*(?:\\[A-Za-z_][A-Za-z0-9_]*)+', entrypoint)
                    and path.endswith('.php') and path in package.files,
                    'Invalid or undeclared PHP registration')
            require(entrypoint.split('\\')[0].lower() not in
                    {'app', 'database', 'tests', 'illuminate', 'composer', 'symfony', 'laravel', 'psr', 'carbon'},
                    'Core or vendor namespace cannot be registered')
            require(entrypoint.lower() not in all_classes, 'Conflicting extension registration')
            all_classes[entrypoint.lower()] = f'{sku}/{path}'
            if entrypoint in package.registrations:
                registration[entrypoint] = f'{sku}/{path}'

    stage = Path(tempfile.mkdtemp(prefix='extension-composition-', dir=parent))
    try:
        for sku, package in sorted(packages.items()):
            candidate = stage_payload(package.archive, package.payload, package.files, stage)
            candidate.rename(stage / sku)
    except BaseException:
        shutil.rmtree(stage)
        raise
    return stage, registration
