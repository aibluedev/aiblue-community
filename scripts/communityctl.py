#!/usr/bin/env python3
"""Host-side setup coordinator; never mounts Docker access inside the application.

Signed candidates use the existing owner-controlled verification channel. Unsigned
mode is restricted to explicit loopback tests. No signing or provider dispatch.
"""
import argparse
import json
import os
from pathlib import Path
import subprocess
import time
from urllib.parse import urlsplit
import community_package_provenance as package_provenance

FILES = ('docker/production/compose.community.yaml', 'docker/production/compose.community-setup.yaml', 'docker/production/Caddyfile.community', 'docker/production/nginx.community.conf', 'docker/production/init-postgres.sh', 'scripts/communityctl.py', 'scripts/configure-community.py', 'community-installation.json')
WORKERS = ('worker', 'documents-worker', 'voice-worker', 'transcription-worker', 'websites-worker',
           'heartbeat-worker', 'scheduler')
PROCESSORS = ('parser', 'word-parser', 'audio-parser', 'website-fetcher')


def execute(args, root, capture=True):
    result = subprocess.run(args, cwd=root, stdout=subprocess.PIPE if capture else None, stderr=subprocess.PIPE)
    if result.returncode:
        raise RuntimeError('Command did not complete; output withheld to protect configuration. Review service health privately.')
    return result.stdout or b''


def compose(root, active=True):
    private = root / '.aiblue-install'
    bootstrap = json.loads((private / 'bootstrap.json').read_text())
    args = ['docker', 'compose', '--env-file', str(root / '.env'), '-p',
            bootstrap['project'], '-f', str(root / 'docker/production/compose.community.yaml')]
    bridge = private / 'updates-compose.json'
    if bridge.exists():
        args += ['-f', str(bridge)]
    current = private / 'current-release.json'
    if active and current.exists():
        marker = json.loads(current.read_text())
        if marker.get('schema') == 'aiblue.community.current-release.v2':
            from community_docker_inventory import active_paths, composition_record
            record = composition_record(Path(marker['composition_record']))
            if record['project'] != bootstrap['project'] or record['inventory']['source_sha'] != marker['source_sha']:
                raise ValueError('Active composition identity differs')
            args = args[:args.index('-f')]
            for path in active_paths(record):
                args += ['-f', path]
        else:
            args += ['-f', marker['compose_override']]
    return args


def loaded_images(root, metadata):
    manifest_ids = None
    images = {}
    for service, image in metadata['images'].items():
        item = json.loads(execute(['docker', 'image', 'inspect', image['tag'], '--format', '{{json .}}'], root))
        expected = image['id']
        if item['Id'] != expected:
            if manifest_ids is None:
                manifest_ids = package_provenance.loaded_manifest_ids(root, metadata['images'])
            expected = manifest_ids.get(image['tag'], expected)
        if item['Id'] != expected or item['Os'] + '/' + item['Architecture'] != metadata['platform'] or item['Config'].get('Labels', {}).get('org.opencontainers.image.revision') != metadata['source_sha']:
            raise RuntimeError('Loaded image identity, platform or source differs')
        images[service] = item['Id']
    return images


def verify(root, metadata, record, fingerprint, allow_unsigned_local):
    bootstrap = json.loads((root / '.aiblue-install/bootstrap.json').read_text())
    origin = urlsplit(bootstrap['url'])
    if not record or not fingerprint:
        if not (allow_unsigned_local and origin.scheme == 'http' and origin.hostname in ('localhost', '127.0.0.1', '::1')):
            raise RuntimeError('Unsigned operation is restricted to explicit loopback tests')
        if metadata.get('image_archive_sha256') != package_provenance.legacy.digest(root / 'pilot-images.tar.gz'):
            raise RuntimeError('Unsigned local image archive checksum differs')
        return False
    verified = package_provenance.verify(root, record, metadata['source_sha'], fingerprint)
    statement = json.loads((root / package_provenance.MANIFEST).read_text())
    if not verified['signed'] or not set(FILES).issubset(statement['subjects']):
        raise RuntimeError('Installation files are not covered by signed provenance')
    return True


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('action', choices=['install', 'resume', 'status', 'stop', 'upgrade'])
    parser.add_argument('--directory', type=Path, default=Path.cwd())
    parser.add_argument('--record', type=Path)
    parser.add_argument('--fingerprint')
    parser.add_argument('--allow-unsigned-local', action='store_true')
    parser.add_argument('--target', type=Path)
    parser.add_argument('--compatibility-record', type=Path)
    parser.add_argument('--compatibility-signature', type=Path)
    parser.add_argument('--compatibility-key', type=Path)
    parser.add_argument('--migration-reconciled', action='store_true')
    args = parser.parse_args()
    root = args.directory.resolve()
    if args.action == 'upgrade':
        if args.allow_unsigned_local or not all([args.target, args.record, args.fingerprint, args.compatibility_record, args.compatibility_signature, args.compatibility_key]):
            raise ValueError('Signed target and signed exact compatibility edge required')
        from community_compatibility import verify_record
        from community_upgrade import transition
        from community_upgrade_docker import DockerUpgrade
        import hashlib
        proof, digest = verify_record(args.compatibility_record, args.compatibility_signature, args.compatibility_key, args.fingerprint)
        private = root / '.aiblue-install'
        identity = {'compatibility_sha256': digest, 'configuration_sha256': package_provenance.legacy.digest(private / 'runtime.env'), 'target': str(args.target.resolve())}
        work = root.parent / ('.aiblue-upgrade-' + hashlib.sha256(json.dumps(identity, sort_keys=True).encode()).hexdigest()[:24])
        work.mkdir(mode=0o700, exist_ok=True)
        if work.is_symlink(): raise ValueError('Unsafe upgrade workspace')
        backend = DockerUpgrade(root, args.target, args.record, args.fingerprint, proof, work, args.migration_reconciled)
        transition(private, identity, backend)
        print('Upgrade completed. Configuration and named volumes retained; backup and prior release preserved.')
        return
    metadata = json.loads((root / 'community-installation.json').read_text())
    signed = verify(root, metadata, args.record, args.fingerprint, args.allow_unsigned_local)
    context = execute(['docker', 'context', 'inspect', '--format', '{{.Endpoints.docker.Host}}'], root).decode().strip()
    if os.environ.get('DOCKER_HOST', '').startswith(('ssh:', 'tcp:', 'http:', 'https:')) or not context.startswith('unix://'):
        raise RuntimeError('Run on the intended host with its local Docker socket')
    bootstrap = json.loads((root / '.aiblue-install/bootstrap.json').read_text())
    project = bootstrap['project']
    base = compose(root)
    if not signed:
        origin = urlsplit(bootstrap['url'])
        local_override = root / '.aiblue-install/local-only.yaml'
        text = 'services:\n    web:\n        ports: ["127.0.0.1:' + str(origin.port or 80) + ':80"]\n        networks: [front, backend, local-http]\nnetworks:\n    local-http: {}\n'
        if local_override.exists() and local_override.read_text() != text:
            raise RuntimeError('Existing local port configuration differs')
        if not local_override.exists():
            with local_override.open('x') as stream: stream.write(text)
            local_override.chmod(0o600)
        base += ['-f', str(local_override)]
    setup = base + ['-f', str(root / 'docker/production/compose.community-setup.yaml')]
    if args.action == 'stop':
        execute(base + ['stop'], root)
        print('Only this Community project was stopped; named volumes retained.')
        return
    if args.action == 'status':
        print(execute(base + ['ps', '--format', 'table {{.Service}}\t{{.State}}\t{{.Health}}'], root).decode())
        return
    marker = root / '.aiblue-install/started.json'
    identity = {'project': project, 'configuration_sha256': package_provenance.legacy.digest(root / '.aiblue-install/runtime.env')}
    existing_volumes = execute(['docker', 'volume', 'ls', '--filter', 'label=com.docker.compose.project=' + project, '--format', '{{.Name}}'], root).strip()
    existing_containers = execute(base + ['ps', '-aq'], root).strip()
    if marker.exists():
        if json.loads(marker.read_text()) != identity: raise RuntimeError('Existing project configuration identity differs')
    elif existing_volumes or existing_containers:
        raise RuntimeError('Project name already has resources; choose an unused installation identity. Nothing was changed.')
    else:
        with marker.open('x') as stream: json.dump(identity, stream)
        marker.chmod(0o600)
    if (root / '.aiblue-install/operational.json').exists():
        raise RuntimeError('This installation is already operational; setup was not reopened. Use the documented normal start/stop commands.')
    execute(['docker', 'image', 'load', '-i', str(root / 'pilot-images.tar.gz')], root)
    loaded_images(root, metadata)
    execute(base + ['--profile', 'operations', 'run', '--rm', '--no-deps', 'volume-init'], root)
    execute(base + ['up', '-d', '--wait', 'postgres', 'redis'], root)
    check = 'require "vendor/autoload.php"; $app=require "bootstrap/app.php"; $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); $p=config("installer.path"); if(!is_file($p."/state.json"))exit(is_file($p."/sealed")?2:1); $s=json_decode(file_get_contents($p."/state.json"),true); if(!is_array($s)||!hash_equals($s["key_sha256"]??"",hash("sha256",config("app.key"))))exit(2); $sealed=is_file($p."/sealed"); if($sealed||($s["stage"]??null)==="completed")exit($sealed&&($s["stage"]??null)==="completed"?0:2); exit(in_array($s["stage"]??null,["prepared","migrating","migrated","initializing"],true)?1:2);'
    probe = subprocess.run(base + ['run', '--rm', '--no-deps', 'app', 'php', '-r', check], cwd=root, capture_output=True)
    if probe.returncode == 2:
        raise RuntimeError('Sealed installation does not match this configuration; setup was not opened')
    if probe.returncode not in (0, 1):
        raise RuntimeError('Installation state could not be inspected safely')
    if probe.returncode == 1:
        execute(setup + ['up', '-d', 'app', 'web', *PROCESSORS], root)
        if signed:
            execute(setup + ['up', '-d', 'edge'], root)
        exists = 'exit(is_file("/var/www/html/storage/app/installer/state.json") ? 0 : 1);'
        probe = subprocess.run(setup + ['exec', '-T', 'app', 'php', '-r', exists], cwd=root, capture_output=True)
        if probe.returncode:
            execute(setup + ['exec', '-T', 'app', 'php', 'artisan', 'platform:prepare-installation'], root)
        print('Open ' + bootstrap['url'] + '/install. Keep this coordinator running.', flush=True)
        print('Privately read /var/www/html/storage/app/installer/ownership.key in this project app container; never paste it in chat.', flush=True)
        while True:
            probe = subprocess.run(setup + ['exec', '-T', 'app', 'php', '-r', check], cwd=root, capture_output=True)
            if probe.returncode == 0: break
            if probe.returncode not in (0, 1): raise RuntimeError('Installation state could not be verified; no runtime workers started. Correct services or restore the matching state, then resume.')
            time.sleep(5)
    # Drop migration credentials before enabling ordinary operational workers.
    execute(base + ['up', '-d', '--force-recreate', 'app'], root)
    container = execute(base + ['ps', '-q', 'app'], root).decode().strip()
    environment = json.loads(execute(['docker', 'inspect', container, '--format', '{{json .Config.Env}}'], root))
    if any(line.startswith('DB_MIGRATOR_PASSWORD=') for line in environment):
        raise RuntimeError('Migration credential remains in runtime; no workers started')
    if signed:
        from community_update_bridge import provision_installed_state_reader
        provision_installed_state_reader(root / '.aiblue-install', project)
    execute(base + ['up', '-d', 'web', *WORKERS, *PROCESSORS], root)
    with (root / '.aiblue-install/operational.json').open('x') as stream: json.dump(identity, stream)
    (root / '.aiblue-install/operational.json').chmod(0o600)
    print('Installation sealed; privileged bootstrap environment removed; workers started. Check /ready and complete email/MFA onboarding.')


if __name__ == '__main__':
    try:
        main()
    except (RuntimeError, ValueError, OSError, KeyError) as error:
        raise SystemExit(str(error) if isinstance(error, RuntimeError) else 'Setup coordinator refused. Existing configuration and volumes were preserved.')
