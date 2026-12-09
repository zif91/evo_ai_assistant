#!/usr/bin/env python3
"""Build independent Extras ZIPs. No vendor, credentials, fixtures or Git metadata."""
import argparse, hashlib, json, zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
SPECS = [
    ('ai-assistant', '1.3.1', ROOT, 'AI Assistant', r'EvolutionCMS\AiAssistant\Services\Installer',
     ['LICENSE','bootstrap.php','install.php','worker.php','composer.json','README.md','CHANGELOG.md','src','assets','config','lang','migrations','public','views','docs']),
    ('resource-versions', '1.0.0', ROOT/'packages/resource-versions', 'Resource Versions', r'EvolutionCMS\ResourceVersions\Installer',
     ['LICENSE','bootstrap.php','install.php','composer.json','README.md','src','assets','views']),
    ('evolution-mcp', '1.1.0', ROOT/'packages/evolution-mcp', 'Evolution MCP', r'EvolutionCMS\Mcp\Installer',
     ['LICENSE','bootstrap.php','install.php','server.php','composer.json','README.md','src','docs','assets']),
]

def build(out):
    out.mkdir(parents=True, exist_ok=True)
    results=[]
    for name,version,source,title,installer,entries in SPECS:
        top=f'{name}-{version}'
        base=f'{top}/core/custom/packages/{name}'
        files={}
        for entry in entries:
            p=source/entry
            if not p.exists(): raise FileNotFoundError(p)
            for f in ([p] if p.is_file() else sorted(p.rglob('*'))):
                if f.is_file(): files[f'{base}/{f.relative_to(source).as_posix()}']=f.read_bytes()
        files[f'{base}/setup-module.php']=(ROOT/'packaging/setup-module.php').read_bytes()
        descriptor=f'''<?php
/**
 * {title} Installer
 *
 * Install or update {title}
 *
 * @category module
 * @version {version}
 * @internal @modx_category EVO Packages
 */
$packageName = '{name}';
$packageTitle = '{title} {version}';
$installerClass = '{installer.replace(chr(92), chr(92)*2)}';
require MODX_BASE_PATH . 'core/custom/packages/{name}/setup-module.php';
'''
        if name == 'evolution-mcp':
            # Old Installer descriptors keep working after a ZIP upgrade.
            files[f'{base}/setup-module.php'] = b"<?php\nrequire __DIR__ . '/assets/settings.php';\n"
            descriptor = f"""<?php
/**
 * Evolution MCP Settings
 *
 * Connect a client to Evolution via HTTPS
 *
 * @category module
 * @version {version}
 * @internal @modx_category EVO Packages
 */
require EVO_CORE_PATH . 'custom/packages/evolution-mcp/assets/settings.php';
"""
        files[f'{top}/install/assets/modules/{name}-installer.tpl']=descriptor.encode()
        instruction=f'''# {title} {version}

Сначала сделайте резервную копию сайта и БД.

Через менеджер: Модули → Extras → установка из ZIP. Загрузите ЭТОТ архив,
установите модуль «{title} Installer», затем откройте его в Модулях
и нажмите «Установить / обновить пакет». Перезагрузите менеджер.

Через файлы: из архива скопируйте каталог core/ в корень сайта с объединением
каталогов. Не заменяйте и не удаляйте существующий core/. Из корня сайта выполните:

php core/custom/packages/{name}/install.php

Composer и Git не требуются. Подробнее:
core/custom/packages/{name}/README.md
'''
        if name == 'evolution-mcp':
            instruction = """# Evolution MCP

Сделайте резервную копию сайта и БД. В менеджере откройте Модули → Extras,
загрузите ZIP и установите модуль Evolution MCP Settings. Откройте его,
проверьте предложенный адрес и нажмите «Включить MCP». Скопируйте URL
в свой MCP-клиент, выберите OAuth и подтвердите доступ под обычным логином
Evolution. Права редактирования включаются отдельно в «Права и разделы сайта».

Подробнее: core/custom/packages/evolution-mcp/README.md
"""
        files[f'{top}/install/INSTALL_RU.md']=instruction.encode()
        manifest={'name':name,'version':version,'evolution':'CE 3.1.31','php':'8.1–8.4',
                  'files':{k.removeprefix(top+'/'):hashlib.sha256(v).hexdigest() for k,v in sorted(files.items())}}
        files[f'{top}/install/manifest.json']=json.dumps(manifest,ensure_ascii=False,indent=2).encode()
        target=out/f'{name}-{version}.zip'
        with zipfile.ZipFile(target,'w',zipfile.ZIP_DEFLATED) as z:
            for path,data in sorted(files.items()):
                info=zipfile.ZipInfo(path,(2026,11,30,0,0,0));info.compress_type=zipfile.ZIP_DEFLATED;info.external_attr=0o100644<<16
                z.writestr(info,data)
        results.append((target.name,hashlib.sha256(target.read_bytes()).hexdigest()))
        print(f'{target} ({target.stat().st_size} bytes)')
    (out/'SHA256SUMS').write_text(''.join(f'{sha}  {name}\n' for name,sha in results))

if __name__=='__main__':
    p=argparse.ArgumentParser();p.add_argument('--output',type=Path,default=ROOT/'dist');build(p.parse_args().output)
