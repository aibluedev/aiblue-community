"""SIMULATED compatibility/signature fixtures, not upgrade or extension acceptance."""
import copy
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
import community_compatibility as gate
import provenance


class CompatibilityTest(unittest.TestCase):
    def setUp(self):
        self.old = {'source_sha': '1'*40, 'platform': 'linux/amd64',
                    'core_packages': {'evaluation-package': '2'*64}, 'extensions': {'official.billing': '3'*64}}
        self.target = {'source_sha': '4'*40, 'platform': 'linux/amd64'}
        self.record = {'schema': 'aiblue.community.compatibility.v1', 'from_source': '1'*40,
                       'to_source': '4'*40, 'platform': 'linux/amd64',
                       'core_packages': {'evaluation-package': ['2'*64]},
                       'extensions': {'official.billing': ['3'*64]}, 'recovery': 'coordinated-restore'}

    def test_exact_edge_preserves_inventory_and_does_not_issue_rights(self):
        before = copy.deepcopy(self.old)
        result = gate.check(self.record, self.old, self.target)
        self.assertTrue(result['compatible'])
        self.assertFalse(result['rights_created'])
        self.assertFalse(result['deployment_authorized'])
        self.assertEqual(before, self.old)

    def test_incompatible_package_extension_edge_and_platform_fail_closed(self):
        for group in ('core_packages', 'extensions'):
            for value in ({}, {next(iter(self.record[group])): ['a'*64]}):
                changed = copy.deepcopy(self.record)
                changed[group] = value
                with self.assertRaises(ValueError): gate.check(changed, self.old, self.target)
        for key, value in [('from_source', 'f'*40), ('to_source', 'f'*40), ('platform', 'linux/arm64'), ('recovery', 'ignore')]:
            changed = {**self.record, key: value}
            with self.assertRaises(ValueError): gate.check(changed, self.old, self.target)

    def test_community_without_core_needs_no_license_or_account(self):
        old = {**self.old, 'core_packages': {}, 'extensions': {}}
        record = {**self.record, 'core_packages': {}, 'extensions': {}}
        self.assertTrue(gate.check(record, old, self.target)['compatible'])

    def test_unknown_fields_cannot_create_commercial_rights(self):
        with self.assertRaises(ValueError): gate.check({**self.record, 'issue_license': True}, self.old, self.target)

    def test_real_signature_tamper_and_wrong_signer_with_throwaway_key(self):
        with tempfile.TemporaryDirectory(prefix='aiblue-SIMULATED-compat-') as d:
            root = Path(d)
            key, record = root / 'key', root / 'record.json'
            subprocess.run(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', str(key)], check=True)
            record.write_text(json.dumps(self.record))
            subprocess.run(['ssh-keygen', '-Y', 'sign', '-f', str(key), '-n', provenance.NAMESPACE, str(record)], check=True, capture_output=True)
            pub = Path(str(key)+'.pub')
            fp = provenance.fingerprint(pub.read_text())
            verified, _ = gate.verify_record(record, Path(str(record)+'.sig'), pub, fp)
            self.assertEqual(verified, self.record)
            with self.assertRaises(ValueError): gate.verify_record(record, Path(str(record)+'.sig'), pub, 'SHA256:wrong')
            record.write_text(json.dumps({**self.record, 'to_source': 'f'*40}))
            with self.assertRaises(Exception): gate.verify_record(record, Path(str(record)+'.sig'), pub, fp)
