import hashlib
import importlib.util
import json
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest

SCRIPT = Path(__file__).resolve().parents[1] / 'audit.py'
spec = importlib.util.spec_from_file_location('taskman_audit', SCRIPT)
audit = importlib.util.module_from_spec(spec)
spec.loader.exec_module(audit)
sha = lambda value: hashlib.sha256(value).hexdigest()

class AuditTest(unittest.TestCase):
    def test_duplicates_drift_exclusion_and_no_mutation(self):
        with tempfile.TemporaryDirectory() as temp:
            root=Path(temp);(root/'nested').mkdir();(root/'build').mkdir()
            (root/'اصل.txt').write_bytes(b'original');(root/'nested/copy.txt').write_bytes(b'original')
            (root/'changed.txt').write_bytes(b'new');(root/'extra.txt').write_bytes(b'extra')
            (root/'build/generated').write_bytes(b'original')
            before={str(p):p.read_bytes() for p in root.rglob('*') if p.is_file()}
            result=audit.audit(root,{'اصل.txt':sha(b'original'),'changed.txt':sha(b'old'),'missing.txt':sha(b'none')})
            self.assertEqual(result['duplicate_groups'][0]['paths'],['nested/copy.txt','اصل.txt'])
            self.assertEqual(result['comparison']['missing'],['missing.txt'])
            self.assertEqual(result['comparison']['changed'][0]['path'],'changed.txt')
            self.assertEqual(result['comparison']['extra'],['extra.txt','nested/copy.txt'])
            self.assertNotIn('build/generated',result['files'])
            self.assertEqual(before,{str(p):p.read_bytes() for p in root.rglob('*') if p.is_file()})

    def test_symlinks_not_followed(self):
        with tempfile.TemporaryDirectory() as temp, tempfile.TemporaryDirectory() as external:
            root=Path(temp);outside=Path(external);(outside/'secret').write_text('not for scan')
            try:
                (root/'linked').symlink_to(outside,target_is_directory=True)
                (root/'linked-file').symlink_to(outside/'secret')
            except (OSError,NotImplementedError): self.skipTest('Symlinks unavailable')
            result=audit.audit(root)
            self.assertEqual(result['file_count'],0);self.assertEqual(len(result['skipped']),2)
            with self.assertRaises(ValueError): audit.audit(root/'linked')

    def test_manifest_validation_and_cli(self):
        with tempfile.TemporaryDirectory() as temp:
            root=Path(temp);(root/'a').write_bytes(b'a');manifest=root/'reference.json'
            for unsafe in ['../a','/a','a/../b','./a','C:/a','a\\b']:
                manifest.write_text(json.dumps({unsafe:sha(b'a')}))
                with self.assertRaises(ValueError): audit.load_manifest(manifest)
            manifest.write_text(json.dumps({'a':sha(b'a')}))
            result=subprocess.run([sys.executable,str(SCRIPT),str(root),'--manifest',str(manifest)],capture_output=True,text=True)
            self.assertEqual(result.returncode,0,result.stderr)
            report=json.loads(result.stdout)
            self.assertEqual(report['comparison']['matched'],['a']);self.assertEqual(report['comparison']['extra'],[])
            manifest.write_text('{bad')
            result=subprocess.run([sys.executable,str(SCRIPT),str(root),'--manifest',str(manifest)],capture_output=True,text=True)
            self.assertEqual(result.returncode,2)

if __name__=='__main__': unittest.main()
