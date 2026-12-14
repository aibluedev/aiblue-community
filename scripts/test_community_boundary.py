import io
import shutil
import subprocess
import tarfile
import tempfile
from pathlib import Path
import unittest
import community_boundary as guard

class CommunityBoundaryTest(unittest.TestCase):
    def test_private_paths_and_manifests_fail(self):
        for name in ['commercial/official-billing/src/Billing.php', 'commercial/official-commerce/src/Authority.php', 'commercial/official-commerce/config.php', 'app/runtime-candidate.md', 'data/private-packages/kernel.txt', 'core-licenses/receipt.json', 'pilot-authorization.json', 'pilot-evaluation-authorization.json', 'owner-evaluation-authorization.json']:
            with self.assertRaises(ValueError): guard.check_bytes(name, b'private fixture')
        with self.assertRaises(ValueError): guard.check_bytes('app/manifest.json', b'{"activation":"licensed","release_status":"licensed_release"}')
        with self.assertRaises(ValueError): guard.check_bytes('database/seeders/Seed.php', b'insert ai_core_entitlements')

    def test_synthetic_test_code_is_not_a_bundled_runtime(self):
        guard.check_bytes('tests/Feature/LicenseTest.php', b'original synthetic test, no runtime package')
        guard.check_bytes('app/Platform/AI/CoreRuntime.php', b'public service contract, no private package')

    def test_archive_guard_checks_actual_entries(self):
        with tempfile.TemporaryDirectory() as tmp:
            path=Path(tmp)/'source.tar'
            with tarfile.open(path,'w') as archive:
                entry=tarfile.TarInfo('public/runtime-candidate.md');data=b'original synthetic forbidden fixture';entry.size=len(data);archive.addfile(entry,io.BytesIO(data))
            with self.assertRaises(ValueError): guard.check_archive(path)

    def test_private_institutional_adapter_is_rejected_in_tree_and_archive(self):
        for name, data in (
            ('app/Platform/AI/CastiaInstitutionalBridge.php', b'<?php // separate extension'),
            ('app/Providers/Registration.php', rb"<?php $contract = 'AiBlue\\Castia\\Contracts\\InstitutionalSourceV1';"),
            ('bootstrap/registration.php', rb'<?php use AiBlue\Castia\Contracts\InstitutionalNativePolicyV1 as Policy;'),
        ):
            with self.subTest(name=name), tempfile.TemporaryDirectory() as tmp:
                root = Path(tmp)
                runtime = root / name
                runtime.parent.mkdir(parents=True)
                runtime.write_bytes(data)
                with self.assertRaisesRegex(ValueError, 'CASTIA institutional runtime'):
                    guard.check_root(root)
                archive_path = root / 'source.tar'
                with tarfile.open(archive_path, 'w') as archive:
                    archive.add(runtime, arcname=name)
                with self.assertRaisesRegex(ValueError, 'CASTIA institutional runtime'):
                    guard.check_archive(archive_path)

    def test_public_extension_hooks_and_manual_rights_remain_available(self):
        guard.check_bytes('app/Contracts/ScopedExecutionSource.php', b'interface ScopedExecutionSource {}')
        guard.check_bytes('app/Providers/InstalledPackagesServiceProvider.php',
                          b"// signed installation registry and optional official.castia-ct")
        guard.check_bytes('app/Platform/Modules/ModuleRights.php',
                          b"// generic live rights, including official.castia-ct")

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI is required for the public PHP boundary guard')
    def test_php_boundary_rejects_commercial_bindings_but_accepts_generic_hooks(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            for folder in (*guard.RUNTIME_ROOTS, 'scripts'):
                (root / folder).mkdir()
            script = root / 'scripts/community-boundary.php'
            shutil.copyfile(Path(__file__).with_name(script.name), script)
            source = root / 'app/Registration.php'
            source.write_text('<?php // generic ScopedExecutionSource, official.castia-ct')
            allowed = subprocess.run(['php', str(script)], capture_output=True, check=False)
            self.assertEqual(allowed.returncode, 0, allowed.stderr)
            source.write_bytes(rb"<?php $contract = 'AiBlue\\Castia\\Contracts\\InstitutionalRuntimeV1';")
            refused = subprocess.run(['php', str(script)], capture_output=True, check=False)
            self.assertEqual(refused.returncode, 5, refused.stderr)
            self.assertIn(b'CASTIA institutional runtime', refused.stderr)
