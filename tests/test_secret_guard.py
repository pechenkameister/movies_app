"""Offline-only. Git objects below exist only in disposable test repositories."""
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = 'scripts/check_secrets.py'
SENTINEL = 'fake-' + 'abcdef12' * 5


class Guard(unittest.TestCase):
    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.root = Path(tmp.name)
        self.env = {k: v for k, v in os.environ.items() if not k.startswith('GIT_')}
        self.env.update(GIT_CONFIG_NOSYSTEM='1', GIT_CONFIG_GLOBAL=os.devnull,
                        GIT_AUTHOR_NAME='Fixture', GIT_COMMITTER_NAME='Fixture',
                        GIT_AUTHOR_EMAIL='test@example.invalid', GIT_COMMITTER_EMAIL='test@example.invalid')
        self.git('init', '-q')
        self.git('config', 'core.hooksPath', '.githooks')
        (self.root / 'scripts').mkdir()
        shutil.copy(ROOT / SCRIPT, self.root / SCRIPT)
        shutil.copytree(ROOT / '.githooks', self.root / '.githooks')
        self.source = self.root / 'settings.txt'

    def git(self, *args, data=b''):
        return subprocess.check_output(['git', *args], cwd=self.root, env=self.env, input=data).decode().strip()

    def check(self, *args, data='', blocked=False):
        result = subprocess.run(args, cwd=self.root, env=self.env, input=data, text=True, capture_output=True)
        self.assertNotIn(SENTINEL, result.stdout + result.stderr)
        self.assertEqual(result.returncode != 0, blocked, result.stderr)
        if blocked:
            self.assertIn('block', result.stderr.lower())

    def tree(self, text, base=None):
        self.source.write_text(text)
        self.git('add', self.source.name)
        args = ['commit-tree', self.git('write-tree'), '-m', 'fixture']
        if base:
            args.extend(['-p',base])
        return self.git(*args)

    def test_staged_not_working_copy(self):
        self.source.write_text('token = "' + SENTINEL + '"')
        self.git('add', self.source.name)
        self.source.write_text('No secrets')
        self.check('.githooks/pre-commit', blocked=True)
        self.check(sys.executable, SCRIPT, 'files', self.source.name)
        self.git('add', self.source.name)
        self.source.write_text("api_key='" + SENTINEL + "'")
        self.check('.githooks/pre-commit')
        self.check(sys.executable, SCRIPT, 'files', self.source.name, blocked=True)

    def test_history_includes_deleted_secret(self):
        base = self.tree('OK')
        middle = self.tree('Authorization: Bearer ' + SENTINEL, base)
        tip = self.tree('clean again', middle)
        zero = '0' * len(tip)
        ref = 'refs/heads/test'
        for old in (zero,base,'a'*len(tip)):
            self.check('.githooks/pre-push', data=f'{ref} {tip} {ref} {old}\n', blocked=True)
        self.check('.githooks/pre-push', data=f'{ref} {base} {ref} {zero}\n')
        self.check('.githooks/pre-push', data=f'(delete) {zero} {ref} {tip}\n')
        self.check('.githooks/pre-push', data='invalid record\n', blocked=True)

    def test_private_paths_and_binary_containers(self):
        for name in ['config.p12','password.txt','.env.production','giga-catalog.json',
                     'release.apk','private.key','android/.tooling/signing/example',
                     'ios/Local/RouterPolicy.swift','ios/.build/session.txt','ios/prod.ipa',
                     'ios/Cinema.xcodeproj/xcuserdata/user.data','ios/embedded.mobileprovision']:
            path = self.root / name
            path.parent.mkdir(parents=True,exist_ok=True)
            path.write_bytes(b'Not a real secret')
            self.check(sys.executable,SCRIPT,'files',name,blocked=True)
        self.source.write_bytes(b'PK\x03\x04' + b'placeholder')
        self.check(sys.executable,SCRIPT,'files',self.source.name,blocked=True)
        self.git('add','-f','config.p12')
        self.check('.githooks/pre-commit',blocked=True)

    def test_redaction_and_safe_certificate(self):
        for data in ['DEVELOPMENT_TEAM = ' + 'A' * 10 + ';','-----BEGIN ' + 'PRIVATE KEY-----','gh'+'p_' + 'A'*36,
                     'https://user:' + SENTINEL + '@test.invalid','password=' + SENTINEL]:
            self.source.write_text(data)
            self.check(sys.executable,SCRIPT,'files',self.source.name,blocked=True)
        self.source.write_text('-----BEGIN CERTIFICATE-----')
        self.check(sys.executable,SCRIPT,'files',self.source.name)


if __name__ == '__main__':
    unittest.main(verbosity=2)
