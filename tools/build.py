#!/usr/bin/env python3
"""Build the headerless Code Snippets file and installable WordPress ZIP."""
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile, ZipInfo
import re

root = Path(__file__).resolve().parents[1]
source = (root / 'tsml-time-zone-fix.php').read_text(encoding='utf-8')
assert source.startswith('<?php\n'), 'Expected opening PHP tag'
version = re.search(r'\* Version:\s*(\S+)', source).group(1)
(root / 'tsml-time-zone-fix.snippet.txt').write_text(source[6:], encoding='utf-8')
files = [
    'tsml-time-zone-fix.php', 'tsml-time-zone-fix.snippet.txt',
    'README.md', 'INSTALLATION.md', 'USAGE.md', 'CHANGELOG.md',
    'LICENSE', 'BOUNDARY-LICENSE.txt', 'VALIDATION.md',
    'docs/TECHNICAL.md', 'docs/US-GEODATA.md',
]
archive = root / 'tsml-time-zone-fix.zip'
with ZipFile(archive, 'w') as bundle:
    for name in files:
        entry = ZipInfo('tsml-time-zone-fix/' + name, date_time=(1980, 1, 1, 0, 0, 0))
        entry.compress_type = ZIP_DEFLATED
        entry.external_attr = 0o100644 << 16
        bundle.writestr(entry, (root / name).read_bytes())
with ZipFile(archive) as bundle:
    assert bundle.testzip() is None
    assert bundle.read('tsml-time-zone-fix/tsml-time-zone-fix.php') == (root / 'tsml-time-zone-fix.php').read_bytes()
    assert not any(name.endswith('.geojson') for name in bundle.namelist())
print('Built Time Zone Fix ' + version + ': snippet text and ' + archive.name)
