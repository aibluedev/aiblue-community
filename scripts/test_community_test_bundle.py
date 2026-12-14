import hashlib
import json
import os
import shutil
from pathlib import Path
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch

import build_community_test_bundle as bundle


class CommunityTestBundleTest(unittest.TestCase):
    def setUp(self):
        # Tiny synthetic archives: isolate content tests from the host's live disk.
        # The production guard is unchanged and tested independently below.
        capacity = patch.object(bundle.shutil, 'disk_usage', return_value=shutil._ntuple_diskusage(20 * 1024**3, 1, 10 * 1024**3))
        capacity.start()
        self.addCleanup(capacity.stop)
        self.directory = tempfile.TemporaryDirectory(prefix='simulated-community-bundle-')
        self.root = Path(self.directory.name) / 'source'
        self.root.mkdir()
        self.git('init', '-q')
        self.git('config', 'user.email', 'fixture@example.test')
        self.git('config', 'user.name', 'SIMULATED')
        for name in bundle.ROOT_FILES | bundle.DOCUMENTS | bundle.REQUIRED_PATHS | {'scripts/' + name for name in bundle.SCRIPTS}:
            path = self.root / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text('SIMULATED public installation input\n')
        for name in ['app/Community.php', 'docker/parser/parser.py', 'storage/logs/.gitignore',
                     'scripts/configure-local.py', '.env', 'storage/logs/private.log',
                     'docs/evidence/pilot/private.txt', 'private-packages/Core.md']:
            path = self.root / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text('SIMULATED non-secret fixture\n')
        self.commit()

    def tearDown(self):
        self.directory.cleanup()

    def git(self, *args):
        return subprocess.check_output(['git', *args], cwd=self.root, text=True).strip()

    def commit(self):
        self.git('add', '-f', '.')
        self.git('commit', '-qm', 'SIMULATED')
        self.source = self.git('rev-parse', 'HEAD')

    def test_clean_source_is_deterministic_private_and_excludes_noncommunity_inputs(self):
        out = Path(self.directory.name)
        first = bundle.build(self.root, self.source, out / 'one.tar.gz')
        second = bundle.build(self.root, self.source, out / 'two.tar.gz')
        self.assertEqual(first['sha256'], second['sha256'])
        self.assertFalse(first['signed'])
        self.assertFalse(first['production_release'])
        self.assertEqual(0o600, os.stat(out / 'one.tar.gz').st_mode & 0o777)
        self.assertEqual(first, json.loads((out / 'one.tar.gz.manifest.json').read_text()))
        with tarfile.open(out / 'one.tar.gz', 'r:gz') as archive:
            names = set(archive.getnames())
        self.assertIn('app/Community.php', names)
        self.assertIn('docker/parser/pdf_security.py', names)
        self.assertIn('docker/parser/requirements.txt', names)
        self.assertIn('.env.example', names)
        self.assertNotIn('.env', names)
        self.assertNotIn('storage/logs/private.log', names)
        self.assertNotIn('docs/evidence/pilot/private.txt', names)
        self.assertNotIn('private-packages/Core.md', names)
        with self.assertRaises(FileExistsError):
            bundle.build(self.root, self.source, out / 'one.tar.gz')

    def test_tracked_symlink_fails_closed(self):
        os.symlink('/private/fixture', self.root / 'app/link')
        self.commit()
        with self.assertRaisesRegex(ValueError, 'symlink'):
            bundle.files_for_commit(self.root, self.source)

    def test_tracked_private_runtime_path_fails_closed(self):
        path = self.root / 'app/private-packages/runtime.txt'
        path.parent.mkdir()
        path.write_text('SIMULATED only')
        self.commit()
        with self.assertRaisesRegex(ValueError, 'private runtime path'):
            bundle.files_for_commit(self.root, self.source)

    def test_known_private_runtime_hash_is_rejected_without_reading_private_source(self):
        fake = (self.root / 'app/Community.php').read_bytes()
        with patch.object(bundle, 'KNOWN_PRIVATE_RUNTIME_SHA256', {hashlib.sha256(fake).hexdigest()}):
            with self.assertRaisesRegex(ValueError, 'private runtime'):
                bundle.build(self.root, self.source, Path(self.directory.name) / 'blocked.tar.gz')

    def test_tracked_secret_pattern_and_license_manifest_are_rejected(self):
        (self.root / 'app/Community.php').write_text('SIMULATED ' + 'AK' + 'IA' + 'A' * 16)
        self.commit()
        with self.assertRaisesRegex(ValueError, 'Potential secret'):
            bundle.build(self.root, self.source, Path(self.directory.name) / 'secret.tar.gz')
        (self.root / 'app/Community.php').write_text('SIMULATED public code')
        (self.root / 'app/manifest.json').write_text('{"activation":"licensed","release_status":"licensed_release"}')
        self.commit()
        with self.assertRaisesRegex(ValueError, 'private Core package manifest'):
            bundle.build(self.root, self.source, Path(self.directory.name) / 'license.tar.gz')

    def test_insufficient_space_refuses_before_creating_archive_or_receipt(self):
        output = Path(self.directory.name) / 'blocked-space.tar.gz'
        with patch.object(bundle.shutil, 'disk_usage', return_value=shutil._ntuple_diskusage(10, 9, 1)):
            with self.assertRaisesRegex(ValueError, 'Less than 4 GiB'):
                bundle.build(self.root, self.source, output)
        self.assertFalse(output.exists())
        self.assertFalse(Path(str(output) + '.manifest.json').exists())

    def test_only_full_commit_id_is_accepted(self):
        with self.assertRaises(ValueError):
            bundle.files_for_commit(self.root, self.source[:7])


if __name__ == '__main__':
    unittest.main()
