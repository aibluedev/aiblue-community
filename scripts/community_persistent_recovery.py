"""Fixed persistent inverse within the existing host lock/journal.

No manifest supplies commands, paths or authority. Native runtime admission and
the full signed-image qualification remain separate release gates.
"""
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import stat
import subprocess
import tarfile
import tempfile
import uuid
from copy import deepcopy

from community_compatibility import bounded, unique_fields
from community_docker_inventory import active_paths, composition_record, descriptor_files, INSPECT, HEX
from community_observation import execution_predecessor, private_bytes, record, digest
from community_preservation import (MOUNTS, VOLUME, capture_subjects, file_digest,
                                    normalize_mounts, verify_archive_restore, write_restore_stream)
from community_recovery_bootstrap import verified_checkpoint
from community_update_plan import require
from community_upgrade import write

RESTART = '{{json .HostConfig.RestartPolicy.Name}}'
PROCESSORS = ('parser', 'word-parser', 'audio-parser', 'website-fetcher')
IDLE_EXCHANGE = (
    'foreach(["/x0","/x1","/x2"] as $p){'
    'if(!is_dir($p)||is_link($p)){exit(74);}'
    'foreach(new DirectoryIterator($p) as $f){'
    'if($f->isDot()){continue;}'
    'if($f->isLink()||preg_match("/\\.(job|tmp|bin|result|audiojob|audiotmp|audioresult|audiowriting|wav)$/D",$f->getFilename())){exit(74);}}'
    '$l=$p."/exports/conversion.lock";if(file_exists($l)){$f=fopen($l,"rb");'
    'if(!$f||!flock($f,LOCK_EX|LOCK_NB)){exit(74);}flock($f,LOCK_UN);fclose($f);}}'
)
RECEIVER = ('require "/restore.php";try{$r=communityRestorePayload("/checkpoint",STDIN);'
            'echo json_encode($r,JSON_THROW_ON_ERROR);}catch(Throwable $e){exit(74);}')
MAINTENANCE = ('require "vendor/autoload.php";$a=require "bootstrap/app.php";'
               '$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();'
               'exit($a->isDownForMaintenance()?0:74);')
INTERNAL_HEALTH = ('require "vendor/autoload.php";$a=require "bootstrap/app.php";'
                   '$a->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();'
                   '$d=Illuminate\\Support\\Facades\\DB::connection();'
                   '$r=$d->selectOne("select current_user as role, rolsuper, rolbypassrls from pg_roles where rolname=current_user");'
                   'exit($r && $r->role==="platform_runtime" && !$r->rolsuper && !$r->rolbypassrls?0:74);')


def compose(host, item):
    args = ['docker', 'compose', '--env-file', str(host.private / 'compose.env'), '-p', item['project']]
    for path in active_paths(item):
        args.extend(['-f', path])
    return args


def window(host):
    journal = record(host.private / 'upgrade.json')
    require(not journal.get('completed') and 'reopen' not in journal.get('steps', [])
            and journal.get('inflight') != 'reopen',
            'Post-release snapshot restore requires separate data reconciliation')
    return journal


def variants(host):
    from community_platform_observation import verify_platform_images
    old_record, mapping = host.platform_observation_inputs
    manifest_name = getattr(host, 'platform_manifest', 'community-provenance.json')
    predecessor = execution_predecessor(host.work, host.private)
    sources = [predecessor, host.old_root / manifest_name,
               old_record / manifest_name, host.target / manifest_name,
               host.record / manifest_name, mapping.record, mapping.signature, mapping.public_key]
    after_path = host.work / 'after-observation.json'
    if after_path.exists():
        sources.append(after_path)
    pins = [(str(p), hashlib.sha256(bounded(p)).hexdigest()) for p in sources]
    if hasattr(host, '_recovery_variant_cache'):
        previous, values = host._recovery_variant_cache
        require(pins == previous, 'Authenticated recovery inputs changed')
        # composition_record rechecks every descriptor, not merely this JSON.
        for value in values:
            for item in value['descriptors']:
                require(file_digest(Path(item['path'])) == item['sha256'], 'Recovery descriptor changed')
        return values
    original = composition_record(predecessor)
    require(original['inventory'] == host.runtime_plan['before']
            and hashlib.sha256(private_bytes(predecessor)).hexdigest()
                == host.recovery_original_admission.composition_sha256,
            'Original persistent recovery custody differs')
    require({'edge', 'postgres', 'redis', *PROCESSORS, *host.runtime_services} <= set(original['services'])
            and original['project'] == host.bootstrap['project'], 'Complete recovery service cohort required')
    verify_images = getattr(host, 'verify_platform_image_binding', verify_platform_images)
    verify_images(original, host.old_root, host._bound_platform_subject('before'), host.runtime_services)
    result = [original]
    path = host.work / 'after-observation.json'
    if path.exists():
        after = composition_record(path)
        require(after['inventory'] == host.runtime_plan['after'] and after['project'] == original['project']
                and set(after['services']) == set(original['services']), 'Forward recovery custody differs')
        verify_images(after, host.target, host._bound_platform_subject('after'), host.runtime_services)
        result.append(after)
    host._recovery_variant_cache = (pins, result)
    return result


def exclusive_mount(host, identity, *, allowed_running=()):
    ids = host.call(['docker', 'ps', '--no-trunc', '--quiet']).decode().splitlines()
    require(all(HEX.fullmatch(v) for v in ids), 'Exact persistent mount users required')
    for cid in ids:
        mounts = normalize_mounts(host.call(['docker', 'inspect', '--format', MOUNTS, cid]))
        def shares(m):
            if m['type'] != identity['type']:
                return False
            if identity['type'] != 'bind':
                return m['source'] == identity['source']
            left, right = Path(m['source']), Path(identity['source'])
            return left == right or left in right.parents or right in left.parents
        if any(shares(m) for m in mounts):
            require(cid in allowed_running, 'Persistent mount has another running writer')


def cohort(host, *, stopped=False):
    choices = variants(host)
    original = choices[0]
    command = compose(host, original)
    result = {}
    for service in original['services']:
        cid = host.call(command + ['ps', '-a', '-q', service]).decode().strip()
        require(HEX.fullmatch(cid) and cid not in {v['id'] for v in result.values()}, 'Exact recovery container required')
        value = json.loads(host.call(['docker', 'inspect', '--format', INSPECT, cid]), object_pairs_hook=unique_fields)
        require(type(value) is dict and set(value) == {'project', 'service', 'image', 'running', 'files'}
                and type(value['running']) is bool and value['project'] == original['project']
                and value['service'] == service
                and any(value['image'] == v['services'][service] and value['files'] == descriptor_files(v, service)
                        for v in choices), 'Unadmitted recovery container or descriptor drift')
        if stopped:
            require(value['running'] is (service == 'postgres'), 'Recovery writers or infrastructure not fenced')
            if service != 'postgres':
                require(json.loads(host.call(['docker', 'inspect', '--format', RESTART, cid])) == 'no',
                        'Stopped recovery service can restart')
        result[service] = {'id': cid, 'running': value['running']}
    ids = host.call(['docker', 'ps', '-a', '--no-trunc', '--quiet', '--filter',
                     'label=com.docker.compose.project=' + original['project']]).decode().splitlines()
    require(len(ids) == len(set(ids)) and set(ids) == {v['id'] for v in result.values()},
            'Unexpected recovery project container')
    if stopped:
        for service, state in host.recovery_original_admission.services.items():
            mounts = normalize_mounts(host.call(['docker', 'inspect', '--format', MOUNTS, result[service]['id']]))
            for declared in state['private_mounts']:
                require(declared in mounts and not any(
                    m['target'].startswith(declared['target'] + '/') and m not in state['private_mounts'] for m in mounts),
                    'Persistent recovery mount source or shadow changed')
                if declared['type'] == 'volume':
                    volume = json.loads(host.call(['docker', 'volume', 'inspect', '--format', VOLUME, declared['source']]))
                    require(volume in ({'name': declared['source'], 'driver': 'local', 'scope': 'local', 'options': None},
                                       {'name': declared['source'], 'driver': 'local', 'scope': 'local', 'options': {}}),
                            'Unadmitted recovery volume backing')
                if declared['type'] != 'tmpfs':
                    exclusive_mount(host, declared)
        # Derive PostgreSQL data storage from the authenticated descriptor/env
        # chain. Do not infer a project volume name or inspect environment data.
        rendered = json.loads(host.call(command + ['config', '--format', 'json', '--no-env-resolution']),
                              object_pairs_hook=unique_fields)
        entries = [v for v in rendered['services']['postgres'].get('volumes', [])
                   if v.get('target') == '/var/lib/postgresql/data']
        require(len(entries) == 1 and entries[0].get('type') == 'volume', 'Declared PostgreSQL data volume required')
        name = rendered['volumes'][entries[0]['source']]['name']
        actual = normalize_mounts(host.call(['docker', 'inspect', '--format', MOUNTS, result['postgres']['id']]))
        expected = {'target': '/var/lib/postgresql/data', 'type': 'volume', 'source': name, 'read_only': False}
        require(expected in actual and not any(m['target'].startswith(expected['target'] + '/') for m in actual),
                'PostgreSQL data mount differs from authenticated descriptor')
        volume = json.loads(host.call(['docker', 'volume', 'inspect', '--format', VOLUME, name]))
        require(volume in ({'name': name, 'driver': 'local', 'scope': 'local', 'options': None},
                          {'name': name, 'driver': 'local', 'scope': 'local', 'options': {}}),
                'Unadmitted PostgreSQL volume backing')
        exclusive_mount(host, expected, allowed_running=(result['postgres']['id'],))
    return original, result


def helper(host, identity, *, readonly):
    require(identity['type'] in ('bind', 'volume') and ',' not in identity['source'], 'Admitted persistent mount required')
    if identity['type'] == 'bind':
        require(Path(identity['source']).resolve() == Path(identity['source']) and Path(identity['source']).exists(),
                'Original private bind is missing or changed')
    mount = 'type=' + identity['type'] + ',src=' + identity['source'] + ',dst=/checkpoint' + (',readonly' if readonly else '')
    return ['docker', 'run', '--rm', '--pull', 'never', '--network', 'none', '--read-only', '--user', '0:0', '--cap-drop', 'ALL',
            '--cap-add', 'DAC_OVERRIDE', '--cap-add', 'CHOWN', '--cap-add', 'FOWNER',
            '--security-opt', 'no-new-privileges:true', '--mount', mount]


def idle_processors(host):
    # The original observed mounts, not caller paths or current PHP config,
    # identify the three fixed credential-free broker exchanges.
    mounts = host.recovery_original_admission.services['app']['mounts']
    roots = ['/var/www/html/storage/app/parser', '/var/www/html/storage/app/parser-word',
             '/var/www/html/storage/app/website-exchange']
    args = ['docker', 'run', '--rm', '--pull', 'never', '--network', 'none', '--read-only', '--user', '82:82',
            '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges:true']
    for number, root in enumerate(roots):
        values = [m for m in mounts if m['target'] == root]
        require(len(values) == 1 and values[0]['type'] == 'volume', 'Original processor exchange volume required')
        args += ['--mount', 'type=volume,src=' + values[0]['source'] + ',dst=/x' + str(number) + ',readonly']
    host.call(args + ['--entrypoint', 'php', host.recovery_image(), '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', IDLE_EXCHANGE])


PROCESSOR_COMMANDS = {
    'parser': ('/usr/bin/python3', '/parser.py'),
    'word-parser': ('/usr/bin/python3', '/word_service.py'),
    'audio-parser': ('python', '/audio.py'),
    'website-fetcher': ('python3', '/worker/service.py'),
}
# Runs inside the previously image-verified processor as its normal restricted user.
# Return only a handled graceful signal. No raw /proc contents leave the container.
PROCESSOR_SIGNAL = r"""
from pathlib import Path
import signal, sys
expected = sys.argv[1:]
actual = Path('/proc/1/cmdline').read_bytes().rstrip(b'\0').decode().split('\0')
if actual != expected:
    sys.exit(74)
fields = dict(line.split(':', 1) for line in Path('/proc/1/status').read_text().splitlines())
if any(fields[key].split() != ['82'] * 4 for key in ('Uid', 'Gid')):
    sys.exit(74)
blocked = int(fields['SigBlk'], 16) | int(fields['SigIgn'], 16)
caught = int(fields['SigCgt'], 16)
for sig in (signal.SIGTERM, signal.SIGINT):
    bit = 1 << (sig.value - 1)
    if caught & bit and not blocked & bit:
        print(sig.name)
        break
else:
    sys.exit(74)
"""


def processor_signal(host, service, container):
    executable, script = PROCESSOR_COMMANDS[service]
    result = host.call(['docker', 'exec', '--user', '82:82', container,
                        executable, '-I', '-S', '-c', PROCESSOR_SIGNAL, executable, '-B', script])
    require(result in (b'SIGTERM\n', b'SIGINT\n'), 'Verified graceful processor signal required')
    return result.decode('ascii').strip()


def quiesce(host, plan):
    host._assert_recovery_context(plan, getattr(host, 'recovery_original_admission', None), phase='quiesce')
    window(host)
    _, rows = cohort(host)
    ids = [v['id'] for s, v in rows.items() if s != 'postgres']
    host.call(['docker', 'update', '--restart=no', *ids])
    # Unlimited graceful stop: Docker must never escalate a paid writer to KILL.
    def stop(service, signal='SIGTERM'):
        if rows[service]['running']:
            host.call(['docker', 'stop', '--signal', signal, '--timeout', '-1', rows[service]['id']])
    stop('edge')
    if rows['app']['running']:
        host.call(host.base + ['exec', '-T', 'app', 'php', 'artisan', 'down'])
    for service in sorted(host.runtime_services, key=lambda s: (s != 'scheduler', s)):
        if service != 'app':
            stop(service)
    stop('app', 'SIGQUIT')
    idle_processors(host)
    for service in PROCESSORS:
        if rows[service]['running']:
            graceful = processor_signal(host, service, rows[service]['id'])
            stop(service, graceful)
    idle_processors(host)
    for service in rows:
        if service not in {'postgres', 'edge', 'app', *host.runtime_services, *PROCESSORS}:
            stop(service)
    # Explicitly stop Redis after all publishers and processors; SIGTERM flushes
    # its persisted state. PostgreSQL remains up only for the controlled inverse.
    stop('redis')
    cohort(host, stopped=True)
    work_fence(host)
    host._assert_recovery_context(plan, host.recovery_original_admission, phase='quiesce')


def work_fence(host):
    require(host.sql("SELECT count(*) FROM ai_runs WHERE state IN ('running','cancelling','reconciling')").strip() == b'0'
            and host.sql("SELECT count(*) FROM ai_processing_operations WHERE state IN ('preparing','sending','reconciling')").strip() == b'0',
            'Active or uncertain provider outcome requires reconciliation; no work replayed')


def stream_command(host, args, source):
    process = subprocess.Popen(args, cwd=host.current, stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                               stderr=subprocess.DEVNULL)
    try:
        try:
            shutil.copyfileobj(source, process.stdin, length=1024 * 1024)
            process.stdin.close()
        except (BrokenPipeError, OSError):
            process.stdin.close()
            process.wait()
            raise RuntimeError('Private inverse stream failed; ingress remains closed') from None
        output = process.stdout.read(65537)
        require(process.wait() == 0 and len(output) <= 65536, 'Private inverse command failed; ingress remains closed')
        return output
    finally:
        process.stdout.close()
        if process.poll() is None:
            process.terminate()
            process.wait()


def db_fingerprint(host, database):
    raw = host.sql("SELECT coalesce(json_agg(json_build_array(schemaname,tablename) ORDER BY schemaname,tablename),'[]') "
                   "FROM pg_tables WHERE schemaname NOT IN ('pg_catalog','information_schema') "
                   "AND schemaname NOT LIKE 'pg_toast%'", database)
    tables = json.loads(raw, object_pairs_hook=unique_fields)
    require(type(tables) is list and len(tables) <= 10000, 'Bounded restored database inventory required')
    hashes = {}
    for pair in tables:
        require(type(pair) is list and len(pair) == 2 and all(isinstance(p, str) for p in pair), 'Exact table identity required')
        quoted = '.'.join('"' + name.replace('"', '""') + '"' for name in pair)
        # Stream fixed-size row digests; never buffer rows or a whole-table
        # string aggregate in Python/PostgreSQL. No row contents reach output.
        query = ("COPY (SELECT encode(sha256(convert_to(row_to_json(t)::text,'UTF8')),'hex') h FROM "
                 + quoted + ' t ORDER BY h) TO STDOUT')
        fd, name = tempfile.mkstemp(prefix='.inverse-table-', dir=host.work)
        os.close(fd)
        path = Path(name)
        path.unlink()  # capture_private_stream requires exclusive creation
        host.capture_private_stream(host.base + ['exec', '-T', 'postgres', 'psql', '-U', 'platform_migrator',
                                     '-d', database, '-qAt', '-v', 'ON_ERROR_STOP=1', '-c', query], path)
        value, count = hashlib.sha256(), 0
        with path.open('rb') as stream:
            for line in stream:
                require(re.fullmatch(rb'[a-f0-9]{64}\n', line), 'Restored row digest unavailable')
                value.update(line)
                count += 1
        hashes[json.dumps(pair)] = {'rows': count, 'sha256': value.hexdigest()}
    return {'table_count': len(tables), 'sha256': digest(hashes)}


def restore(host, plan):
    host._assert_recovery_context(plan, host.recovery_original_admission)
    window(host)
    cohort(host, stopped=True)
    idle_processors(host)
    receipt = record(host.work / 'backup-receipt.json')
    checkpoint = verified_checkpoint(host.work, receipt)
    manifest = record(checkpoint / 'manifest.json')
    expected = capture_subjects(host.recovery_original_admission, durable=True)
    # The historical object archive is redundant only when these fixed storage
    # roots are actually covered by the authenticated persistent mount cohort.
    # Never silently skip objects outside the admitted inverse footprint.
    mounts = host.recovery_original_admission.services['app']['private_mounts']
    for root in ('/var/www/html/storage/app/private', '/var/www/html/storage/app/installer',
                 '/var/www/html/storage/framework'):
        covering = [m for m in mounts if m['type'] in ('bind', 'volume') and not m['read_only']
                    and (root == m['target'] or root.startswith(m['target'] + '/'))]
        require(bool(covering), 'Original object storage is outside the authenticated inverse footprint')
    require(all(manifest.get(k) == v for k, v in expected.items()) and set(manifest['captured']) == set(expected['subjects']),
            'Original persistent checkpoint coverage differs')
    reserve = 8 * 1024 ** 3 + 6 * sum(v['bytes'] for v in manifest['captured'].values())
    docker_root = Path(host.call(['docker', 'info', '--format', '{{.DockerRootDir}}']).decode().strip())
    require(docker_root.is_absolute() and shutil.disk_usage(host.work).free >= reserve
            and shutil.disk_usage(docker_root).free >= reserve, 'Insufficient reserved persistent inverse capacity')
    stage = Path(tempfile.mkdtemp(prefix='.persistent-inverse-', dir=host.work))
    image = host.recovery_image()
    receiver = Path(__file__).with_name('community_restore_payload.php').resolve()
    receiver_sha = file_digest(receiver)
    framed = {}
    # Validate every subject before the first destructive operation.
    for key, subject in expected['subjects'].items():
        if subject['identity']['type'] != 'tmpfs':
            framed[key] = write_restore_stream(checkpoint / (key + '.tar'), stage / (key + '.stream'),
                                               manifest['captured'][key], stage / (key + '.validated'))
    payload = host.work / 'recovery-verified/payload.tar'
    def restore_database(database):
        with tarfile.open(payload, 'r:') as source:
            members = [m for m in source.getmembers() if m.name == 'database.dump']
            require(len(members) == 1 and members[0].isfile(), 'Exact original database stream required')
            with source.extractfile(members[0]) as stream:
                host.stream_private(host.base + ['exec', '-T', 'postgres', 'pg_restore', '-U', 'platform_migrator',
                                    '--exit-on-error', '--single-transaction', '--no-owner', '-d', database], stream)
    validation = 'aiblue_inverse_verify_' + uuid.uuid4().hex
    host.sql('CREATE DATABASE ' + validation + ' TEMPLATE template0', 'postgres')
    restore_database(validation)
    database = db_fingerprint(host, validation)
    host._assert_recovery_context(plan, host.recovery_original_admission)
    cohort(host, stopped=True)
    require(host.sql("SELECT count(*) FROM pg_stat_activity WHERE datname='aiblue_platform' AND pid<>pg_backend_pid()",
                     'postgres').strip() == b'0', 'Application database still has active clients')
    host.sql('DROP DATABASE aiblue_platform', 'postgres')
    host.sql('CREATE DATABASE aiblue_platform TEMPLATE template0', 'postgres')
    restore_database('aiblue_platform')
    require(db_fingerprint(host, 'aiblue_platform') == database, 'Actual database restoration differs from the checkpoint')
    subjects = {}
    for key, frame in framed.items():
        host._assert_recovery_context(plan, host.recovery_original_admission)
        cohort(host, stopped=True)
        require(file_digest(receiver) == receiver_sha and file_digest(stage / (key + '.stream')) == frame['stream_sha256'],
                'Fixed inverse receiver or stream changed')
        identity = expected['subjects'][key]['identity']
        args = helper(host, identity, readonly=False) + ['--interactive', '--mount', 'type=bind,src=' + str(receiver) + ',dst=/restore.php,readonly',
                '--entrypoint', 'php', image, '-d', 'display_errors=0', '-d', 'log_errors=0', '-r', RECEIVER]
        with (stage / (key + '.stream')).open('rb') as stream:
            result = json.loads(host.stream_private(args, stream), object_pairs_hook=unique_fields)
        require(result == {'restored': True, 'entry_count': frame['entry_count'], 'bytes': frame['bytes']},
                'Persistent inverse receiver did not verify its subject')
        after = stage / (key + '.readback.tar')
        tar_args = ['-C', '/checkpoint', '.'] if frame['root_kind'] == 'directory' else ['-C', '/', 'checkpoint']
        host.capture_private_stream(helper(host, identity, readonly=True) + ['--entrypoint', 'tar', image, '-cf', '-', *tar_args], after)
        actual = verify_archive_restore(after, stage / (key + '.readback'))
        original = manifest['captured'][key]
        require(all(actual[k] == original[k] for k in ('tree_sha256', 'entry_count', 'bytes')),
                'Persistent bytes or numeric ownership differ after inverse')
        subjects[key] = actual['tree_sha256']
    host._assert_recovery_context(plan, host.recovery_original_admission)
    cohort(host, stopped=True)
    host.prepare_recovery_configuration(plan, host.recovery_original_admission)
    host.bind_recovery_runtime(plan)
    integrity = {'schema': 'aiblue.community.persistent-inverse.v1', 'plan_sha256': plan['plan_sha256'],
                 'payload_sha256': receipt['payload_sha256'], 'database': database, 'subjects': subjects,
                 'validation_database': validation, 'receiver_sha256': receiver_sha}
    write(host.work / 'persistent-inverse.json', integrity)
    host.recovery_integrity_sha256 = file_digest(host.work / 'persistent-inverse.json')
    return integrity


def integrity(host, plan):
    path = host.work / 'persistent-inverse.json'
    require(file_digest(path) == getattr(host, 'recovery_integrity_sha256', None),
            'Persistent inverse verification receipt changed')
    value = record(path)
    receipt = record(host.work / 'backup-receipt.json')
    expected = capture_subjects(host.recovery_original_admission, durable=True)
    checkpoint = record(host.work / 'recovery-verified/preservation/manifest.json')
    subjects = {k: checkpoint['captured'][k]['tree_sha256'] for k, v in expected['subjects'].items()
                if v['identity']['type'] != 'tmpfs'}
    require(value.get('schema') == 'aiblue.community.persistent-inverse.v1'
            and value.get('plan_sha256') == plan['plan_sha256']
            and value.get('payload_sha256') == receipt['payload_sha256'] and value.get('subjects') == subjects,
            'Persistent inverse coverage differs from original checkpoint')
    return value


def health(host, plan):
    host._assert_recovery_context(plan, host.recovery_original_admission, phase='recovery_health')
    window(host)
    cohort(host, stopped=True)
    value = integrity(host, plan)
    require(db_fingerprint(host, 'aiblue_platform') == value['database'],
            'Restored database changed before cold boot')
    idle_processors(host)
    work_fence(host)
    for service, process in host.recovery_original_admission.processes.items():
        if service != 'heartbeat-worker':
            require(not any(arg == '--force' or arg.startswith('--force=') for arg in process['argv']),
                    'Business runtime cannot bypass the recovery maintenance fence')
    host.call(host.recovery_base + ['up', '-d', '--no-deps', '--force-recreate', '--pull', 'never', 'redis'])
    require(host.call(host.recovery_base + ['exec', '-T', 'redis', 'redis-cli', 'PING']).strip() == b'PONG',
            'Restored Redis is not healthy')
    original = variants(host)[0]
    services = [s for s in original['services'] if s not in ('postgres', 'redis', 'edge')]
    # The authenticated seed entrypoint restores each tmpfs BEFORE PHP exec.
    # Recreate from the signed chain also restores the original restart policy.
    host.call(host.recovery_base + ['up', '-d', '--no-deps', '--force-recreate', '--pull', 'never', *services])
    host.verify_recovered_composition(plan)
    host.call(host.recovery_base + ['exec', '-T', 'app', 'php', '-r', MAINTENANCE])
    host.call(host.recovery_base + ['exec', '-T', 'app', 'php', '-r', INTERNAL_HEALTH])
    host.prepare_workers(host.recovery_base)
    host.call(host.recovery_base + ['exec', '-T', 'app', 'php', '-r', MAINTENANCE])
    host.verify_recovered_composition(plan)
    host._assert_recovery_context(plan, host.recovery_original_admission, phase='recovery_health')


def reopen(host, plan):
    from community_docker_inventory import verify_docker_composition
    host._assert_recovery_context(plan, host.recovery_original_admission, phase='reopen_recovery')
    window(host)
    integrity(host, plan)
    host.verify_recovered_composition(plan)
    host.call(host.recovery_base + ['exec', '-T', 'app', 'php', '-r', MAINTENANCE])
    expected = deepcopy(composition_record(host.recovery_observation))
    expected['service_descriptors']['edge'] = list(expected['active_descriptors'])
    destination = host.work / 'recovered-active-composition.json'
    require(not destination.exists() and not destination.is_symlink(), 'Existing ingress release requires reconciliation')
    write(destination, expected)
    installed_record, _ = host.platform_observation_inputs
    # Persist the full selected chain, not merely its final image override.
    # The original admission and recovery expectation are never overwritten.
    marker = {
        'schema': 'aiblue.community.current-release.v2', 'source_sha': plan['before']['source_sha'],
        'previous_source': plan['after']['source_sha'], 'package': str(host.old_root),
        'signature_record': str(installed_record), 'composition_record': str(destination)}
    if hasattr(host, 'recovered_release_marker'):
        marker = host.recovered_release_marker(plan, destination)
    write(host.private / 'current-release.json', marker)
    host._assert_recovery_context(plan, host.recovery_original_admission, phase='reopen_recovery')
    # IndependentRecovery just observed the full original installation and
    # rights under the same approval. No business queue is released earlier.
    # Verification can outlive the heartbeat generated during recovery_health.
    # Wait for a new real heartbeat while the application and ingress stay closed.
    host.require_fresh_worker_readiness(host.recovery_base)
    if hasattr(host, 'release_recovery_application'):
        host.release_recovery_application(plan)
    else:
        host.call(host.recovery_base + ['exec', '-T', 'app', 'php', 'artisan', 'up'])
    host.call(host.recovery_base + ['exec', '-T', 'web', 'wget', '-q', '-O', '/dev/null', 'http://127.0.0.1/ready'])
    host.call(host.recovery_base + ['up', '-d', '--no-deps', '--force-recreate', '--pull', 'never', 'edge'])
    verify_docker_composition(destination, host.call, project=expected['project'],
                              services=tuple(expected['services']), env_file=host.private / 'compose.env')
    host._assert_recovery_context(plan, host.recovery_original_admission, phase='reopen_recovery')


def close_ingress(host, plan, phase):
    """Best effort is never a successful closure receipt; every check must pass.

    Never repeat a data inverse after an uncertain helper or public boundary.
    Do not touch a foreign project/container after identity drift.
    """
    from community_docker_inventory import INSPECT, HEX
    host._assert_recovery_context(plan, host.recovery_original_admission, phase=phase)
    expected = variants(host)[0]
    command = getattr(host, 'recovery_base', compose(host, expected))
    for service in ('edge', 'app', *[s for s in host.runtime_services if s != 'app']):
        cid = host.call(command + ['ps', '-a', '-q', service]).decode().strip()
        require(HEX.fullmatch(cid), 'Exact failed-recovery service required')
        row = json.loads(host.call(['docker', 'inspect', '--format', INSPECT, cid]), object_pairs_hook=unique_fields)
        allowed_images = {v['services'][service] for v in variants(host)}
        require(row.get('project') == expected['project'] and row.get('service') == service
                and row.get('image') in allowed_images, 'Failed-recovery closure identity differs')
        host.call(['docker', 'update', '--restart=no', cid])
        if row.get('running'):
            if service == 'app':
                host.call(command + ['exec', '-T', 'app', 'php', 'artisan', 'down'])
            host.call(['docker', 'stop', '--signal', 'SIGQUIT' if service == 'app' else 'SIGTERM',
                       '--timeout', '-1', cid])
        actual = json.loads(host.call(['docker', 'inspect', '--format', INSPECT, cid]), object_pairs_hook=unique_fields)
        require(actual.get('running') is False, 'Failed recovery service still running')
    host._assert_recovery_context(plan, host.recovery_original_admission, phase=phase)
