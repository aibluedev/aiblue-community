"""SIMULATED signature/hash fixtures; no Docker images, native build or owner signing identity."""
import hashlib
import io
import json
from pathlib import Path
import shutil
import subprocess
import tarfile
import tempfile
import unittest
from unittest.mock import patch
import community_package_provenance as package
import provenance


class CommunityPackageProvenanceTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='aiblue-SIMULATED-package-signature-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name) / 'package'
        self.root.mkdir()
        self.source = '1' * 40
        self.images = {name: {'id': 'sha256:' + '2' * 64, 'platform': 'linux/amd64', 'tag': 'synthetic-' + name + ':test'} for name in package.SERVICES}
        for name in package.FILES:
            path = self.root / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_bytes(b'SIMULATED subject bytes, not a runtime image')
        metadata = {'schema': 'aiblue.community.install.v1', 'source_sha': self.source, 'platform': 'linux/amd64', 'images': self.images, 'image_archive_sha256': provenance.digest(self.root / 'pilot-images.tar.gz'), 'enabled_locales': ['en'], 'signed': False}
        (self.root / 'community-installation.json').write_text(json.dumps(metadata))
        self.statement = {'schema': package.SCHEMA, 'repository': provenance.REPOSITORY, 'source_sha': self.source, 'platform': 'linux/amd64', 'release_checks_passed': True, 'parent_manifest_sha256': '0' * 64, 'images': self.images, 'subjects': {name: {'sha256': provenance.digest(self.root / name), 'bytes': (self.root / name).stat().st_size} for name in package.FILES}}
        (self.root / package.MANIFEST).write_text(json.dumps(self.statement))

    def write_oci_archive(self, linked_id, *, corrupt=False, duplicate=False):
        image = self.images['runtime']
        raw = json.dumps({'config': {'digest': linked_id}}).encode()
        digest = hashlib.sha256(raw).hexdigest()
        descriptor = {'digest': 'sha256:' + digest, 'size': len(raw),
                      'annotations': {'io.containerd.image.name': 'docker.io/library/' + image['tag']}}
        index = {'manifests': [descriptor, descriptor] if duplicate else [descriptor]}
        members = {'index.json': json.dumps(index).encode(),
                   'blobs/sha256/' + digest: b' ' + raw[1:] if corrupt else raw}
        with tarfile.open(self.root / 'pilot-images.tar.gz', 'w:gz') as archive:
            for name, content in members.items():
                member = tarfile.TarInfo(name)
                member.size = len(content)
                archive.addfile(member, io.BytesIO(content))
        return {image['tag']: 'sha256:' + digest}

    def test_oci_loaded_identity_must_link_to_the_pinned_config(self):
        pinned = self.images['runtime']['id']
        expected = self.write_oci_archive(pinned)
        self.assertEqual(package.loaded_manifest_ids(self.root, self.images), expected)
        for linked, options in [('sha256:' + '9' * 64, {}), (pinned, {'corrupt': True}),
                                (pinned, {'duplicate': True})]:
            with self.subTest(linked=linked, options=options):
                self.write_oci_archive(linked, **options)
                with self.assertRaises(provenance.Failure):
                    package.loaded_manifest_ids(self.root, self.images)

    def test_legacy_archive_has_no_oci_alternate_identity(self):
        with tarfile.open(self.root / 'pilot-images.tar.gz', 'w:gz'):
            pass
        self.assertEqual(package.loaded_manifest_ids(self.root, self.images), {})

    def test_license_notice_and_scope_tampering_is_rejected(self):
        for name in ('LICENSE', 'NOTICE', 'docs/licensing/SCOPE.md', 'public/third-party-notices.txt'):
            with self.subTest(subject=name):
                path = self.root / name
                original = path.read_bytes()
                path.write_bytes(original + b' changed')
                with self.assertRaises(Exception):
                    package.inspect(self.root, self.source)
                path.write_bytes(original)
                package.inspect(self.root, self.source)

    def test_missing_parent_checks_cannot_prepare_a_distribution_attestation(self):
        (self.root / package.MANIFEST).unlink()  # This invocation's own synthetic manifest only.
        with patch('pilot_provenance.inspect', side_effect=provenance.Failure('SIMULATED missing source gates')):
            with self.assertRaises(provenance.Failure): package.prepare(Path(self.temp.name), self.root, self.source)
        self.assertFalse((self.root / package.MANIFEST).exists())

    def test_subject_tampering_and_wrong_source_are_rejected(self):
        package.inspect(self.root, self.source)
        (self.root / 'scripts/communityctl.py').write_text('SIMULATED tamper')
        with self.assertRaises(provenance.Failure): package.inspect(self.root, self.source)
        with self.assertRaises(provenance.Failure): package.inspect(self.root, '3' * 40)

    def test_distribution_inventory_forbids_environment_tests_and_parent_laboratory_data(self):
        for forbidden in ['.env', '.aiblue-install/runtime.env', 'tests/Fixture.php', 'source.tar.gz', 'checks.json', 'docker/compose.community-test.yaml']:
            self.assertNotIn(forbidden, package.FILES)
            with self.assertRaises(provenance.Failure): package.safe(self.root, forbidden)
        self.statement['subjects']['.env'] = {'sha256': '0' * 64, 'bytes': 0}
        (self.root / package.MANIFEST).write_text(json.dumps(self.statement))
        with self.assertRaises(provenance.Failure): package.inspect(self.root, self.source)

    def test_parent_source_snapshot_prevents_substituting_installer_code(self):
        parent = Path(self.temp.name) / 'parent'
        parent.mkdir()
        with tarfile.open(parent / 'source.tar.gz', 'w:gz') as archive:
            for name in package.FILES - {'pilot-images.tar.gz', 'community-installation.json'}:
                archive.add(self.root / name, arcname=name)
        (self.root / package.MANIFEST).unlink()
        (self.root / 'scripts/communityctl.py').write_text('SIMULATED substituted installer')
        fake_parent = {'images': self.images, 'subjects': {'pilot-images.tar.gz': {'sha256': provenance.digest(self.root / 'pilot-images.tar.gz')}}}
        with patch('pilot_provenance.inspect', return_value=fake_parent):
            with self.assertRaisesRegex(provenance.Failure, 'exact source snapshot'):
                package.prepare(parent, self.root, self.source)

    @unittest.skipUnless(shutil.which('ssh-keygen'), 'OpenSSH unavailable')
    def test_ephemeral_signature_requires_exact_public_pin_and_subject_bytes(self):
        record = Path(self.temp.name) / 'SIMULATED-record'
        record.mkdir()
        key = Path(self.temp.name) / 'SIMULATED-throwaway-key'
        subprocess.run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', str(key)], check=True, capture_output=True)
        public = provenance.normalized_public_key(key.with_suffix('.pub').read_text())
        fingerprint = provenance.fingerprint(public)
        (record / 'signer.pub').write_text(public)
        shutil.copyfile(self.root / package.MANIFEST, record / package.MANIFEST)
        subprocess.run(['ssh-keygen', '-Y', 'sign', '-f', str(key), '-n', provenance.NAMESPACE, str(record / package.MANIFEST)], check=True, capture_output=True)
        result = package.verify(self.root, record, self.source, fingerprint)
        self.assertTrue(result['signed'])  # Signature primitive only, not native-image acceptance.
        with self.assertRaises(provenance.Failure): package.verify(self.root, record, self.source, 'SHA256:' + 'A' * 43)
        (self.root / 'scripts/configure-community.py').write_text('SIMULATED mutation after signature')
        with self.assertRaises(provenance.Failure): package.verify(self.root, record, self.source, fingerprint)


if __name__ == '__main__':
    unittest.main()
