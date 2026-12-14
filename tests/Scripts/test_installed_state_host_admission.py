"""Exact PHP client and actual reviewed Python Handler/ObservationPermits ledger.
Only endpoint redirection/root ownership is test-injected on this unprivileged Mac.
"""
import json,os,socketserver,subprocess,sys,threading,unittest,time,shutil
from pathlib import Path
PROJECT=Path(__file__).resolve().parents[2]
SCRIPTS=PROJECT/'scripts'
sys.path.insert(0,str(SCRIPTS))
import test_community_observation as original_fixture
from community_update_agent import Handler
ROOT=PROJECT/'tests/Scripts/fixtures'
PHP=os.environ.get('AIBLUE_TEST_PHP') or shutil.which('php')
@unittest.skipUnless(PHP and (PROJECT/'vendor/autoload.php').is_file(), 'PHP and exact official locked vendor required')
class CrossLanguage(unittest.TestCase):
 def setUp(self):
  self.f=original_fixture.ObservationTest();self.f.setUp();self.addCleanup(self.f.doCleanups)
  self.address=self.f.root/'php-client.sock';self.server=socketserver.UnixStreamServer(str(self.address),Handler);self.server.updates=self.f.broker()
  self.thread=threading.Thread(target=self.server.serve_forever,daemon=True);self.thread.start()
  self.addCleanup(self.close)
  self.key=self.f.root/'bridge.key';self.key.write_text('f'*64+'\n');self.key.chmod(0o640)
 def close(self):
  self.server.shutdown();self.server.server_close();self.thread.join()
 def probe(self,request,root=True,credential=False):
  raw=request if isinstance(request,str) else json.dumps(request)
  env={**os.environ,'FIXTURE_SOCKET':str(self.address),'FIXTURE_INSTALLATION':self.f.identity,'FIXTURE_KEY':str(self.key),'FIXTURE_ROOT_SOCKET':'yes' if root else 'no'}
  env['FIXTURE_TAKE_CREDENTIAL']='yes' if credential else 'no'
  result=subprocess.run([PHP,'-d','display_errors=0','-d','log_errors=0',str(ROOT/'installed-state-host-admission.php')],input=raw.encode(),capture_output=True,env=env,timeout=5)
  self.assertEqual(result.returncode,0);self.assertEqual(result.stderr,b'')
  return json.loads(result.stdout)['accepted']
 def test_exact_original_client_uses_ascii_bridge_mac_and_durable_one_shot_ledger(self):
  request=self.f.permits.issue('check');self.assertTrue(self.probe(request))
  with self.assertRaises(ValueError):self.f.permits.consume(request['capability'])
  self.assertFalse(self.probe(request))
 def test_credential_is_retrieved_once_and_never_sent_to_the_host_socket(self):
  permit=self.f.permits.issue('check'); original=self.server.updates.request; frames=[]
  def record(frame):
   frames.append(frame)
   return original(frame)
  self.server.updates.request=record
  request={**permit,'schema':'aiblue.community.installed-state-request.v2','database_password':'b'*64}
  self.assertFalse(self.probe({**request,'database_password':'invalid'},credential=True))
  self.assertEqual([],frames)
  self.assertTrue(self.probe(request,credential=True))
  self.assertGreaterEqual(len(frames),2)
  self.assertTrue(all(b'database_password' not in frame and b'b'*64 not in frame for frame in frames))
  self.assertFalse(self.probe(request,credential=True))
 def test_caller_candidate_rewrite_does_not_become_host_authority(self):
  request=self.f.permits.issue('check');request['authorization']['candidate_subject_sha256']='e'*64;self.assertFalse(self.probe(request))
 def test_caller_operation_rewrite_is_rejected(self):
  request=self.f.permits.issue('check');request['authorization']['operation_id']='e'*32;self.assertFalse(self.probe(request))
 def test_wrong_installation_and_extra_fields_are_rejected(self):
  request=self.f.permits.issue('check');request['authorization']['installation_id']='ffffffff-ffff-4fff-8fff-ffffffffffff';self.assertFalse(self.probe(request))
  request=self.f.permits.issue('check');request['complete']=True;self.assertFalse(self.probe(request))
 def test_apply_requires_bound_plan_and_check_cannot_claim_one(self):
  request=self.f.permits.issue('check');request['authorization']['plan_sha256']='e'*64;self.assertFalse(self.probe(request))
  self.f.apply_job();request=self.f.permits.issue('before');self.assertTrue(self.probe(request))
 def test_app_owned_endpoint_and_wrong_bridge_key_are_rejected(self):
  request=self.f.permits.issue('check');self.assertFalse(self.probe(request,root=False))
  self.key.write_text('e'*64+'\n');self.assertFalse(self.probe(request))
 def test_changed_job_cannot_redeem_old_capability(self):
  request=self.f.permits.issue('check');self.f.apply_job();self.assertFalse(self.probe(request))
 def test_revocation_between_redeem_and_snapshot_recheck_is_rejected(self):
  request=self.f.permits.issue('check');original=self.server.updates.request
  def revoke(frame):
   body=json.loads(frame.split(b' ',1)[1])
   if body.get('action')=='installed-state-validate':
    self.f.apply_job()
   return original(frame)
  self.server.updates.request=revoke
  self.assertFalse(self.probe(request))
 def test_expired_and_oversized_input_never_authorize(self):
  request=self.f.permits.issue('check');request['authorization']['expires_at']=int(time.time())-1;self.assertFalse(self.probe(request));self.assertFalse(self.probe(' '*8193))
if __name__=='__main__':unittest.main()
