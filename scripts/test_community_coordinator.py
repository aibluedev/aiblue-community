"""SIMULATED host commands only; no Docker processes or installation are started."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
import communityctl


class CoordinatorTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='aiblue-SIMULATED-coordinator-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.private = self.root / '.aiblue-install'
        self.private.mkdir()
        (self.private / 'bootstrap.json').write_text(json.dumps({'project': 'aiblue-community-simulated', 'url': 'http://localhost:8099'}))
        (self.private / 'runtime.env').write_text('SIMULATED=true\n')
        (self.root / 'community-installation.json').write_text(json.dumps({'source_sha': '1' * 40, 'platform': 'linux/amd64', 'images': {}}))
        self.calls = []
        self.leak = False
        self.existing = False
        self.loaded_image = None

    def execute(self, args, root, capture=True):
        self.calls.append(args)
        if args[1:3] == ['context', 'inspect']: return b'unix:///SIMULATED/docker.sock'
        if args[1:3] == ['image', 'inspect']: return json.dumps(self.loaded_image).encode()
        if args[1:3] == ['volume', 'ls']: return b'existing-volume' if self.existing else b''
        if args[1] == 'inspect': return json.dumps(['DB_MIGRATOR_PASSWORD=SIMULATED'] if self.leak else ['APP_ENV=production']).encode()
        if args[-3:] == ['ps', '-q', 'app']: return b'SIMULATED-app'
        return b''

    def run_coordinator(self, probe, results=None):
        argv = ['communityctl.py', 'resume', '--directory', str(self.root), '--allow-unsigned-local']
        with patch.object(sys, 'argv', argv), patch.object(communityctl, 'verify', return_value=False), patch.object(communityctl, 'execute', side_effect=self.execute), patch.object(communityctl.subprocess, 'run', side_effect=results, return_value=subprocess.CompletedProcess([], probe, b'', b'')), patch.object(communityctl.time, 'sleep'), patch.dict('os.environ', {'DOCKER_HOST': ''}):
            communityctl.main()

    def workers_started(self):
        return any('up' in call and any(worker in call for worker in communityctl.WORKERS) for call in self.calls)

    def test_sealed_resume_recreates_app_before_workers_without_reopening_setup(self):
        self.run_coordinator(0)
        self.assertTrue((self.private / 'operational.json').exists())
        self.assertTrue(self.workers_started())
        local = (self.private / 'local-only.yaml').read_text()
        self.assertIn('127.0.0.1:8099:80', local)
        self.assertIn('networks: [front, backend, local-http]', local)
        recreate = next(i for i, call in enumerate(self.calls) if '--force-recreate' in call)
        workers = next(i for i, call in enumerate(self.calls) if 'up' in call and 'worker' in call)
        self.assertLess(recreate, workers)
        self.assertFalse(any('platform:prepare-installation' in call for call in self.calls))

    def test_oci_import_accepts_only_the_tag_linked_manifest_id(self):
        config = 'sha256:' + '2' * 64
        manifest = 'sha256:' + '3' * 64
        tag = 'synthetic-runtime:test'
        metadata = self.root / 'community-installation.json'
        payload = json.loads(metadata.read_text())
        payload['images'] = {'runtime': {'id': config, 'tag': tag}}
        metadata.write_text(json.dumps(payload))
        self.loaded_image = {'Id': manifest, 'Os': 'linux', 'Architecture': 'amd64',
                             'Config': {'Labels': {'org.opencontainers.image.revision': payload['source_sha']}}}
        with patch.object(communityctl.package_provenance, 'loaded_manifest_ids', return_value={}) as links:
            with self.assertRaisesRegex(RuntimeError, 'Loaded image identity'):
                self.run_coordinator(0)
            links.assert_called_once_with(self.root.resolve(), payload['images'])
        self.assertFalse(self.workers_started())
        with patch.object(communityctl.package_provenance, 'loaded_manifest_ids', return_value={tag: manifest}):
            self.run_coordinator(0)
        self.assertTrue(self.workers_started())

    def test_migration_credential_remaining_prevents_workers_and_operational_marker(self):
        self.leak = True
        with self.assertRaisesRegex(RuntimeError, 'Migration credential remains'):
            self.run_coordinator(0)
        self.assertFalse(self.workers_started())
        self.assertFalse((self.private / 'operational.json').exists())

    def test_invalid_or_unavailable_state_never_opens_setup_or_workers(self):
        for status in (2, 125):
            with self.subTest(status=status):
                self.calls.clear()
                with self.assertRaises(RuntimeError): self.run_coordinator(status)
                self.assertFalse(self.workers_started())
                self.assertFalse(any('platform:prepare-installation' in call for call in self.calls))
                self.assertFalse(any('up' in call and 'app' in call for call in self.calls))

    def test_unowned_existing_resources_are_refused_before_load_or_service_mutation(self):
        self.existing = True
        with self.assertRaisesRegex(RuntimeError, 'already has resources'):
            self.run_coordinator(0)
        self.assertFalse(any('load' in call or 'up' in call or 'run' in call for call in self.calls))
        self.assertFalse((self.private / 'started.json').exists())

    def test_pending_browser_setup_waits_for_seal_before_runtime_handoff(self):
        results = [subprocess.CompletedProcess([], status, b'', b'') for status in (1, 0, 1, 0)]
        self.run_coordinator(1, results)
        self.assertTrue((self.private / 'operational.json').exists())
        setup_start = next(i for i, call in enumerate(self.calls) if 'up' in call and 'app' in call)
        recreate = next(i for i, call in enumerate(self.calls) if '--force-recreate' in call)
        workers = next(i for i, call in enumerate(self.calls) if 'up' in call and 'worker' in call)
        self.assertLess(setup_start, recreate)
        self.assertLess(recreate, workers)
        self.assertFalse(any('platform:prepare-installation' in call for call in self.calls))

    def test_browser_poll_failure_retains_resume_identity_and_never_starts_workers(self):
        results = [subprocess.CompletedProcess([], status, b'', b'') for status in (1, 0, 125)]
        with self.assertRaisesRegex(RuntimeError, 'state could not be verified'):
            self.run_coordinator(1, results)
        self.assertTrue((self.private / 'started.json').exists())
        self.assertFalse((self.private / 'operational.json').exists())
        self.assertFalse(self.workers_started())
        self.assertFalse(any('--force-recreate' in call for call in self.calls))

    def test_operational_installation_cannot_be_reopened(self):
        identity = {'project': 'aiblue-community-simulated', 'configuration_sha256': communityctl.package_provenance.legacy.digest(self.private / 'runtime.env')}
        (self.private / 'started.json').write_text(json.dumps(identity))
        (self.private / 'operational.json').write_text(json.dumps(identity))
        with self.assertRaisesRegex(RuntimeError, 'already operational'):
            self.run_coordinator(0)
        self.assertFalse(any('load' in call or 'up' in call or 'run' in call for call in self.calls))

    def test_changed_private_configuration_cannot_resume_existing_installation(self):
        (self.private / 'started.json').write_text(json.dumps({'project': 'aiblue-community-simulated', 'configuration_sha256': '0' * 64}))
        with self.assertRaisesRegex(RuntimeError, 'configuration identity differs'):
            self.run_coordinator(0)
        self.assertFalse(any('load' in call or 'up' in call or 'run' in call for call in self.calls))


if __name__ == '__main__':
    unittest.main()
