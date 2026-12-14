#!/usr/bin/env python3
"""Small source secret gate; supports Git checkout or a controlled source archive."""
import argparse
import pathlib
import re
import subprocess
import sys
import tarfile

PATTERNS = [rb'-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----', rb'gh[pousr]_[A-Za-z0-9]{30,}', rb'AKIA[A-Z0-9]{16}', rb'sk-(?:proj-)?[A-Za-z0-9_-]{40,}', rb'APP_KEY=base64:[A-Za-z0-9+/]{40,}']


def scan_archive(path):
    failures = []
    with tarfile.open(path, 'r:gz') as archive:
        for member in archive.getmembers():
            name = pathlib.PurePosixPath(member.name)
            if name.is_absolute() or '..' in name.parts or not (member.isfile() or member.isdir()) or member.size > 64 * 1024**2:
                raise ValueError('Unsafe source archive member')
            if member.isfile():
                data = archive.extractfile(member).read()
                if any(re.search(pattern, data) for pattern in PATTERNS):
                    failures.append(member.name)
    return failures


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--source-archive', type=pathlib.Path)
    args = parser.parse_args()
    if args.source_archive:
        failures = scan_archive(args.source_archive)
    else:
        root = pathlib.Path(__file__).resolve().parent.parent
        names = subprocess.check_output(['git', 'ls-files', '--cached', '--others', '--exclude-standard', '-z'], cwd=root).decode().split('\0')
        failures = [name for name in names if name and (root / name).is_file() and any(re.search(pattern, (root / name).read_bytes()) for pattern in PATTERNS)]
    if failures:
        print('Potential secrets in: ' + ', '.join(failures))
        return 1
    print('Repository secret patterns: no matches. This is not a comprehensive security audit.')
    return 0


if __name__ == '__main__':
    sys.exit(main())
