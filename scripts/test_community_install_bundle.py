"""SIMULATED tiny parent archives only. Native build/check gates are mocked, never certified."""
import hashlib
import io
import json
from pathlib import Path
import shutil
import tarfile
import tempfile
import unittest
from unittest.mock import patch
import build_community_install_bundle as builder
import community_package_provenance as package
import provenance


class CommunityInstallBundleTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='aiblue-SIMULATED-install-bundle-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        self.parent = self.root / 'parent'
        self.parent.mkdir()
        self.source = '1' * 40
        image = self.parent / 'pilot-images.tar.gz'
        image.write_bytes(b'SIMULATED image payload, not an actual Docker archive')
        (self.parent / 'pilot-provenance.json').write_text('{"classification":"SIMULATED"}')
        self.images = {name: {'id': 'sha256:' + '2' * 64, 'platform': 'linux/amd64', 'tag': 'synthetic-' + name + ':test'} for name in package.SERVICES}
        self.parent_statement = {'images': self.images, 'subjects': {'pilot-images.tar.gz': {'sha256': provenance.digest(image), 'bytes': image.stat().st_size}}}
        with tarfile.open(self.parent / 'source.tar.gz', 'w:gz') as source:
            for name in sorted(package.FILES - {'community-installation.json', 'pilot-images.tar.gz'}):
                self.member(source, name, b'SIMULATED installation subject')
            self.member(source, 'lang/catalogs/packs.json', b'{"en":{"enabled":true},"ar":{"enabled":false}}')
            self.member(source, '.env', b'SIMULATED-private-fixture')
            self.member(source, 'tests/never-distribute.txt', b'SIMULATED laboratory input')
            self.member(source, 'docker/compose.community-test.yaml', b'SIMULATED development override')

    @staticmethod
    def member(archive, name, data):
        info = tarfile.TarInfo(name)
        info.size = len(data)
        archive.addfile(info, io.BytesIO(data))

    def test_curated_bundle_is_repeatable_excludes_private_fixtures_and_retains_exact_manifest_bytes(self):
        # This override applies only to this tiny mock fixture; real resource gates remain unchanged.
        free = shutil._ntuple_diskusage(100 * 1024**3, 1, 99 * 1024**3)
        with patch('pilot_provenance.inspect', return_value=self.parent_statement), patch('shutil.disk_usage', return_value=free):
            first = builder.build(self.parent, self.source, self.root / 'first.tar.gz')
            second = builder.build(self.parent, self.source, self.root / 'second.tar.gz')
        self.assertFalse(first['signed'])
        self.assertEqual(first['sha256'], second['sha256'])
        with tarfile.open(self.root / 'first.tar.gz') as archive:
            self.assertEqual(sorted(package.FILES | {package.MANIFEST}), sorted(archive.getnames()))
            self.assertEqual((self.root / 'first.tar.gz.provenance.json').read_bytes(), archive.extractfile(package.MANIFEST).read())
            self.assertNotIn('.env', archive.getnames())
            self.assertNotIn('tests/never-distribute.txt', archive.getnames())
            self.assertNotIn('docker/compose.community-test.yaml', archive.getnames())

    def test_existing_artifact_is_not_replaced(self):
        output = self.root / 'existing.tar.gz'
        output.write_bytes(b'SIMULATED preserved artifact')
        with self.assertRaises(provenance.Failure): builder.build(self.parent, self.source, output)
        self.assertEqual(b'SIMULATED preserved artifact', output.read_bytes())

    def test_insufficient_space_stops_before_an_output_is_created(self):
        with patch('pilot_provenance.inspect', return_value=self.parent_statement), patch('shutil.disk_usage', return_value=shutil._ntuple_diskusage(10, 9, 1)):
            with self.assertRaises(provenance.Failure): builder.build(self.parent, self.source, self.root / 'blocked.tar.gz')
        self.assertFalse((self.root / 'blocked.tar.gz').exists())


if __name__ == '__main__':
    unittest.main()
