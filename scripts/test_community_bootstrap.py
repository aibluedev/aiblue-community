"""Synthetic bootstrap metadata and private files only; no Docker or network."""
import importlib.util
import json
from pathlib import Path
import stat
import tempfile
import unittest
from unittest.mock import patch
from uuid import UUID

spec = importlib.util.spec_from_file_location('community_bootstrap', Path(__file__).with_name('configure-community.py'))
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class CommunityBootstrapTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='aiblue-SIMULATED-bootstrap-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.metadata = {'schema': 'aiblue.community.install.v1', 'source_sha': '1' * 40, 'signed': False, 'platform': 'linux/arm64', 'enabled_locales': ['en', 'pt_BR'], 'images': {name: {'tag': 'aiblue-test-' + name + ':' + '1' * 40, 'id': 'sha256:' + '2' * 64} for name in module.SERVICES}}
        self.write_manifest()

    def write_manifest(self):
        (self.root / 'community-installation.json').write_text(json.dumps(self.metadata))

    def configure(self, **overrides):
        args = {'root': self.root, 'public_url': 'http://localhost:8093', 'locale': 'en', 'project': 'aiblue-community-simulated', 'allow_unsigned_local': True, **overrides}
        return module.configure(**args)

    def test_new_configuration_separates_runtime_and_migration_secrets_and_resumes_unchanged(self):
        private = self.configure()
        before = {p.name: p.read_bytes() for p in private.iterdir()}
        self.assertEqual(0o700, stat.S_IMODE(private.stat().st_mode))
        for path in private.iterdir():
            self.assertEqual(0o600, stat.S_IMODE(path.stat().st_mode))
        self.assertNotIn(b'DB_MIGRATOR_PASSWORD', before['runtime.env'])
        self.assertNotIn(b'APP_KEY', before['migration.env'])
        self.assertIn(b'APP_KEY=', before['runtime.env'])
        settings = dict(line.split('=', 1) for line in before['runtime.env'].decode().splitlines())
        self.assertNotIn('AIBLUE_OFFICIAL_COMMERCE_ORIGIN', settings)
        self.assertEqual(4, UUID(json.loads(settings['AIBLUE_INSTALLATION_ID'])).version)
        self.assertEqual('/var/www/html/storage/app/installer/commerce-delivery.key',
                         json.loads(settings['AIBLUE_INSTALLATION_DELIVERY_KEY_FILE']))
        self.configure()
        self.assertEqual(before, {p.name: p.read_bytes() for p in private.iterdir()})
        # Interrupted final link creation can resume without replacing any secret.
        (self.root / '.env').unlink()
        self.configure()
        self.assertEqual(before['compose.env'], (self.root / '.env').read_bytes())

    def test_verified_https_installer_pins_official_central_for_operator_enrollment(self):
        with patch('community_package_provenance.verify', return_value={'signed': True}) as verify:
            private = self.configure(public_url='https://installation.example.test',
                                     record=self.root / 'signature', fingerprint='fixture')
            verify.assert_called_once_with(self.root, self.root / 'signature', '1' * 40, 'fixture')
        settings = dict(line.split('=', 1) for line in (private / 'runtime.env').read_text().splitlines())
        self.assertEqual('https://platform.aiblue.dev', json.loads(settings['AIBLUE_OFFICIAL_COMMERCE_ORIGIN']))

    def test_unsigned_public_origin_is_refused_even_with_local_flag(self):
        with self.assertRaises(ValueError):
            self.configure(public_url='https://example.test')
        self.assertFalse((self.root / '.aiblue-install').exists())

    def test_invalid_urls_and_project_names_never_start_configuration(self):
        for url in ['http://example.test', 'https://user@example.test', 'https://example.test/?key=x', 'https://example${BAD}.test']:
            with self.assertRaises(ValueError): self.configure(public_url=url)
        with self.assertRaises(ValueError): self.configure(project='aiblue-platform-pilot')
        self.assertFalse((self.root / '.env').exists())

    def test_invalid_ports_and_normalized_control_characters_are_rejected_before_secret_creation(self):
        invalid = ['http://localhost:0', 'http://localhost:65536', 'http://localhost:invalid',
                   'http://localhost:', 'http://localhost:8093\n',
                   'http://local\thost:8093', ' http://localhost:8093',
                   'http://localhost:8093/\x7f']
        for url in invalid:
            with self.subTest(url=repr(url)):
                with self.assertRaises(ValueError): self.configure(public_url=url)
                self.assertFalse((self.root / '.aiblue-install').exists())
                self.assertFalse((self.root / '.env').exists())
                self.assertFalse(list(self.root.glob('.aiblue-install.pending-*')))

    def test_existing_environment_and_configuration_are_not_overwritten(self):
        (self.root / '.env').write_text('EXISTING-SYNTHETIC-ENV')
        with self.assertRaises(ValueError): self.configure()
        self.assertEqual('EXISTING-SYNTHETIC-ENV', (self.root / '.env').read_text())
        (self.root / '.env').unlink()  # Only this test-created synthetic fixture.
        self.configure()
        before = (self.root / '.aiblue-install/runtime.env').read_bytes()
        with self.assertRaises(ValueError): self.configure(locale='pt_BR')
        self.assertEqual(before, (self.root / '.aiblue-install/runtime.env').read_bytes())

    def test_nested_source_repository_is_refused(self):
        (self.root / '.git').mkdir()
        nested = self.root / 'nested'
        nested.mkdir()
        (nested / 'community-installation.json').write_text(json.dumps(self.metadata))
        with self.assertRaises(ValueError):
            self.configure(root=nested)
        self.assertFalse((nested / '.env').exists())

    def test_missing_image_and_disabled_locale_are_rejected(self):
        with self.assertRaises(ValueError): self.configure(locale='../../private')
        del self.metadata['images']['runtime']
        self.write_manifest()
        with self.assertRaises(ValueError): self.configure()


if __name__ == '__main__':
    unittest.main()
