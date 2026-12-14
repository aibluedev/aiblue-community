"""Synthetic no-DB setup, no existing credentials or provider calls."""
import importlib.util
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest
ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('installer_locale', ROOT/'scripts/installer-localization.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)

class InstallerLocalizationTest(unittest.TestCase):
    def test_same_catalog_and_enabled_choices(self):
        c = module.InstallerCatalog(ROOT)
        self.assertEqual({'en', 'pt_BR'}, set(c.enabled()))
        self.assertEqual('.env já existe; preservado sem alterações', c.translate('.env already exists; left unchanged', 'pt_BR'))
        self.assertEqual('Created .env with local-only secrets', c.translate('Created .env with local-only secrets', 'en'))
        with self.assertRaisesRegex(ValueError, 'disabled'): c.messages('../../en')
        with self.assertRaisesRegex(ValueError, 'duplicate_key'): module.unique_pairs([('same', 1), ('same', 2)])

    def test_setup_is_once_only_and_never_prints_secrets(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory); (root/'scripts').mkdir()
            for name in ['configure-local.py', 'installer-localization.py']:
                shutil.copyfile(ROOT/'scripts'/name, root/'scripts'/name)
            shutil.copytree(ROOT/'lang',root/'lang')
            (root/'.env.example').write_text('APP_KEY=\nDB_PASSWORD=\nDB_MIGRATOR_PASSWORD=\n')
            command=['python3',str(root/'scripts/configure-local.py')]
            listed=subprocess.run(command+['--list-locales'],capture_output=True,text=True,check=True)
            self.assertIn('pt_BR',listed.stdout);self.assertFalse((root/'.env').exists())
            first=subprocess.run(command+['--locale','pt_BR'],capture_output=True,text=True,check=True)
            data=(root/'.env').read_bytes()
            self.assertIn(b'AIBLUE_INSTALLER_LOCALE=pt_BR',data)
            self.assertIn('segredos somente locais',first.stdout);self.assertNotIn('base64:',first.stdout)
            self.assertEqual(0o600,(root/'.env').stat().st_mode & 0o777)
            for args in [['--locale','en'],['--locale','invalid']]:
                result=subprocess.run(command+args,capture_output=True)
                self.assertNotEqual(0,result.returncode);self.assertEqual(data,(root/'.env').read_bytes())

    def test_shipped_hash_is_verified_without_executing_content(self):
        with tempfile.TemporaryDirectory() as directory:
            root=Path(directory);shutil.copytree(ROOT/'lang',root/'lang')
            p=root/'lang/packs/en.json';p.write_bytes(p.read_bytes()+b' ')
            with self.assertRaisesRegex(ValueError,'language_base_integrity'):module.InstallerCatalog(root).messages('en')

if __name__=='__main__':unittest.main()
