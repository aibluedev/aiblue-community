"""License metadata and distribution regressions; no build, signing or publication."""
import hashlib
import json
from pathlib import Path
import unittest
import build_community_test_bundle as source
import community_package_provenance as package

ROOT = Path(__file__).resolve().parent.parent


class CommunityLicensingTest(unittest.TestCase):
    def test_effective_license_and_original_scope_are_consistent(self):
        receipt = json.loads((ROOT / 'docs/licensing/apache-draft-source.json').read_text())
        raw = (ROOT / 'LICENSE').read_bytes()
        self.assertEqual(receipt['sha256'], hashlib.sha256(raw).hexdigest())
        self.assertEqual(receipt['bytes'], len(raw))
        self.assertIn('Copyright © 2026 Wilson de Carvalho Monteiro.', (ROOT / 'NOTICE').read_text())
        for name in ('composer.json', 'package.json'):
            self.assertEqual('Apache-2.0', json.loads((ROOT / name).read_text())['license'])
        self.assertTrue(json.loads((ROOT / 'package.json').read_text())['private'])
        self.assertEqual('Apache-2.0', json.loads((ROOT / 'package-lock.json').read_text())['packages']['']['license'])

    def test_distribution_subjects_and_image_stages_retain_notices(self):
        required = {'LICENSE', 'NOTICE', 'docs/licensing/SCOPE.md',
                    'docs/provenance/NOTICE.md', 'public/third-party-notices.txt'}
        self.assertTrue(required.issubset(package.FILES))
        for name in required:
            self.assertTrue(source.selected(name), name)
            self.assertTrue((ROOT / name).is_file(), name)
        docker = (ROOT / 'docker/production/Dockerfile').read_text()
        for stage in ('runtime', 'web'):
            section = docker.split(' AS ' + stage + '\n', 1)[1].split('\nFROM ', 1)[0]
            for name in ('/var/www/html/LICENSE', '/var/www/html/NOTICE',
                         '/var/www/html/docs/licensing/SCOPE.md', '/var/www/html/docs/provenance/NOTICE.md'):
                self.assertIn(name, section)
            self.assertIn('/var/www/html/public', section)
