"""Audit unpacked release contents locally. Never log matched bytes."""
from pathlib import Path
import re
import subprocess
import sys
import zipfile

base = Path(__file__).resolve().parent
tools = Path(sys.argv[2])
apk = Path(sys.argv[1])
sys.path.insert(0, str(base.parent / 'scripts'))
from check_secrets import PATTERNS


def check(ok, message):
    if not ok:
        raise SystemExit('APK audit failed: ' + message)


def dump(tool, *args):
    return subprocess.check_output([tools / tool, 'dump', *args], text=True)


resources = dump('aapt2', 'resources', apk)
def resource(name):
    match = re.search(r'\b' + re.escape(name) + r'\s+\(\) \(file\) (res/\S+)', resources)
    check(match, 'missing ' + name)
    return match.group(1)


def xml(name):
    return dump('aapt', 'xmltree', apk, name)


manifest = xml('AndroidManifest.xml')
for flag in ('usesCleartextTraffic', 'allowBackup', 'fullBackupContent'):
    check(re.search('android:' + flag + r'.*?\(type 0x12\)0x0\s', manifest), flag)
check('android:debuggable' not in manifest, 'debug mode')
check('android:dataExtractionRules' in manifest and 'android:networkSecurityConfig' in manifest, 'policy wiring')
policy = xml(resource('xml/native_security'))
check('cleartextTrafficPermitted=(type 0x12)0x0' in policy and 'domain-config' not in policy, 'HTTP policy')
extraction = xml(resource('xml/no_device_transfer'))
for name in ('cloud-backup', 'device-transfer'):
    block = extraction.split('E: ' + name)[-1].split('E: device-transfer')[0]
    check('domain="sharedpref"' in block and 'domain="root"' in block and 'E: include' not in block, 'transfer policy')

private = base / '.tooling'
needles = [(private / 'signing/password.txt').read_bytes().strip(),
           (private / 'signing/family-movies.p12').read_bytes(),
           (private / 'tls/server.key').read_bytes().splitlines()[1],
           b'http://192.168.1.1:81', b'gigafamily_device']
check(all(len(needle) > 7 for needle in needles), 'local inputs')
with zipfile.ZipFile(apk) as archive:
    check(archive.testzip() is None, 'archive consistency')
    check(archive.read(resource('raw/giga_router')) == (private / 'public-res/raw/giga_router.der').read_bytes(),
          'unexpected public certificate')
    found = False
    for name in archive.namelist():
        check(not re.search(r'(?i)\.(?:p12|pfx|jks|keystore|key|pem|php|env|log|bak)$|giga-catalog.json|known_hosts|password.txt', name), 'private file type')
        data = archive.read(name)
        check(not any(needle in data for needle in needles), 'private bytes or legacy endpoint')
        if name.endswith('.dex'):
            found |= b'https://192.168.1.1:9443/giga-family.php' in data
        for reason, pattern in PATTERNS:
            check(not pattern.search(data), reason)
    check(found, 'HTTPS endpoint')
    print('APK audit OK:', len(archive.namelist()), 'entries, network and backup policies, Giga certificate and secret scan')
