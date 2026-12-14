"""Validate privileged setup/runtime separation using synthetic Compose inputs only."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parent.parent


class CommunitySetupDescriptorTest(unittest.TestCase):
    def test_bootstrap_privilege_is_confined_and_core_store_is_not_mounted(self):
        with tempfile.TemporaryDirectory(prefix='aiblue-SIMULATED-descriptor-') as name:
            directory = Path(name)
            runtime = directory / 'runtime.env'
            migration = directory / 'migration.env'
            runtime.write_text('APP_KEY=SIMULATED-NOT-A-REAL-KEY\nDB_PASSWORD=SIMULATED-RUNTIME\n')
            migration.write_text('DB_MIGRATOR_PASSWORD=SIMULATED-MIGRATION\n')
            environment = os.environ.copy()
            environment.update(COMMUNITY_PUBLIC_URL='https://community.example.test', COMMUNITY_DOMAIN='community.example.test', COMMUNITY_APP_ENV_FILE=str(runtime), COMMUNITY_MIGRATION_ENV_FILE=str(migration), COMMUNITY_PG_MIGRATOR_SECRET=str(migration), COMMUNITY_PG_RUNTIME_SECRET=str(runtime))
            for key in ('RUNTIME', 'WEB', 'PARSER', 'AUDIO', 'WORD_PARSER', 'WEBSITE_FETCHER'):
                environment['COMMUNITY_' + key + '_IMAGE'] = 'synthetic-' + key.lower().replace('_', '-') + ':test'
            base = ['docker', 'compose', '-p', 'aiblue-community-descriptor-fixture', '-f', str(ROOT / 'docker/production/compose.community.yaml')]
            def render(args):
                result = subprocess.run(args + ['config', '--format', 'json'], env=environment, capture_output=True, check=True)
                return json.loads(result.stdout)
            normal = render(base)
            local_override = directory / 'local-only.yaml'
            local_override.write_text('services:\n    web:\n        ports: ["127.0.0.1:8093:80"]\n        networks: [front, backend, local-http]\nnetworks:\n    local-http: {}\n')
            local = render(base + ['-f', str(local_override)])
            self.assertTrue(normal['networks']['front']['internal'])
            self.assertNotIn('local-http', normal['networks'])
            self.assertFalse(local['networks']['local-http'].get('internal', False))
            self.assertEqual('127.0.0.1', local['services']['web']['ports'][0]['host_ip'])
            self.assertEqual('8093', local['services']['web']['ports'][0]['published'])
            self.assertNotIn('local-http', local['services']['app']['networks'])
            setup = render(base + ['-f', str(ROOT / 'docker/production/compose.community-setup.yaml')])
            for key in ('app', 'worker', 'documents-worker', 'voice-worker', 'transcription-worker', 'websites-worker', 'heartbeat-worker', 'scheduler'):
                self.assertNotIn('DB_MIGRATOR_PASSWORD', normal['services'][key]['environment'])
                self.assertEqual('', normal['services'][key]['environment']['AIBLUE_PRIVATE_PACKAGES_PATH'])
                self.assertTrue(normal['services'][key]['read_only'])
                self.assertFalse(any('/run/aiblue-core' in v['target'] for v in normal['services'][key]['volumes']))
                self.assertTrue(any(v['target'] == '/var/www/html/storage/app/installer' for v in normal['services'][key]['volumes']))
            self.assertIn('DB_MIGRATOR_PASSWORD', setup['services']['app']['environment'])
            for key in ('worker', 'documents-worker', 'voice-worker', 'transcription-worker', 'websites-worker', 'heartbeat-worker', 'scheduler'):
                self.assertNotIn('DB_MIGRATOR_PASSWORD', setup['services'][key]['environment'])
            heartbeat = normal['services']['heartbeat-worker']
            self.assertEqual({'backend'}, set(heartbeat['networks']))
            self.assertFalse(heartbeat.get('ports'))
            self.assertIn('--force', heartbeat['command'])
            self.assertEqual(['--queue=operations-heartbeat'], [arg for arg in heartbeat['command'] if arg.startswith('--queue=')])
            self.assertIn('--timeout=960', normal['services']['worker']['command'])
            self.assertNotIn('--force', normal['services']['worker']['command'])
            self.assertNotIn('--queue=operations-heartbeat', normal['services']['worker']['command'])
            self.assertEqual('true', normal['services']['scheduler']['environment']['AIBLUE_ISOLATED_WORKER_HEARTBEAT'])
            postgres = normal['services']['postgres']
            self.assertEqual('/run/aiblue-pg-secrets/runtime', postgres['environment']['PLATFORM_RUNTIME_PASSWORD_FILE'])
            self.assertIn('/run/aiblue-pg-secrets:size=1m,mode=0700', postgres['tmpfs'])
            self.assertIn('chmod 0400', postgres['entrypoint'][2])
            self.assertIn('chmod 0644 /docker-entrypoint-initdb.d/01-runtime.sh', postgres['entrypoint'][2])
            self.assertTrue(any(v['target'] == '/run/aiblue-postgres-init.sh' and v['read_only'] for v in postgres['volumes']))
            self.assertIn('exec /usr/local/bin/docker-entrypoint.sh postgres', postgres['entrypoint'][2])
            for key in ('postgres', 'redis'):
                self.assertFalse(normal['services'][key].get('ports'))
            for key in ('parser', 'word-parser', 'audio-parser'):
                self.assertEqual('none', normal['services'][key]['network_mode'])
            for volume in normal['volumes'].values():
                self.assertTrue(volume['name'].startswith('aiblue-community-descriptor-fixture_'))
                self.assertFalse(volume.get('external', False))


if __name__ == '__main__':
    unittest.main()
