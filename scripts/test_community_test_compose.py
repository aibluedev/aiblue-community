import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parent.parent
PROVIDERS = {'api.openai.com', 'api.anthropic.com', 'generativelanguage.googleapis.com', 'api.x.ai'}


class CommunityTestComposeTest(unittest.TestCase):
    def test_local_override_keeps_ports_volumes_and_processors_isolated(self):
        if not shutil.which('docker'):
            self.skipTest('Docker Compose is unavailable')
        with tempfile.TemporaryDirectory(prefix='simulated-compose-env-') as directory:
            envfile = Path(directory) / 'test.env'
            envfile.write_text('DB_PASSWORD=SIMULATED-password\nDB_MIGRATOR_PASSWORD=SIMULATED-migrator\n')
            env = os.environ.copy()
            env.update(DB_PASSWORD='SIMULATED-password', DB_MIGRATOR_PASSWORD='SIMULATED-migrator',
                       COMMUNITY_TEST_HTTP_PORT='18091', COMMUNITY_TEST_MAIL_PORT='18092')
            command = ['docker', 'compose', '-p', 'aiblue-community-ci-fixture', '--env-file', str(envfile),
                       '-f', str(ROOT / 'compose.yaml'), '-f', str(ROOT / 'docker/compose.community-test.yaml'),
                       'config', '--format', 'json']
            result = subprocess.run(command, cwd=ROOT, env=env, text=True, capture_output=True, check=True)
            config = json.loads(result.stdout)
        services = config['services']
        self.assertEqual([('127.0.0.1', '18091', 80)],
                         [(p['host_ip'], str(p['published']), p['target']) for p in services['web']['ports']])
        self.assertEqual([('127.0.0.1', '18092', 8025)],
                         [(p['host_ip'], str(p['published']), p['target']) for p in services['mailpit']['ports']])
        for name in ['app', 'worker', 'documents-worker', 'voice-worker', 'transcription-worker', 'websites-worker', 'heartbeat-worker', 'scheduler']:
            service = services[name]
            self.assertEqual('aiblue-community-test-php:local', service['image'])
            self.assertEqual('', service['environment']['AIBLUE_PRIVATE_PACKAGES_PATH'])
            self.assertEqual(PROVIDERS, {entry.split('=')[0] for entry in service['extra_hosts']})
        self.assertEqual('true', services['scheduler']['environment']['AIBLUE_ISOLATED_WORKER_HEARTBEAT'])
        for name in ['parser', 'word-parser', 'audio-parser', 'website-fetcher']:
            self.assertEqual('none', services[name]['network_mode'])
            self.assertTrue(services[name]['read_only'])
        for volume in config['volumes'].values():
            self.assertTrue(volume['name'].startswith('aiblue-community-ci-fixture_'))
            self.assertFalse(volume.get('external', False))


if __name__ == '__main__':
    unittest.main()
