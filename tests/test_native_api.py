"""Offline regression tests. Run python3 tests/test_native_api.py (PHP CLI + curl, mbstring, DOM).

Both servers listen on loopback only. The PHP copy lives in a temporary directory.
All external services, including Transmission, are replaced by the local fixture.
"""
import hashlib
import json
import os
import re
from http.cookiejar import CookieJar, DefaultCookiePolicy
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import unittest
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import build_opener, HTTPCookieProcessor, ProxyHandler, Request

ROOT = Path(__file__).resolve().parents[1]
INFO = (b'd5:filesld6:lengthi8e4:pathl7:one.mkveed6:lengthi7e4:pathl7:sub.srtee'
        b'd6:lengthi6e4:pathl7:two.mkveee4:name6:Seasone')
SERIES = hashlib.sha1(INFO).hexdigest()
MOVIE = 'a' * 40
MOVIE_ARGS = dict(media_type='movie', media_id='21', target=MOVIE)
TV_ARGS = dict(media_type='tv', media_id='22', target=SERIES)


class Services(BaseHTTPRequestHandler):
    def log_message(self, *_):
        pass

    def send(self, data, mime='application/json', status=200):
        self.send_response(status)
        self.send_header('Content-Type', mime)
        self.send_header('X-Transmission-Session-Id', 'fixture-id')
        self.end_headers()
        self.wfile.write(data if isinstance(data, bytes) else json.dumps(data).encode())

    def do_GET(self):
        path = urlsplit(self.path).path
        film = dict(id=21, media_type='movie', title='Лето', vote_average=8.5,
                    release_date='2024-01-02', poster_path='/test.jpg', overview='О поездке')
        series = dict(id=22, media_type='tv', name='Сезоны', first_air_date='2025-01-01')
        if path == '/3/search/multi':
            return self.send(dict(results=[film, series, dict(film, id=23, adult=True)]))
        if path in ('/3/movie/21', '/3/tv/22'):
            return self.send(film if path.endswith('21') else series)
        if path == '/api/v2.0/indexers/all/results':
            return self.send({'Results': [
                dict(Title='Лето 2160p', Seeders=10, Size=2**34, Tracker='example',
                     MagnetUri='magnet:?xt=urn:btih:' + MOVIE),
                dict(Title='Сезоны 720p', Seeders=77, Size=2**31, Tracker='fixture',
                     Details='https://nnmclub.to/forum/viewtopic.php?t=11',
                     MagnetUri='magnet:?xt=urn:btih:' + SERIES)]})
        if path == '/forum/viewtopic.php':
            return self.send(b'<h1><a class="maintitle">Season</a></h1><div class="postbody">'
                             b'<a href="download.php?id=10">torrent</a></div>', 'text/html')
        if path == '/forum/download.php':
            return self.send(b'd4:info' + INFO + b'e', 'application/x-bittorrent')
        self.send({}, status=404)

    def do_POST(self):
        if self.path != '/app/transmission/rpc':
            return self.send({}, status=404)
        request = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        if self.headers.get('X-Transmission-Session-Id') != 'fixture-id':
            return self.send({}, status=409)
        method, args = request['method'], request['arguments']
        fixture = self.server
        if method == 'torrent-get':
            torrents = [fixture.task] if MOVIE in args.get('ids', [MOVIE]) else []
            reply = {'torrents': torrents}
        elif method == 'session-get':
            reply = fixture.settings
        elif method in ('torrent-add', 'torrent-remove'):
            fixture.mutations.append((method, args))
            reply = {fixture.add_result: {'hashString': MOVIE}} if method == 'torrent-add' else {}
        else:
            return self.send({}, status=400)
        self.send({'result': 'success', 'arguments': reply})


class Cinema(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        temp = tempfile.TemporaryDirectory()
        cls.addClassCleanup(temp.cleanup)
        cls.root = base = Path(temp.name).resolve()
        cls.media = base / 'Фильмы'
        cls.media.mkdir()
        (base / 'opt/etc').mkdir(parents=True)
        (base / 'opt/giga-media').symlink_to(cls.media)
        (base / 'opt/etc/giga-local-transmission.enabled').touch()
        services = cls.mock = HTTPServer(('127.0.0.1', 0), Services)
        cls.addClassCleanup(services.server_close)
        threading.Thread(target=services.serve_forever, daemon=True).start()
        cls.addClassCleanup(services.shutdown)
        web = base / 'web'
        app = web / 'rutorrent'
        app.mkdir(parents=True)
        # Repoint every PHP curl request to the same loopback mock, independent of host.
        prepend = base / 'fixture.php'
        prepend.write_text("""<?php
if (isset($_SERVER['HTTP_X_FIXTURE_PUBLIC'])) {
    $_SERVER['REMOTE_ADDR'] = '192.0.2.2';
}
function fixtureCurl(string $url) {
    $parts = parse_url($url);
    return curl_init('http://127.0.0.1:%d' . $parts['path'] .
        (isset($parts['query']) ? '?' . $parts['query'] : ''));
}
""" % services.server_port)
        for src in ROOT.glob('giga-*.php'):
            text = src.read_text().replace('curl_init(', 'fixtureCurl(').replace('CURLPROTO_HTTPS', 'CURLPROTO_HTTP')
            text = text.replace("'/opt/", f"'{base}/opt/").replace("'/tmp/giga-", f"'{base}/giga-")
            text = text.replace('const GIGA_FAMILY_PAIR_UID = 0;', f'const GIGA_FAMILY_PAIR_UID = {os.getuid()};')
            dest = web if src.name == 'giga-family.php' else app
            (dest / src.name).write_text(text)
        for name in ['giga-cinema-ui.css', 'giga-catalog-sheet.js']:
            shutil.copyfile(ROOT / name, app / name)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            addr = '127.0.0.1:%d' % sock.getsockname()[1]
        cls.url = f'http://{addr}/giga-family.php'
        cls.env = dict(PATH=os.environ['PATH'], GIGA_TMDB_BEARER_TOKEN='test-only-bearer',
                       GIGA_JACRED_API_KEY='test-only-jacred')
        process = subprocess.Popen(['php', '-d', f'auto_prepend_file={prepend}', '-d', 'allow_url_fopen=0',
                                    '-d', f'open_basedir={base}', '-S', addr, '-t', str(web)],
                                   env=cls.env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        cls.addClassCleanup(process.wait, 5)
        cls.addClassCleanup(process.terminate)
        for _ in range(100):
            try:
                with socket.create_connection(('127.0.0.1', int(addr.split(':')[1])), timeout=.1):
                    return
            except OSError:
                time.sleep(.025)
        raise RuntimeError('Local PHP server did not start')

    def setUp(self):
        # The fixture represents the local hop after TLS termination only.
        self.cookies = CookieJar(DefaultCookiePolicy(secure_protocols=('https', 'http')))
        self.client = build_opener(ProxyHandler({}), HTTPCookieProcessor(self.cookies))
        self.csrf = ''
        self.mock.settings = {'incomplete-dir-enabled': False}
        self.mock.mutations = []
        self.mock.add_result = 'torrent-added'
        self.mock.task = dict(name='Лето.mkv', hashString=MOVIE, downloadDir=str(self.media), status=4,
                              percentDone=.25, sizeWhenDone=2**32, totalSize=2**34, rateDownload=2**20,
                              leftUntilDone=3 * 2**30, eta=120, files=[dict(name='Лето.mkv')])

    def api(self, action, status='ok', post=False, http=200, **values):
        params = dict(action=action, **values)
        if post:
            params.setdefault('csrf', self.csrf)
        query = urlencode(params, doseq=True)
        request = Request(self.url if post else self.url + '?' + query,
                          query.encode() if post else None, headers={'X-Giga-Native': '3'})
        try:
            response = self.client.open(request, timeout=5)
        except HTTPError as e:
            response = e
        with response:
            raw = response.read().decode()
            self.assertEqual(http, response.status, raw[:200])
            self.assertEqual(response.headers.get_content_type(), 'application/json', raw[:120])
            self.assertEqual(response.headers.get('X-Giga-Native'), '3')
            for cookie in response.headers.get_all('Set-Cookie', []):
                self.assertRegex(cookie, r'^giganative(?:_(?:device|pair|login))?=')
                for flag in ['secure', 'httponly', 'samesite=strict', 'path=/giga-family.php']:
                    self.assertIn(flag, cookie.lower().split('; '))
            self.assertIn('no-store', response.headers['Cache-Control'])
            self.assertNotIn('test-only-', raw)
            self.assertNotIn(str(self.root), raw)
            self.assertNotIn('magnet:?', raw)
            result = json.loads(raw)
            self.assertEqual(result['status'], status, result.get('message'))
            if status != 'error':
                self.csrf = result['csrf']
                self.assertTrue(self.csrf)
            return result

    def pair(self):
        self.api('session', 'pair-required')
        code = self.api('family-pair-request', 'pair-required', post=True)['code']
        self.assertRegex(code, r'^\d{6}$')
        self.api('family-pair-claim', 'error', post=True, http=400)
        self.approve(code, android=False, success=False)
        self.approve(code, android=True)
        self.api('family-pair-claim', 'ready', post=True)
        self.api('session', 'ready')

    def approve(self, code, android=False, success=True):
        scope = ', "android"' if android else ''
        script = ('require "giga-device-pairing.php"; '
                  f'$pending = familyPairPending({scope[2:]}); '
                  f'$ok = familyPairApprove($argv[1]{scope}); '
                  'exit($ok === in_array($argv[1],array_column($pending,"code"),true) ? (int)!$ok : 2);')
        result = subprocess.run(['php', '-r', script, code], cwd=self.root / 'web/rutorrent', env=self.env)
        self.assertEqual(result.returncode, 0 if success else 1)

    def cli(self, *args, success=True):
        result = subprocess.run(['php', 'giga-family-access.php', *args], cwd=self.root / 'web/rutorrent',
                                env=self.env, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)
        self.assertEqual(result.returncode == 0, success, result.stderr)
        return result.stdout

    def web(self, post=False, **params):
        query = urlencode(params)
        req = Request(self.url if post else self.url + '?' + query, query.encode() if post else None)
        with self.client.open(req, timeout=5) as response:
            for cookie in response.headers.get_all('Set-Cookie', []):
                self.assertTrue(cookie.startswith('gigafamily'))
            return response.read().decode()

    def web_pair(self):
        csrf = re.search(r'name="csrf" value="([a-f0-9]+)"', self.web())[1]
        html = self.web(post=True, action='family-pair-request', csrf=csrf)
        code = re.search(r'Код устройства <strong>([0-9]{6})</strong>', html)[1]
        self.approve(code, android=True, success=False)
        self.approve(code)
        html = self.web(post=True, action='family-pair-claim', csrf=csrf)
        self.assertIn('cinema-search-clear', html)
        return re.search(r'name="csrf" value="([a-f0-9]+)"', html)[1]

    def record(self, android=True):
        name = 'giganative_device' if android else 'gigafamily_device'
        token = next(c.value for c in self.cookies if c.name == name)
        filename = ('android-' if android else '') + hashlib.sha256(token.encode()).hexdigest()
        return self.root / 'opt/var/lib/giga-family-devices' / filename

    def test_native_gateway(self):
        for version, public in [('2', False), ('4', False), ('3', True), ('2', True)]:
            headers = {'X-Giga-Native': version, 'X-Forwarded-For': '127.0.0.1', 'X-Real-IP': '127.0.0.1'}
            if public:
                headers['X-Fixture-Public'] = '1'
            with self.assertRaises(HTTPError) as raised:
                self.client.open(Request(self.url, headers=headers), timeout=5)
            with raised.exception as response:
                self.assertEqual(response.status, 403)
                self.assertNotIn('Set-Cookie', response.headers)
                self.assertEqual(response.read(), b'')
        self.assertFalse(self.mock.mutations)

    def test_pair_isolation(self):
        self.api('session', 'pair-required')
        code = self.api('family-pair-request', 'pair-required', post=True)['code']
        self.approve(code, android=True)
        headers = {'Cookie': '; '.join(c.name.replace('giganative', 'gigafamily') + '=' + c.value
                                       for c in self.cookies)}
        req = Request(self.url, urlencode(dict(action='family-pair-claim', csrf=self.csrf)).encode(), headers)
        with build_opener(ProxyHandler({})).open(req, timeout=5) as response:
            self.assertIn('family-pair-request', response.read().decode())
            self.assertNotIn('gigafamily_device', str(response.headers))
        self.api('family-pair-claim', 'ready', post=True)

    def test_legacy_session_upgrade(self):
        self.web_pair()
        sid = next(c.value for c in self.cookies if c.name == 'gigafamily')
        session = self.root / 'giga-transmission-sessions' / sid
        data = json.loads(session.read_text())
        data.pop('family_device')
        session.write_text(json.dumps(data))
        self.cookies.clear('127.0.0.1', '/giga-family.php', 'gigafamily_device')
        self.assertIn('cinema-search-clear', self.web())
        self.assertTrue(self.record(android=False).exists())
        self.cookies.clear('127.0.0.1', '/giga-family.php', 'gigafamily')
        self.assertIn('cinema-search-clear', self.web())

    def test_session_isolation(self):
        self.pair()
        self.assertIn('family-pair-request', self.web())
        self.web_pair()
        for source, target in [('giganative', 'gigafamily'), ('gigafamily', 'giganative')]:
            values = [c.name.replace(source, target) + '=' + c.value for c in self.cookies if c.name.startswith(source)]
            headers = {'Cookie': '; '.join(values)}
            if target == 'giganative':
                headers['X-Giga-Native'] = '3'
            with build_opener(ProxyHandler({})).open(Request(self.url, headers=headers), timeout=5) as response:
                if target == 'giganative':
                    self.assertEqual(json.load(response)['status'], 'pair-required')
                else:
                    self.assertIn('family-pair-request', response.read().decode())
        self.api('family-logout', 'pair-required', post=True)
        self.assertIn('cinema-search-clear', self.web())

    def test_renew_expire_revoke(self):
        self.pair()
        self.web_pair()
        path = self.record()
        device_id = hashlib.sha256(path.name.encode()).hexdigest()[:16]
        old = int(time.time()) - 399 * 86400
        os.utime(path, (old, old))
        self.api('session', 'ready')
        self.assertGreater(path.stat().st_mtime, old)
        devices = self.cli('list')
        for cookie in self.cookies:
            self.assertNotIn(cookie.value, devices)
        self.assertNotIn(path.name, devices)
        listed = next(d for d in json.loads(devices) if d['id'] == device_id)
        self.assertEqual(set(listed), {'id', 'type', 'last_seen_utc', 'expired'})
        self.assertEqual((listed['type'], listed['expired']), ('android', False))
        self.cli('revoke', '../', success=False)
        self.cli('revoke', device_id)
        self.cli('revoke', device_id, success=False)
        self.assertFalse(path.exists())
        self.api('downloads', 'pair-required', http=401)
        self.assertIn('cinema-search-clear', self.web())
        self.pair()
        old = int(time.time()) - 401 * 86400
        os.utime(self.record(), (old, old))
        self.api('session', 'pair-required')
        self.assertIn('cinema-search-clear', self.web())

    def test_legacy_record_migration(self):
        self.web_pair()
        path = self.record(android=False)
        self.assertEqual(path.stat().st_size, 0)
        old = int(time.time()) - 401 * 86400
        os.utime(path, (old, old))
        self.cookies.clear('127.0.0.1', '/giga-family.php', 'gigafamily')
        self.assertIn('cinema-search-clear', self.web())
        self.assertGreater(path.stat().st_mtime, old)
        start = path.parent / '.web-ttl-start'
        original = start.stat()
        try:
            os.utime(start, (old, old))
            os.utime(path, (old, old))
            self.assertIn('family-pair-request', self.web())
        finally:
            os.utime(start, (original.st_atime, original.st_mtime))

    def test_device_access(self):
        self.api('downloads', 'pair-required', http=401)
        self.api('family-pair-request', 'error', post=True, http=400, csrf='bad')
        self.api('catalog-download', 'pair-required', post=True, http=401, **MOVIE_ARGS)
        self.pair()
        self.cookies.clear('127.0.0.1', '/giga-family.php', 'giganative')
        self.api('session', 'ready')
        stale = list(self.cookies)
        self.api('family-logout', 'pair-required', post=True)
        self.api('files', 'pair-required', http=401)
        for cookie in stale:
            self.cookies.set_cookie(cookie)
        self.api('downloads', 'pair-required', http=401)
        self.assertFalse(self.mock.mutations)

    def test_api_boundary(self):
        self.pair()
        self.api('connect', 'error', post=True, http=400)
        self.api('catalog-download', 'error', http=400, **MOVIE_ARGS)
        self.api('confirm-removal', 'error', http=400, ticket='no')
        self.api('details', 'error', http=400, media_type='tv', media_id='../')
        self.api('catalog-download', 'error', post=True, http=400, **dict(MOVIE_ARGS, target='b' * 40))
        with self.assertRaises(HTTPError) as raised:
            self.client.open(Request(self.url, method='DELETE', headers={'X-Giga-Native': '3'}), timeout=5)
        with raised.exception as response:
            self.assertEqual(response.status, 405)
            self.assertEqual(json.load(response)['status'], 'error')
        self.assertFalse(self.mock.mutations)

    def test_search_sort_confirmation(self):
        self.pair()
        items = self.api('search', q='Лето')['items']
        self.assertEqual([x['title'] for x in items], ['Лето', 'Сезоны'])
        self.assertTrue(items[0]['poster'].endswith('/test.jpg'))
        self.assertTrue(items[0]['rating'])
        for sort, descending in [('seeds', SERIES), ('quality', MOVIE), ('size', MOVIE)]:
            for direction in ['asc', 'desc']:
                data = self.api('details', media_type='movie', media_id='21', sort=sort, dir=direction)
                self.assertEqual(data['releases'][0 if direction == 'desc' else 1]['id'], descending)
        self.api('catalog-download', 'error', post=True, http=400, csrf='wrong', **MOVIE_ARGS)
        self.assertFalse(self.mock.mutations)
        self.api('catalog-download', 'queued', post=True, **MOVIE_ARGS)
        method, args = self.mock.mutations[0]
        self.assertEqual((method, args['download-dir']), ('torrent-add', str(self.media)))
        self.assertTrue(args['filename'].startswith('magnet:?xt=urn:btih:' + MOVIE))
        self.mock.add_result = 'torrent-duplicate'
        self.api('catalog-download', 'already-added', post=True, **MOVIE_ARGS)

    def test_series_choice(self):
        self.pair()
        data = self.api('catalog-download', 'select-files', post=True, **TV_ARGS)
        self.assertEqual([f['index'] for f in data['files']], [0, 2])
        select = {'preview': data['preview'], 'pick': data['pick']}
        self.api('download-files', 'error', post=True, http=400, **select, **{'files[]': [1]})
        self.assertFalse(self.mock.mutations)
        self.api('download-files', 'queued', post=True, **select, **{'files[]': [2]})
        self.assertEqual(self.mock.mutations[0][1]['files-wanted'], [2])
        self.assertEqual(self.mock.mutations[0][1]['files-unwanted'], [0, 1])
        self.api('download-files', 'error', post=True, http=400, **select, **{'files[]': [2]})
        whole = dict(TV_ARGS, target=MOVIE)
        self.api('catalog-download', 'confirm-whole', post=True, **whole)
        self.assertEqual(len(self.mock.mutations), 1)
        self.api('catalog-download-whole', 'queued', post=True, **whole)
        self.assertEqual(len(self.mock.mutations), 2)

    def test_safe_removal(self):
        self.pair()
        card = self.api('downloads')['torrents'][0]
        self.assertEqual((card['active'], card['percent'], card['left'], card['eta']), (True, '25%', '3,0 ГБ', '≈ 2 мин'))
        args = dict(kind='torrent-data', target=card['id'])
        ticket = self.api('prepare-removal', 'confirm-removal', post=True, **args)['ticket']
        self.mock.settings = {'incomplete-dir-enabled': True, 'incomplete-dir': str(self.root)}
        self.api('confirm-removal', 'error', post=True, http=400, ticket=ticket)
        self.mock.settings = {}
        self.assertFalse(self.mock.mutations)
        ticket = self.api('prepare-removal', 'confirm-removal', post=True, **args)['ticket']
        self.api('confirm-removal', 'error', post=True, http=400, csrf='bad', ticket=ticket)
        self.assertFalse(self.mock.mutations)
        self.api('confirm-removal', 'removed', post=True, ticket=ticket)
        self.api('confirm-removal', 'error', post=True, http=400, ticket=ticket)
        self.assertEqual(self.mock.mutations, [('torrent-remove', {'ids': [MOVIE], 'delete-local-data': True})])

    def test_external_torrent_detach_only(self):
        self.pair()
        self.mock.task.update(downloadDir=str(self.root), percentDone=1, status=6)
        card = self.api('downloads')['torrents'][0]
        self.assertFalse(card['canDelete'])
        self.assertFalse(card['active'])
        self.api('prepare-removal', 'error', post=True, http=400, kind='torrent-data', target=card['id'])
        ticket = self.api('prepare-removal', 'confirm-removal', post=True, kind='torrent', target=card['id'])['ticket']
        self.assertFalse(self.mock.mutations)
        self.api('confirm-removal', 'removed', post=True, ticket=ticket)
        self.assertEqual(self.mock.mutations, [('torrent-remove', {'ids': [MOVIE], 'delete-local-data': False})])

    def test_files(self):
        self.pair()
        movie = self.media / 'Фильм.mkv'
        movie.write_bytes(b'fixture')
        (self.media / 'Лето.mkv').touch()
        (self.media / 'hidden.mkv.part').touch()
        (self.media / 'link.mkv').symlink_to(movie)
        self.assertEqual({f['name'] for f in self.api('files')['files']}, {movie.name, 'Лето.mkv'})
        for name in ['../Фильм.mkv', 'Лето.mkv', 'link.mkv', 'hidden.mkv.part']:
            self.api('prepare-removal', 'error', post=True, http=400, kind='file', target=name)
        ticket = self.api('prepare-removal', 'confirm-removal', post=True, kind='file', target=movie.name)['ticket']
        movie.write_bytes(b'changed size')
        self.api('confirm-removal', 'error', post=True, http=400, ticket=ticket)
        self.assertTrue(movie.exists())
        ticket = self.api('prepare-removal', 'confirm-removal', post=True, kind='file', target=movie.name)['ticket']
        self.api('confirm-removal', 'removed', post=True, ticket=ticket)
        self.assertFalse(movie.exists())
        self.assertFalse(self.mock.mutations)

    def test_legacy_web(self):
        web = self.web
        self.assertIn('family-pair-request', web())
        web_csrf = self.web_pair()
        self.pair()
        self.assertIn('cinema-search-clear', web(q='Лето'))
        self.assertIn('data-cinema-detail', web(media_type='movie', media_id=21))
        self.assertIn('Удалить загрузку', web(section='downloads'))
        self.assertIn('data-active-download', web(section='downloads', fragment='1'))
        stats = json.loads(web(section='downloads', fragment='stats'))
        self.assertEqual(stats['torrents'], self.api('downloads')['torrents'])
        self.assertFalse(self.mock.mutations)
        req = Request(self.url, urlencode(dict(action='catalog-download', csrf=web_csrf, **MOVIE_ARGS)).encode(),
                      headers={'X-Giga-Catalog-Sheet': '1'})
        with self.client.open(req, timeout=5) as response:
            self.assertEqual(json.load(response), {'status': 'queued'})
        self.assertEqual(len(self.mock.mutations), 1)


if __name__ == '__main__':
    unittest.main(verbosity=2)
