"""SIMULATED Docker transport. No native image/restore acceptance claim."""
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch
from community_upgrade_docker import DockerUpgrade


class DockerUpgradeTest(unittest.TestCase):
    def backend(self, root):
        obj = object.__new__(DockerUpgrade)
        obj.current=Path(root);obj.work=Path(root);obj.private=Path(root)
        obj.base=['docker','compose'];obj.next=['docker','compose','-f','images.json']
        obj.calls=[]
        obj.call=lambda command: obj.calls.append(command) or b''
        return obj

    def test_active_work_blocks_before_any_signal_or_migration(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d);b.sql=lambda query:b'1\n'
            with self.assertRaises(ValueError):b.quiesce()
            self.assertEqual([],b.calls)

    def test_quiesce_without_workers_changes_no_records(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d);b.sql=lambda query:b'0\n'
            b.quiesce()
            self.assertFalse(any('kill' in call for call in b.calls))
            self.assertFalse(any('migrate' in call for call in b.calls))

    def test_temporary_migration_override_is_one_off_and_not_runtime(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d);b.target=Path(d);b.record=Path(d);b.new={'source_sha':'1'*40};b.fingerprint='SIMULATED'
            with patch('community_upgrade_docker.package.verify', return_value={'signed':True}):b.migrate()
            self.assertIn('run',b.calls[0]);self.assertIn('--rm',b.calls[0])
            self.assertIn('--database=migrator',b.calls[0])
            self.assertFalse(any('worker' in x for x in b.calls[0]))

    def test_privileged_runtime_environment_blocks_reopen(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d)
            def call(args):
                b.calls.append(args)
                return json.dumps(['DB_MIGRATOR_PASSWORD=SIMULATED']).encode() if 'inspect' in args else b'container'
            b.call=call
            with self.assertRaises(ValueError):b.switch()
            self.assertFalse(any('worker' in x for call in b.calls for x in call))

    def test_migration_unknown_requires_explicit_reconciliation(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d);b.reconcile=False
            with self.assertRaises(ValueError):b.resume_migration()
            b.reconcile=True;b.resume_migration()
            self.assertEqual(1,len(b.calls))
            self.assertIn('run',b.calls[0])
            self.assertNotIn('migrate',b.calls[0])

    def test_explicit_core_and_module_inventory_replaces_blanket_refusal(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d);b.old={'images':{'runtime':{'id':'sha256:'+'1'*64}}}
            def sql(query):
                if 'ai_core_bindings' in query:return json.dumps({'synthetic-core@1.0.0':'2'*64}).encode()
                if 'to_regclass' in query:return b't'
                return b'{"official.fixture":"1.0.0"}'
            b.sql=sql
            inventory=b.installed_inventory()
            self.assertEqual({'synthetic-core@1.0.0':'2'*64}, inventory['core_packages'])
            self.assertEqual(64,len(inventory['extensions']['official.fixture']))
            from community_compatibility import check
            old={'source_sha':'a'*40,'platform':'linux/amd64',**inventory}
            target={'source_sha':'b'*40,'platform':'linux/amd64'}
            proof={'schema':'aiblue.community.compatibility.v1','from_source':'a'*40,'to_source':'b'*40,'platform':'linux/amd64','core_packages':{'synthetic-core@1.0.0':['2'*64]},'extensions':{'official.fixture':[inventory['extensions']['official.fixture']]},'recovery':'coordinated-restore'}
            self.assertTrue(check(proof,old,target)['compatible'])
            proof['core_packages']={}
            with self.assertRaises(ValueError):check(proof,old,target)

    def test_reopen_requires_new_heartbeat_from_the_dedicated_worker(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d);b.new={'source_sha':'2'*40};b.proof={'from_source':'1'*40};b.target=Path(d);b.record=Path(d)
            def call(args):
                b.calls.append(args)
                return b'123' if any('Queue::later' in x for x in args) else b''
            b.call=call
            b.reopen()
            start, dispatch, probe, reopen = b.calls[:4]
            self.assertIn('heartbeat-worker', start)
            self.assertIn('WorkerHeartbeat::QUEUE', dispatch[-1])
            self.assertNotIn('queue:work', dispatch[-1])
            self.assertIn('workerHeartbeat()>(int)$argv[1]', probe[-2])
            self.assertEqual('123', probe[-1])
            self.assertEqual('up', reopen[-1])

    def test_reopen_keeps_maintenance_when_no_fresh_heartbeat_arrives(self):
        with tempfile.TemporaryDirectory() as d:
            b=self.backend(d)
            def call(args):
                b.calls.append(args)
                if any('Queue::later' in x for x in args):
                    return b'123'
                if args[-1]=='123':
                    raise RuntimeError('The heartbeat has not advanced')
                return b''
            b.call=call
            with patch('community_upgrade_docker.time.sleep'):
                with self.assertRaisesRegex(RuntimeError, 'maintenance remains enabled'):
                    b.reopen()
            self.assertFalse(any(args[-1]=='up' for args in b.calls))
            self.assertFalse((Path(d)/'current-release.json').exists())
