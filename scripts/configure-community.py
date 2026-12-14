#!/usr/bin/env python3
"""Generate private configuration once for a self-contained Community image package.

No Docker invocation, package installation, network request, existing-key rotation,
license creation or provider configuration. Never prints secret values.
"""
import argparse
import base64
import json
import os
from pathlib import Path
import re
import secrets
import tempfile
from urllib.parse import urlsplit
from uuid import uuid4

OFFICIAL_CENTRAL_ORIGIN = 'https://platform.aiblue.dev'

SERVICES = ('runtime', 'web', 'parser', 'audio', 'word-parser', 'website-fetcher')


def configure(root, public_url, locale, project, allow_unsigned_local=False, record=None, fingerprint=None):
    root = Path(root).resolve()
    if any((directory / '.git').exists() for directory in (root, *root.parents)) or not re.fullmatch(r'aiblue-community-[a-z0-9-]{1,40}', project):
        raise ValueError('Use an extracted package and a dedicated Community project name')
    if public_url != public_url.strip() or any(ord(character) < 32 or ord(character) == 127 for character in public_url):
        raise ValueError('Installation origin must not contain whitespace or control characters')
    origin = urlsplit(public_url)
    # Parsing hostname alone does not validate the port; reject before writing private files.
    port = origin.port
    if port is not None and not 1 <= port <= 65535:
        raise ValueError('Installation origin port must be between 1 and 65535')
    if origin.netloc.endswith(':'):
        raise ValueError('Installation origin must not contain an empty port')
    local = origin.scheme == 'http' and origin.hostname in ('localhost', '127.0.0.1', '::1')
    if origin.scheme not in ('http', 'https') or not origin.hostname or origin.username or origin.password or origin.query or origin.fragment or origin.path not in ('', '/') or (origin.scheme != 'https' and not local):
        raise ValueError('Use an HTTPS origin, or loopback HTTP for an explicitly unsigned local test')
    if origin.hostname != '::1' and not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9.-]{0,252}', origin.hostname):
        raise ValueError('A valid DNS hostname or loopback address is required')
    if (root / '.aiblue-install').is_symlink() or (root / '.env').is_symlink():
        raise ValueError('Private configuration must not be a symlink')
    metadata = json.loads((root / 'community-installation.json').read_text())
    if metadata.get('schema') != 'aiblue.community.install.v1' or not re.fullmatch(r'[a-f0-9]{40}', metadata.get('source_sha', '')):
        raise ValueError('Exact package metadata required')
    if not (local and allow_unsigned_local):
        if record is None or fingerprint is None:
            raise ValueError('An independently approved signer and signature record are required')
        import community_package_provenance as package_provenance
        statement = package_provenance.verify(root, Path(record), metadata['source_sha'], fingerprint)
        if not statement['signed']:
            raise ValueError('Signature verification did not pass')
    if metadata.get('platform') not in ('linux/amd64', 'linux/arm64') or locale not in metadata.get('enabled_locales', []):
        raise ValueError('Unsupported package architecture or disabled language')
    image_settings = {}
    if set(metadata.get('images', {})) != set(SERVICES):
        raise ValueError('Exact six-image inventory required')
    for service in SERVICES:
        image = metadata['images'][service]
        if not re.fullmatch(r'[a-z0-9][a-z0-9./:_@-]{1,250}', image.get('tag', '')) or not re.fullmatch(r'sha256:[a-f0-9]{64}', image.get('id', '')):
            raise ValueError('Pinned image identity required')
        image_settings['COMMUNITY_' + service.upper().replace('-', '_') + '_IMAGE'] = image['tag']
    private = root / '.aiblue-install'
    environment = root / '.env'
    if private.exists():
        # Resume only the already committed configuration; never generate replacement keys.
        saved = json.loads((private / 'bootstrap.json').read_text())
        if saved != {'project': project, 'url': public_url.rstrip('/'), 'locale': locale, 'source_sha': metadata['source_sha']}:
            raise ValueError('Existing configuration differs; no file was overwritten')
        if not environment.exists():
            os.link(private / 'compose.env', environment)
        if environment.read_bytes() != (private / 'compose.env').read_bytes():
            raise ValueError('Existing Compose configuration differs; no file was overwritten')
        return private
    if environment.exists():
        raise ValueError('Existing environment left unchanged')
    pending = Path(tempfile.mkdtemp(prefix='.aiblue-install.pending-', dir=root))
    os.chmod(pending, 0o700)
    application_key = 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode()
    runtime_password, migration_password = secrets.token_hex(32), secrets.token_hex(32)
    settings = {'APP_NAME': 'aiBlue Community', 'APP_ENV': 'production', 'APP_DEBUG': 'false', 'APP_URL': public_url.rstrip('/'), 'APP_KEY': application_key, 'APP_LOCALE': locale, 'AIBLUE_INSTALLER_LOCALE': locale, 'LOG_CHANNEL': 'stderr', 'DB_CONNECTION': 'pgsql', 'DB_HOST': 'postgres', 'DB_PORT': '5432', 'DB_DATABASE': 'aiblue_platform', 'DB_USERNAME': 'platform_runtime', 'DB_PASSWORD': runtime_password, 'REDIS_CLIENT': 'predis', 'REDIS_HOST': 'redis', 'REDIS_PREFIX': project + '-', 'QUEUE_CONNECTION': 'redis', 'CACHE_STORE': 'redis', 'SESSION_DRIVER': 'redis', 'SESSION_COOKIE': project.replace('-', '_') + '_session', 'SESSION_SECURE_COOKIE': 'false' if local else 'true', 'SESSION_SAME_SITE': 'lax', 'FILESYSTEM_DISK': 'local', 'AIBLUE_PRIVATE_PACKAGES_PATH': '', 'MAIL_MAILER': 'smtp', 'MAIL_HOST': '127.0.0.1', 'MAIL_PORT': '587', 'MAIL_FROM_ADDRESS': 'no-reply@' + origin.hostname}
    settings.update({
        'AIBLUE_INSTALLATION_ID': str(uuid4()),
        'AIBLUE_INSTALLATION_DELIVERY_KEY_FILE': '/var/www/html/storage/app/installer/commerce-delivery.key',
    })
    if not local:
        settings['AIBLUE_OFFICIAL_COMMERCE_ORIGIN'] = OFFICIAL_CENTRAL_ORIGIN

    def env(values):
        return ''.join(key + '=' + json.dumps(str(value), ensure_ascii=False) + '\n' for key, value in values.items())
    compose = {**image_settings, 'COMPOSE_PROJECT_NAME': project, 'COMMUNITY_PLATFORM': metadata['platform'], 'COMMUNITY_PUBLIC_URL': public_url.rstrip('/'), 'COMMUNITY_DOMAIN': origin.netloc, 'COMMUNITY_APP_ENV_FILE': str(private / 'runtime.env'), 'COMMUNITY_MIGRATION_ENV_FILE': str(private / 'migration.env'), 'COMMUNITY_PG_MIGRATOR_SECRET': str(private / 'pg-migrator'), 'COMMUNITY_PG_RUNTIME_SECRET': str(private / 'pg-runtime')}
    files = {'runtime.env': env(settings), 'migration.env': env({'DB_MIGRATOR_PASSWORD': migration_password}), 'pg-migrator': migration_password, 'pg-runtime': runtime_password, 'compose.env': env(compose), 'bootstrap.json': json.dumps({'project': project, 'url': public_url.rstrip('/'), 'locale': locale, 'source_sha': metadata['source_sha']})}
    for name, value in files.items():
        descriptor = os.open(pending / name, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
        with os.fdopen(descriptor, 'w') as stream:
            stream.write(value)
            stream.flush()
            os.fsync(stream.fileno())
    os.rename(pending, private)
    os.link(private / 'compose.env', environment)
    return private


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--directory', type=Path, default=Path.cwd())
    parser.add_argument('--url', required=True)
    parser.add_argument('--locale', default='en')
    parser.add_argument('--project', required=True)
    parser.add_argument('--allow-unsigned-local', action='store_true')
    parser.add_argument('--record', type=Path)
    parser.add_argument('--fingerprint')
    args = parser.parse_args()
    try:
        private = configure(args.directory, args.url, args.locale, args.project, args.allow_unsigned_local, args.record, args.fingerprint)
    except (ValueError, OSError, KeyError, json.JSONDecodeError):
        raise SystemExit('Configuration refused. Inspect package metadata and existing private files; nothing is reset automatically.')
    print('Private configuration prepared or retained at: ' + str(private))
    print('Verify the package signature and exact image identities before starting the installation stack.')


if __name__ == '__main__':
    main()
