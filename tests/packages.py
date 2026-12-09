#!/usr/bin/env python3
"""Verify distributable ZIPs, their hashes, descriptors and runtime payload."""
import hashlib,json,subprocess,tempfile,zipfile
from pathlib import Path
root=Path(__file__).resolve().parents[1]
subprocess.run(['python3',str(root/'scripts/build-packages.py')],check=True)
for line in (root/'dist/SHA256SUMS').read_text().splitlines():
 sha,name=line.split(maxsplit=1); archive=root/'dist'/name
 assert hashlib.sha256(archive.read_bytes()).hexdigest()==sha
 with zipfile.ZipFile(archive) as z:
  assert z.testzip() is None
  names=z.namelist(); top=names[0].split('/')[0]
  assert all(n.startswith(top+'/') and '..' not in Path(n).parts for n in names)
  manifest=json.loads(z.read(top+'/install/manifest.json'))
  for name,sha in manifest['files'].items():
   assert hashlib.sha256(z.read(top+'/'+name)).hexdigest()==sha
  assert len(names)==len(manifest['files'])+1
  assert not any('/vendor/' in n or '/.git/' in n or n.endswith('.env') for n in names)
  descriptor=z.read(top+'/install/assets/modules/'+manifest['name']+'-installer.tpl').decode()
  assert '@category module' in descriptor
  if manifest['name']=='evolution-mcp':
   assert '* Evolution MCP Settings' in descriptor and '/assets/settings.php' in descriptor
   assert b'/assets/settings.php' in z.read(top+'/core/custom/packages/evolution-mcp/setup-module.php')
  else:
   assert 'setup-module.php' in descriptor
  prefix=top+'/core/custom/packages/'+manifest['name']+'/'
  for f in ['bootstrap.php','install.php','setup-module.php','README.md','src/Installer.php' if manifest['name']!='ai-assistant' else 'src/Services/Installer.php']:
   assert prefix+f in names
 print('PASS installable ZIP, manifest and clean payload:',archive.name)
