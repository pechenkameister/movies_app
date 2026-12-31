#!/usr/bin/env python3
"""Offline, fail-closed checks for this project's staged, outgoing and upload files.

No service calls, real credentials or secret allowlist required. Never print matched
values, file contents, Git diagnostics or remote URLs. This is a guardrail, not DLP.
"""
import os
from pathlib import Path
import re
import stat
import subprocess
import sys

MAX_BYTES = 8 * 1024 * 1024
PRIVATE = re.compile(
    r'(?:^|/)(?:\.tooling|\.ssh|\.git|signing|\.gradle|\.kotlin|\.idea|android/dist|ios/Local|ios/\.build|xcuserdata|[^/]+\.xcarchive|[^/]+\.xcresult)(?:/|$)'
    r'|(?:^|/)(?:\.env(?:\..*)?|giga-catalog\.json|(?:giga-)?known[_-]hosts|local\.properties|'
    r'password\.txt|(?:credentials|secrets?)(?:\..*)?|id_(?:rsa|dsa|ecdsa|ed25519)|\.netrc|\.npmrc)$'
    r'|\.(?:ipa|mobileprovision|provisionprofile|xcuserstate|apk|aab|p12|pfx|pkcs12|key|pem\.key|jks|keystore|password|log|bak|dump|sqlite3?|db)$', re.I)
RULES = {
    'Apple team identifier': rb'(?im)^\s*(?:DEVELOPMENT_TEAM|DevelopmentTeam)\s*=\s*"?[A-Z0-9]{10}\b',

    'private key': rb'-----BEGIN (?:[A-Z0-9 -]* )?PRIVATE KEY(?: BLOCK)?-----',
    'API token': rb'(?:gh[pousr]_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{40,}|AIza[\w-]{35}|'
                 rb'(?:AKIA|ASIA)[A-Z0-9]{16}|sk-[\w-]{32,}|glpat-[\w-]{16,}|xox[baprs]-[\w-]{16,})',
    'JWT': rb'eyJ[\w-]{10,}\.eyJ[\w-]{8,}\.[\w-]{10,}',
    'embedded credentials': rb'(?i)(?:https?|s?ftp|postgres(?:ql)?|mysql|redis|mongodb|ssh)://[^\s/@:]{1,80}:[^\s/@]{3,160}@',
    'authorization': rb'(?i)\b(?:bearer|basic)[ \t]+[A-Za-z0-9_+./=-]{16,}',
    'device token': rb"""(?i)\bgiga(?:family|native)(?:_\w+)?["']?\s*(?:=>|[:=])\s*["']?[0-9a-f]{48,64}\b""",
    'credential literal': rb'''(?i)\b(?:[a-z0-9_-]*(?:password|passwd|passphrase|api[_-]?key|token|secret))["']?\s*(?:=>|[:=])\s*(?:["'][^"'\r\n$]{8,}["']|[A-Za-z0-9_+./=-]{14,}(?=\s*$|[;&,]))''',
}
PATTERNS = [(name, re.compile(rule, re.M)) for name, rule in RULES.items()]
# Only two specific mock values in the isolated PHP integration test.
TEST = 'tests/test_native_api.py'


def git(*args):
    return subprocess.check_output(['git', *args], stderr=subprocess.DEVNULL,
        env={**os.environ, 'GIT_NO_LAZY_FETCH': '1', 'GIT_NO_REPLACE_OBJECTS': '1'})


def reject(reason, path):
    # A filename can itself contain a token or terminal escape sequences.
    if not re.fullmatch(r'[\w./-]{1,220}', path) or re.search(r'[\w-]{30,}', path):
        path = '[redacted path]'
    raise SystemExit(f'Secret check blocked: {reason} ({path}). No content displayed.')


def check_name(path):
    if PRIVATE.search(path):
        reject('private or generated file', path)


def inspect(path, data):
    if data.startswith((b'PK\x03\x04', b'\xfe\xed\xfe\xed', b'SQLite format 3\0')):
        reject('unreviewed archive, keystore or database', path)
    # Check ASCII secrets in UTF-16 material as well.
    data = data.replace(b'\0', b'')
    if path == TEST:
        data = re.sub(rb"""(GIGA_(?:TMDB_BEARER_TOKEN|JACRED_API_KEY)=)'test-only-(?:bearer|jacred)'""",
                      rb"\1''", data)
    for reason, pattern in PATTERNS:
        if pattern.search(data):
            reject(reason, path)


def working_file(name):
    path = Path(name)
    if path.is_absolute() or '..' in path.parts or not path.name:
        reject('expected a relative file path inside the project', name)
    name = path.as_posix()
    check_name(name)
    if any(p.is_symlink() for p in (path, *path.parents)) or not stat.S_ISREG(path.stat().st_mode):
        reject('not a regular project file', name)
    if path.stat().st_size > MAX_BYTES:
        reject('file exceeds scan limit', name)
    inspect(name, path.read_bytes())


def snapshot(revision, checked):
    entries = git('ls-tree', '-r', '-z', revision) if revision else git('ls-files', '-s', '-z')
    for record in entries.split(b'\0'):
        if not record:
            continue
        meta, raw = record.split(b'\t', 1)
        path = os.fsdecode(raw)
        check_name(path)
        mode, second, third = meta.decode('ascii').split()
        if mode not in ('100644', '100755') or (not revision and third != '0'):
            reject('link, submodule or unresolved merge', path)
        oid = third if revision else second
        key = (oid, path == TEST)
        if key in checked:
            continue
        if int(git('cat-file', '-s', oid)) > MAX_BYTES:
            reject('file exceeds scan limit', path)
        inspect(path, git('cat-file', 'blob', oid))
        checked.add(key)


def outgoing():
    revisions = set()
    for record in sys.stdin.buffer:
        _, tip, _, old = record.decode('ascii', 'surrogateescape').split()
        if not all(re.fullmatch(r'(?:[a-f0-9]{40}|[a-f0-9]{64})', sha) for sha in (tip, old)):
            raise ValueError()
        if not tip.strip('0'):  # Branch deletion.
            continue
        if git('rev-parse', '--is-shallow-repository').strip() != b'false':
            reject('full history required', 'history')
        while git('cat-file', '-t', tip).strip() == b'tag':
            tag = git('cat-file', 'tag', tip)
            inspect('tag', tag)
            tip = tag.splitlines()[0].split()[1].decode('ascii')
            if not re.fullmatch(r'[a-f0-9]{40,64}', tip):
                raise ValueError()
        tip = git('rev-parse', '--verify', tip + '^{commit}').strip().decode()
        scope = [tip]
        if old.strip('0'):
            try:
                base = git('rev-parse', '--verify', old + '^{commit}').strip().decode()
                scope.append('^' + base)
            except subprocess.CalledProcessError:
                pass  # Unknown remote base. Check all reachable local history instead.
        revisions.update(git('rev-list', *scope).decode().splitlines())
    checked = set()
    for rev in revisions:
        inspect('commit message', git('cat-file', 'commit', rev).partition(b'\n\n')[2])
        snapshot(rev, checked)
    return len(revisions)


def main(args):
    if args == ['outgoing']:
        count = outgoing()
        print(f'Secret check passed for {count} outgoing commits.')
        return
    if args == ['staged']:
        checked = set()
        snapshot(None, checked)
        print(f'Secret check passed for {len(checked)} staged blobs.')
        return
    if args == ['workspace']:
        paths = [os.fsdecode(p) for p in git('ls-files', '--cached', '--others', '--exclude-standard', '-z').split(b'\0') if p]
    elif args[:1] == ['files'] and len(args) > 1:
        paths = args[1:]
    else:
        raise SystemExit('Usage: check_secrets.py staged | outgoing | workspace | files PATH ...')
    for path in paths:
        working_file(path)
    print(f'Secret check passed for {len(paths)} files.')


if __name__ == '__main__':
    try:
        main(sys.argv[1:])
    except (OSError, ValueError, subprocess.SubprocessError, IndexError):
        raise SystemExit('Secret check incomplete. Check Git and file availability. Publication blocked.')
