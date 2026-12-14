"""SIMULATED transaction lifecycle with actual filesystem journal; no Docker or pilot."""
import json
from pathlib import Path
import tempfile
import unittest
from community_upgrade import transition


class Backend:
    def __init__(self): self.calls = []; self.fail = None; self.reconciled = False
    def __getattr__(self, name):
        def call():
            self.calls.append(name)
            if name == self.fail: raise RuntimeError('SIMULATED interruption')
            if name == 'resume_migration' and not self.reconciled: raise RuntimeError('Reconcile first')
        return call


class UpgradeTest(unittest.TestCase):
    def test_lifecycle_and_idempotent_completion(self):
        with tempfile.TemporaryDirectory() as d:
            backend = Backend()
            result = transition(d, {'from': 'one', 'to': 'two'}, backend)
            self.assertTrue(result['completed'])
            self.assertEqual(['preflight','quiesce','backup','load','migrate','switch','health','reopen'], backend.calls)
            transition(d, {'from': 'one', 'to': 'two'}, backend)
            self.assertEqual(8, len(backend.calls))

    def test_independent_preflight_is_durable_before_quiesce_after_rotation(self):
        with tempfile.TemporaryDirectory() as d:
            private = Path(d)
            transition(private, {'to': 'old'}, Backend())
            reference = {'result_sha256': 'a' * 64, 'lease_sha256': 'b' * 64}

            class Independent(Backend):
                def preflight(self):
                    return reference

                def quiesce(self):
                    actual = json.loads((private / 'upgrade.json').read_text())
                    if actual != {'identity': {'to': 'new'}, 'steps': ['preflight'],
                                  'inflight': 'quiesce', 'accepted_observations': {'before': reference}}:
                        raise AssertionError('Wrong or missing durable preflight receipt')
                    raise RuntimeError('SIMULATED interruption before backup')

            with self.assertRaisesRegex(RuntimeError, 'SIMULATED interruption'):
                transition(private, {'to': 'new'}, Independent(), fresh_only=True)
            journal = json.loads((private / 'upgrade.json').read_text())
            self.assertEqual({'before': reference}, journal['accepted_observations'])
            archived, = private.glob('upgrade-*.json')
            self.assertEqual({'to': 'old'}, json.loads(archived.read_text())['identity'])

    def test_uncertain_migration_is_not_repeated(self):
        with tempfile.TemporaryDirectory() as d:
            backend = Backend(); backend.fail = 'migrate'
            with self.assertRaises(RuntimeError): transition(d, {'to': 'two'}, backend)
            backend.fail = None
            with self.assertRaises(RuntimeError): transition(d, {'to': 'two'}, backend)
            self.assertEqual(1, backend.calls.count('migrate'))
            backend.reconciled = True
            self.assertTrue(transition(d, {'to': 'two'}, backend)['completed'])
            self.assertEqual(1, backend.calls.count('migrate'))

    def test_changed_target_and_failed_backup_preserve_state(self):
        with tempfile.TemporaryDirectory() as d:
            data = Path(d)/'customer.json'; data.write_text('{"preserved":true}')
            backend=Backend(); backend.fail='backup'
            with self.assertRaises(RuntimeError): transition(d, {'to':'two'}, backend)
            self.assertNotIn('migrate', backend.calls)
            with self.assertRaises(ValueError): transition(d, {'to':'three'}, backend)
            self.assertEqual('{"preserved":true}', data.read_text())
