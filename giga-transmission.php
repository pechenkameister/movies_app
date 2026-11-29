<?php
declare(strict_types=1);

const GIGA_FAMILY_URL = '/giga-family.php';
const GIGA_ICON = '/giga-family-icon.png';
define('GIGA_URL', defined('GIGA_FAMILY_ENTRY') ? GIGA_FAMILY_URL : '/rutorrent/giga-transmission.php');
const LF_HOME = 'https://www.lostfilm.tv';
const GIGA_DOWNLOADS = '/opt/Incoming';
const GIGA_MOVIES = '/opt/Movies/download';
const LF_BYTE_LIMIT = 2097152;
const GIGA_STATE = '/tmp/giga-transmission-sessions';
const GIGA_SESSION_TTL = 30 * 86400;
const GIGA_MEDIA_USERS = '/opt/etc/lighttpd/rutorrent_passwd';
const TR_RPC_URL = 'http://127.0.0.1:8090/transmission/rpc';

final class LostFilmLoginRequired extends RuntimeException {}
final class TransmissionLoginRequired extends RuntimeException {}
final class FamilyLoginRequired extends RuntimeException {}

function h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function field(array $fields, string $key): string
{
    return is_string($fields[$key] ?? null) ? trim($fields[$key]) : '';
}

function gigaCookie(string $name, string $value, int $expires): void
{
    setcookie($name, $value, [
        'expires' => $expires,
        'path' => GIGA_URL,
        'secure' => !in_array(strtolower($_SERVER['HTTPS'] ?? ''), ['', 'off', '0'], true),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

function gigaSessionCookie(): string
{
    return GIGA_URL === GIGA_FAMILY_URL ? 'gigafamily' : 'gigatransmission';
}

function currentGigaSessionId(): string
{
    $id = field($_COOKIE, gigaSessionCookie());
    return preg_match('/^[a-f0-9]{48}$/D', $id) === 1 &&
        (int) @filemtime(GIGA_STATE . '/' . $id) >= time() - GIGA_SESSION_TTL
        ? $id : '';
}

function startGigaSession(string $id, bool $refreshCookie = true): void
{
    global $gigaSession;
    if ((!is_dir(GIGA_STATE) && !@mkdir(GIGA_STATE, 0700) && !is_dir(GIGA_STATE)) || is_link(GIGA_STATE)) {
        throw new RuntimeException('Роутер не смог открыть хранилище сеансов.');
    }
    if ($id === '') {
        $id = bin2hex(random_bytes(24));
    }
    $file = @fopen(GIGA_STATE . '/' . $id, 'c+b');
    if ($file === false || !flock($file, LOCK_EX)) {
        throw new RuntimeException('Роутер не смог открыть сеанс.');
    }
    if ($refreshCookie) {
        gigaCookie(gigaSessionCookie(), $id, time() + GIGA_SESSION_TTL);
    }
    $gigaSession = json_decode(stream_get_contents($file, 131072) ?: '{}', true) ?: [];
    $gigaSession['csrf'] ??= bin2hex(random_bytes(24));
    register_shutdown_function(static function () use ($file, &$gigaSession): void {
        $encoded = json_encode($gigaSession, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded !== false) {
            rewind($file);
            if (ftruncate($file, 0)) {
                fwrite($file, $encoded);
            }
        }
        fclose($file);
    });
}

function familyLoginToken(): string
{
    $token = field($_COOKIE, 'gigafamily_login');
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1) {
        $token = bin2hex(random_bytes(24));
        gigaCookie('gigafamily_login', $token, time() + 600);
    }
    return $token;
}

function checkFamilyLogin(): void
{
    $token = field($_COOKIE, 'gigafamily_login');
    if (preg_match('/^[a-f0-9]{48}$/D', $token) !== 1 || !hash_equals($token, field($_POST, 'csrf'))) {
        throw new RuntimeException('Форма входа устарела. Попробуйте ещё раз.');
    }
    $user = field($_POST, 'user');
    $password = $_POST['password'] ?? '';
    if ($user === 'media' && is_string($password) && $password !== '' && strlen($password) <= 512) {
        $file = @fopen(GIGA_MEDIA_USERS, 'rb');
        if ($file === false) {
            throw new RuntimeException('На роутере не удалось открыть настройки входа.');
        }
        try {
            while (($line = fgets($file, 2048)) !== false) {
                [$name, $expected] = array_pad(explode(':', rtrim($line, "\r\n"), 2), 2, '');
                if ($name === $user && hash_equals($expected, $password)) {
                    return;
                }
            }
        } finally {
            fclose($file);
        }
    }
    throw new RuntimeException('Проверьте имя пользователя media и пароль.');
}

function lostFilmUrl(string $target): string
{
    $url = str_starts_with($target, '/') && !str_starts_with($target, '//') ? LF_HOME . $target : $target;
    $parts = parse_url($url);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' ||
        !in_array($parts['host'] ?? '', ['www.lostfilm.tv', 'lostfilm.tv'], true) ||
        isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
        throw new RuntimeException('LostFilm вернул неожиданный адрес.');
    }
    return LF_HOME . ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
}

function lostFilmTorrentUrl(string $url): bool
{
    $parts = parse_url($url);
    return is_array($parts) && ($parts['scheme'] ?? '') === 'https' &&
        ($parts['host'] ?? '') === 'n.tracktor.site' && ($parts['path'] ?? '') === '/td.php' &&
        !isset($parts['port']) && !isset($parts['user']) && !isset($parts['pass']) &&
        preg_match('/(?:^|&)s=[^&]+/', $parts['query'] ?? '') === 1;
}

function lfRequest(string $url, ?array $form = null, string $referer = '/', bool $torrent = false): array
{
    global $gigaSession;
    if ($torrent ? !lostFilmTorrentUrl($url) : lostFilmUrl($url) !== $url) {
        throw new RuntimeException('Адрес загрузки LostFilm изменился.');
    }

    $handle = curl_init($url);
    $body = '';
    $location = '';
    curl_setopt_array($handle, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; Giga Films)',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
            if (strncasecmp($line, 'Location:', 9) === 0) {
                $location = trim(substr($line, 9));
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $piece) use (&$body): int {
            if (strlen($body) + strlen($piece) > LF_BYTE_LIMIT) {
                return 0;
            }
            $body .= $piece;
            return strlen($piece);
        },
    ]);
    if (!$torrent) {
        curl_setopt($handle, CURLOPT_COOKIEFILE, '');
        foreach ($gigaSession['lf_cookies'] ?? [] as $cookie) {
            curl_setopt($handle, CURLOPT_COOKIELIST, $cookie);
        }
        curl_setopt($handle, CURLOPT_REFERER, LF_HOME . $referer);
    }
    if ($form !== null) {
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($form),
            CURLOPT_HTTPHEADER => ['X-Requested-With: XMLHttpRequest', 'Origin: ' . LF_HOME],
        ]);
    }
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    if (!$torrent) {
        $gigaSession['lf_cookies'] = curl_getinfo($handle, CURLINFO_COOKIELIST) ?: [];
    }
    curl_close($handle);
    if ($ok === false || $status >= 400 || $status < 200) {
        throw new RuntimeException($status === 403
            ? 'LostFilm отклонил запрос с роутера. Попробуйте позже.'
            : 'Роутер не получил ответ от LostFilm. Попробуйте ещё раз.');
    }
    return [$body, $location];
}

function lfPage(string $path): DOMXPath
{
    [$html] = lfRequest(lostFilmUrl($path));
    return lfHtml($html);
}

function lfHtml(string $html): DOMXPath
{
    $doc = new DOMDocument();
    if ($html !== '') {
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    }
    return new DOMXPath($doc);
}

function lfLogin(string $email, string $password, string $captcha): void
{
    global $gigaSession;
    if (strlen($email) > 254 || preg_match('/\A[^\s@]+@[^\s@]+\z/u', $email) !== 1 ||
        $password === '' || strlen($password) > 512) {
        throw new RuntimeException('Укажите e-mail и пароль LostFilm.');
    }
    $form = ['act' => 'users', 'type' => 'login', 'mail' => $email, 'pass' => $password, 'rem' => '1'];
    if ($captcha !== '') {
        $form += ['need_captcha' => '1', 'captcha' => substr($captcha, 0, 32)];
    }
    [$json] = lfRequest(LF_HOME . '/ajaxik.php', $form, '/login');
    $result = json_decode($json, true);
    if (($result['success'] ?? false) !== true) {
        $code = (int) ($result['error'] ?? 0);
        throw new RuntimeException($code === 3
            ? 'LostFilm не принял e-mail или пароль.'
            : 'LostFilm не принял вход. Проверьте код с картинки и повторите.');
    }
    $gigaSession['csrf'] = bin2hex(random_bytes(24));
    $gigaSession['lf_login'] = true;
}

function lfCaptcha(): string
{
    $page = lfPage('/login');
    $image = $page->query('//img[@id="captcha_pictcha"]')->item(0);
    if (!$image instanceof DOMElement) {
        return '';
    }
    $src = $image->getAttribute('src');
    [$imageBytes] = lfRequest(lostFilmUrl($src), null, '/login');
    $type = match (true) {
        str_starts_with($imageBytes, "\x89PNG") => 'image/png',
        str_starts_with($imageBytes, "\xff\xd8") => 'image/jpeg',
        str_starts_with($imageBytes, 'GIF8') => 'image/gif',
        default => '',
    };
    return $type === '' ? '' : 'data:' . $type . ';base64,' . base64_encode($imageBytes);
}

function lfTitlePath(string $path): bool
{
    return preg_match('~^/(movies|series)/[A-Za-z0-9_.-]+/?$~D', $path) === 1 &&
        !in_array(basename($path), ['.', '..'], true);
}

function lfTitleDetails(string $path): array
{
    $page = lfPage($path);
    $title = trim($page->evaluate('string((//h1[contains(concat(" ",normalize-space(@class)," ")," title-ru ")])[1])'));
    $body = $page->query('(//*[contains(concat(" ",normalize-space(@class)," ")," description ") and h2[normalize-space(.)="Описание"]]'
        . '/*[contains(concat(" ",normalize-space(@class)," ")," body ")]'
        . '/*[contains(concat(" ",normalize-space(@class)," ")," body ")])[1]')->item(0);
    $text = '';
    if ($body !== null) {
        $plot = $page->query('./strong[normalize-space(.)="Сюжет"]', $body)->item(0);
        $parts = ['', ''];
        $index = 0;
        foreach ($body->childNodes as $node) {
            if ($plot !== null && $node->isSameNode($plot)) {
                $index = 1;
            } else {
                $parts[$index] .= $node->nodeName === 'br' ? ' ' : $node->textContent;
            }
        }
        $preferred = str_starts_with($path, '/movies/') ? 1 : 0;
        $text = trim($parts[$preferred]) !== '' ? $parts[$preferred] : $parts[1 - $preferred];
    }
    if (trim($text) === '') {
        $text = $page->evaluate('string((//meta[@property="og:description"])[1]/@content)');
    }
    $text = trim(preg_replace('/[\s\x{00a0}]+/u', ' ', $text) ?? '');
    return [$title, mb_strimwidth($text, 0, 2600, '…', 'UTF-8')];
}

function lfSearch(string $query): array
{
    try {
        $page = lfPage('/search/?q=' . rawurlencode($query));
        $hits = [];
        foreach ($page->query('//div[@class="row-search"]') as $row) {
            $link = $page->query('./a[@href]', $row)->item(0);
            if (!$link instanceof DOMElement || !lfTitlePath($link->getAttribute('href'))) {
                continue;
            }
            $title = trim($page->evaluate('string(.//*[@class="name-ru"])', $link));
            if ($title === '') {
                continue;
            }
            $metadata = $page->query('.//*[@class="details-pane"]', $link)->item(0);
            $year = $genres = '';
            if ($metadata instanceof DOMElement) {
                $details = trim($metadata->textContent);
                if (preg_match('/Год выхода\s*:\s*(\d{4})/u', $details, $match)) {
                    $year = $match[1];
                }
                if (preg_match('/Жанр\s*:\s*([^\r\n]+)/u', $details, $match)) {
                    $genres = rtrim(trim($match[1]), '.');
                }
            }
            $image = $page->query('.//img[@class="thumb"]', $link)->item(0);
            $imagePath = $image instanceof DOMElement ? $image->getAttribute('src') : '';
            $imageUrl = preg_match('~^/Static/Images/\d+/Posters/[a-z0-9_-]+\.(?:jpg|png|webp)$~iD', $imagePath)
                ? LF_HOME . $imagePath : '';
            $rating = trim($page->evaluate('string(./*[@class="mark-green-box"])', $row));
            $hits[] = [
                $title,
                trim($page->evaluate('string(.//*[@class="name-en"])', $link)),
                $link->getAttribute('href'),
                $imageUrl,
                implode(' · ', array_filter([$year, $genres])),
                preg_match('/^(?:[1-9](?:[.,]\d)?|10)$/D', $rating) ? $rating : '',
            ];
            if (count($hits) === 25) {
                break;
            }
        }
        if ($hits !== []) {
            return $hits;
        }
    } catch (RuntimeException) {
        // The quick search can still return titles if the full page is unavailable.
    }
    return lfQuickSearch($query);
}

function lfQuickSearch(string $query): array
{
    [$json] = lfRequest(LF_HOME . '/ajaxik.php', ['act' => 'common', 'type' => 'search', 'val' => $query]);
    $result = json_decode($json, true);
    if (!is_array($result)) {
        throw new RuntimeException('LostFilm вернул неожиданный ответ на поиск.');
    }
    $hits = [];
    foreach (array_slice($result['data']['series'] ?? [], 0, 25) as $item) {
        if (!is_array($item)) {
            continue;
        }
        $path = field($item, 'link');
        $title = field($item, 'title');
        if ($title !== '' && lfTitlePath($path)) {
            $hits[] = [$title, field($item, 'title_orig'), $path, '', '', ''];
        }
    }
    return $hits;
}

function lfPlayId(string $handler): string
{
    return preg_match("/PlayEpisode\\(\\s*['\"]?(\\d{7,14})['\"]?\\s*\\)/", $handler, $matches)
        ? $matches[1] : '';
}

function lfEpisodes(string $path): array
{
    $page = lfPage(rtrim($path, '/') . '/seasons');
    $episodes = [];
    foreach ($page->query('//tr//*[contains(@onclick,"PlayEpisode")]') as $button) {
        if (!$button instanceof DOMElement) {
            continue;
        }
        $id = lfPlayId($button->getAttribute('onclick'));
        if ($id === '' || isset($episodes[$id])) {
            continue;
        }
        $season = (int) substr($id, -6, 3);
        $episode = (int) substr($id, -3);
        $name = trim($page->evaluate('string(ancestor::tr[1]/td[contains(concat(" ", normalize-space(@class), " "), " gamma ")])', $button));
        $episodes[$id] = [sprintf('Сезон %d · серия %d', $season, $episode), $name];
    }
    return array_slice($episodes, 0, 120, true);
}

function lfFilmId(string $path): string
{
    $node = lfPage($path)->query('//*[contains(@onclick,"PlayEpisode")]')->item(0);
    $id = $node instanceof DOMElement ? lfPlayId($node->getAttribute('onclick')) : '';
    if ($id === '') {
        throw new RuntimeException('У фильма пока нет доступной раздачи.');
    }
    return $id;
}

function lfReleases(string $id): array
{
    [$html, $target] = lfRequest(LF_HOME . '/v_search.php?a=' . $id);
    $page = lfHtml($html);
    if ($target === '') {
        $meta = $page->query('//meta[translate(@http-equiv,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="refresh"]')->item(0);
        if ($meta instanceof DOMElement && preg_match('/\burl\s*=\s*(.+)$/i', $meta->getAttribute('content'), $match)) {
            $target = trim($match[1], " \t\r\n\"'");
        }
    }
    if (stripos($html, 'log in first') !== false || str_contains($target, '/login') ||
        $page->query('//img[@id="captcha_pictcha"]')->length > 0) {
        throw new LostFilmLoginRequired();
    }
    if ($target !== '') {
        $url = lostFilmUrl($target);
        if (!str_starts_with((string) parse_url($url, PHP_URL_PATH), '/V/')) {
            throw new RuntimeException('LostFilm вернул неизвестную страницу выбора качества.');
        }
        [$html] = lfRequest($url);
        $page = lfHtml($html);
    }
    $variants = [];
    foreach ($page->query('//*[contains(concat(" ", normalize-space(@class), " "), " inner-box--item ")]') as $tile) {
        $quality = trim($page->evaluate('string(.//*[contains(@class,"inner-box--label")])', $tile));
        $description = [];
        foreach ($page->query('.//*[contains(@class,"inner-box--desc")]//text()', $tile) as $part) {
            $value = trim($part->textContent);
            if ($value !== '') {
                $description[] = $value;
            }
        }
        foreach ($page->query('.//a[@href]', $tile) as $link) {
            $url = $link->getAttribute('href');
            if (lostFilmTorrentUrl($url)) {
                $variants[] = [
                    'quality' => $quality,
                    'title' => trim($link->textContent),
                    'description' => implode(' ', $description),
                    'url' => $url,
                ];
                break;
            }
        }
    }
    if ($variants === []) {
        throw new RuntimeException('LostFilm не показал ни одного доступного варианта скачивания.');
    }
    return $variants;
}

function lfTorrent(string $url): string
{
    [$torrent] = lfRequest($url, null, '/', true);
    if ($torrent === '' || $torrent[0] !== 'd' || !str_ends_with($torrent, 'e')) {
        throw new RuntimeException('LostFilm не вернул файл раздачи. Попробуйте заново.');
    }
    return $torrent;
}

function readTorrentValue(string $bytes, int &$offset, int &$budget, int $depth = 0): mixed
{
    if (--$budget < 0 || $depth > 24 || !isset($bytes[$offset])) {
        throw new RuntimeException('Список файлов в раздаче не удалось прочитать.');
    }
    $marker = $bytes[$offset];
    if ($marker === 'l' || $marker === 'd') {
        $offset++;
        $value = [];
        while (($bytes[$offset] ?? '') !== 'e') {
            if ($marker === 'l') {
                $value[] = readTorrentValue($bytes, $offset, $budget, $depth + 1);
                continue;
            }
            $key = readTorrentValue($bytes, $offset, $budget, $depth + 1);
            if (!is_string($key) || array_key_exists($key, $value)) {
                throw new RuntimeException('Список файлов в раздаче повреждён.');
            }
            $value[$key] = readTorrentValue($bytes, $offset, $budget, $depth + 1);
        }
        $offset++;
        return $value;
    }
    if ($marker === 'i' && preg_match('/\Gi(-?(?:0|[1-9][0-9]{0,18}))e/', $bytes, $match, 0, $offset)) {
        $offset += strlen($match[0]);
        return (int) $match[1];
    }
    if (preg_match('/\G(0|[1-9][0-9]{0,6}):/', $bytes, $match, 0, $offset)) {
        $offset += strlen($match[0]);
        $length = (int) $match[1];
        if ($length <= strlen($bytes) - $offset) {
            $value = substr($bytes, $offset, $length);
            $offset += $length;
            return $value;
        }
    }
    throw new RuntimeException('Список файлов в раздаче повреждён.');
}

function torrentFileList(string $bytes): array
{
    $offset = 0;
    $budget = 16000;
    $meta = readTorrentValue($bytes, $offset, $budget);
    $info = $meta['info'] ?? null;
    if ($offset !== strlen($bytes) || !is_array($info)) {
        throw new RuntimeException('Раздача не содержит списка файлов.');
    }
    $files = $info['files'] ?? null;
    if ($files === null && is_int($info['length'] ?? null)) {
        $files = [['length' => $info['length'], 'path' => [$info['name.utf-8'] ?? $info['name'] ?? '']]];
    }
    if (!is_array($files) || !array_is_list($files) || $files === [] || count($files) > 1000) {
        throw new RuntimeException('Раздача использует неподдерживаемый список файлов.');
    }
    $result = [];
    foreach ($files as $file) {
        $path = $file['path.utf-8'] ?? $file['path'] ?? null;
        $size = $file['length'] ?? null;
        if (!is_array($path) || !array_is_list($path) || $path === [] ||
            array_filter($path, 'is_string') !== $path || !is_int($size) || $size < 0) {
            throw new RuntimeException('Раздача содержит некорректный файл.');
        }
        $result[] = [implode('/', $path), $size];
    }
    return $result;
}

function torrentEpisodeChoices(array $files): array
{
    return array_filter($files, static fn (array $file): bool =>
        preg_match('/\.(?:avi|m4v|mkv|mov|mp4|mpg|mpeg|m2ts|ts|webm|wmv)$/iD', $file[0]) === 1);
}

function seasonRelease(string $title): bool
{
    return preg_match('/\b(?:[0-9]+\s+сезон|сезон\s+[0-9]+)\b/ui', $title) === 1 &&
        preg_match('/\b(?:сери[яию]|эпизод|s\d+[ ._-]*e\d+)\b/ui', $title) !== 1;
}

function prepareTorrentPreview(array $picker, array $choice, string $bytes, array $files, int $fileCount): array
{
    if (count($files) > 300) {
        throw new RuntimeException('В раздаче слишком много файлов для выбора на этой странице.');
    }
    $season = (int) substr($picker['target'], -6, 3);
    $episode = (int) substr($picker['target'], -3);
    $pattern = sprintf('/(?<![a-z0-9])(?:s0*%d[ ._-]*e0*%d|0*%dx0*%d)(?!\d)/i', $season, $episode, $season, $episode);
    $matches = array_keys(array_filter($files, static fn (array $file): bool =>
        preg_match($pattern, basename($file[0])) === 1));
    $visible = array_map(static fn (array $file): array =>
        [mb_strcut(mb_scrub($file[0], 'UTF-8'), 0, 220, 'UTF-8'), $file[1]], $files);
    $preview = [
        'nonce' => bin2hex(random_bytes(16)),
        'sha' => hash('sha256', $bytes),
        'quality' => $choice['quality'],
        'title' => mb_strcut($choice['title'], 0, 240, 'UTF-8'),
        'files' => $visible,
        'file_count' => $fileCount,
        'selected' => count($matches) === 1 ? $matches : [],
    ];
    foreach (glob(GIGA_STATE . '/release-*', GLOB_NOSORT) ?: [] as $path) {
        if ((int) @filemtime($path) < time() - 900) {
            @unlink($path);
        }
    }
    if (@file_put_contents(GIGA_STATE . '/release-' . $picker['ticket'], $bytes, LOCK_EX) !== strlen($bytes)) {
        throw new RuntimeException('Роутер не смог сохранить список файлов раздачи.');
    }
    return $preview;
}

function requestedTorrentFiles(array $files): array
{
    if (field($_POST, 'selection') === 'all') {
        return array_keys($files);
    }
    $submitted = $_POST['files'] ?? [];
    $selected = [];
    if (is_array($submitted)) {
        foreach ($submitted as $index) {
            if (!is_string($index) || !array_key_exists($index, $files)) {
                throw new RuntimeException('Список файлов изменился. Выберите эпизоды ещё раз.');
            }
            $selected[(int) $index] = true;
        }
    }
    if ($selected === []) {
        throw new RuntimeException('Отметьте хотя бы один эпизод.');
    }
    return array_keys($selected);
}

function clearTorrentPreview(?array $picker): void
{
    if (isset($picker['preview'])) {
        @unlink(GIGA_STATE . '/release-' . $picker['ticket']);
    }
}

function releasePicker(string $ticket): ?array
{
    global $gigaSession;
    $picker = $gigaSession['release_picker'] ?? null;
    if ($picker !== null && $picker['expires'] < time()) {
        clearTorrentPreview($picker);
        unset($gigaSession['release_picker']);
        return null;
    }
    return $picker !== null && hash_equals($picker['ticket'], $ticket) ? $picker : null;
}

function searchUrl(string $query, string $series = '', string $detail = ''): string
{
    $params = array_filter(['q' => $query, 'series' => $series, 'detail' => $detail],
        static fn (string $value): bool => $value !== '');
    return GIGA_URL . ($params === [] ? '' : '?' . http_build_query($params));
}

function transmissionRpc(string $method, array $arguments = []): array
{
    global $gigaSession;
    [$user, $password] = $gigaSession['transmission'] ?? ['', ''];
    if ($user === '' || $password === '') {
        throw new TransmissionLoginRequired('Войдите в Transmission под учётной записью Netcraze.');
    }
    $payload = json_encode(['method' => $method, 'arguments' => (object) $arguments], JSON_THROW_ON_ERROR);
    $sessionId = $gigaSession['transmission_id'] ?? '';
    for ($attempt = 0; $attempt < 2; $attempt++) {
        $nextSessionId = '';
        $content = '';
        $headers = ['Content-Type: application/json'];
        if ($sessionId !== '') {
            $headers[] = 'X-Transmission-Session-Id: ' . $sessionId;
        }
        $handle = curl_init(TR_RPC_URL);
        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $user . ':' . $password,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$nextSessionId): int {
                if (preg_match('/^X-Transmission-Session-Id:[ \t]*([a-zA-Z0-9_-]{1,128})\s*$/iD', $line, $matches)) {
                    $nextSessionId = $matches[1];
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $piece) use (&$content): int {
                if (strlen($content) + strlen($piece) > 2097152) {
                    return 0;
                }
                $content .= $piece;
                return strlen($piece);
            },
        ]);
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
        curl_close($handle);
        if ($status === 401 || $status === 403) {
            unset($gigaSession['transmission'], $gigaSession['transmission_id']);
            throw new TransmissionLoginRequired('Transmission не принял вход. Проверьте пароль и право «BitTorrent-клиент» в Netcraze.');
        }
        if ($status === 409 && $nextSessionId !== '') {
            $sessionId = $nextSessionId;
            $gigaSession['transmission_id'] = $sessionId;
            continue;
        }
        if ($ok === false || $status !== 200) {
            throw new RuntimeException('Штатный Transmission не ответил на запрос. Проверьте, что он включён в «Приложениях» Netcraze.');
        }
        $reply = json_decode($content, true);
        if (!is_array($reply) || ($reply['result'] ?? '') !== 'success') {
            throw new RuntimeException('Transmission отклонил команду. Проверьте настройки или наличие раздачи.');
        }
        return $reply['arguments'] ?? [];
    }
    throw new RuntimeException('Не удалось открыть сеанс управления Transmission.');
}

function transmissionConnect(string $user, string $password, bool $moveIncomplete): void
{
    global $gigaSession;
    if ($user === '' || strlen($user) > 128 || str_contains($user, ':') ||
        $password === '' || strlen($password) > 512 ||
        preg_match('/[\x00-\x1f\x7f]/', $user . $password)) {
        throw new RuntimeException('Укажите имя и пароль пользователя Netcraze.');
    }
    $gigaSession['transmission'] = [$user, $password];
    unset($gigaSession['transmission_id']);
    try {
        $settings = transmissionRpc('session-get');
        if ($moveIncomplete) {
            $incoming = realpath(GIGA_DOWNLOADS);
            if ($incoming === false || !is_dir($incoming)) {
                throw new RuntimeException('На USB-диске не найдена папка Incoming.');
            }
            $previous = (string) ($settings['incomplete-dir'] ?? '');
            if (empty($settings['incomplete-dir-enabled']) || realpath($previous) !== $incoming) {
                transmissionRpc('session-set', ['incomplete-dir' => $incoming, 'incomplete-dir-enabled' => true]);
            }
        }
    } catch (Throwable $exception) {
        unset($gigaSession['transmission'], $gigaSession['transmission_id']);
        throw $exception;
    }
}

function queueOnGiga(string $bytes, array $selected = [], int $fileCount = 0): bool
{
    $movies = realpath(GIGA_MOVIES);
    if ($movies === false || !is_dir($movies)) {
        throw new RuntimeException('На USB-диске не найдена папка Movies/download.');
    }
    $arguments = [
        'metainfo' => base64_encode($bytes),
        'download-dir' => $movies,
        'paused' => false,
    ];
    if ($selected !== []) {
        $arguments['files-wanted'] = $selected;
        $unwanted = array_values(array_diff(range(0, $fileCount - 1), $selected));
        if ($unwanted !== []) {
            $arguments['files-unwanted'] = $unwanted;
        }
    }
    $added = transmissionRpc('torrent-add', $arguments);
    if (isset($added['torrent-duplicate'])) {
        return $selected !== [] && extendTorrentSelection(
            torrentHash((string) ($added['torrent-duplicate']['hashString'] ?? '')), $selected, $fileCount
        );
    }
    if (empty($added['torrent-added']['hashString'])) {
        throw new RuntimeException('Transmission не подтвердил добавление раздачи.');
    }
    return true;
}

function extendTorrentSelection(string $hash, array $selected, int $fileCount): bool
{
    $selector = ['ids' => [$hash]];
    $result = transmissionRpc('torrent-get', $selector + ['fields' => ['downloadDir', 'files', 'wanted']]);
    $torrent = $result['torrents'][0] ?? [];
    $files = $torrent['files'] ?? [];
    $wanted = $torrent['wanted'] ?? [];
    if (count($files) !== $fileCount || count($wanted) !== $fileCount) {
        throw new RuntimeException('Transmission вернул другой список файлов. Откройте уже добавленную раздачу в Transmission.');
    }
    if (!inDirectory((string) ($torrent['downloadDir'] ?? ''), GIGA_MOVIES)) {
        throw new RuntimeException('Эта раздача уже сохранена в другой папке Transmission.');
    }
    $additional = [];
    $incomplete = false;
    foreach ($selected as $index) {
        if (!$wanted[$index]) {
            $additional[] = $index;
        }
        if ($files[$index]['bytesCompleted'] < $files[$index]['length']) {
            $incomplete = true;
        }
    }
    if ($additional !== []) {
        transmissionRpc('torrent-set', $selector + ['files-wanted' => $additional]);
    }
    if ($incomplete) {
        transmissionRpc('torrent-start', $selector);
    }
    return $additional !== [] || $incomplete;
}

function torrentHash(string $hash): string
{
    if (preg_match('/^[a-f0-9]{40}$/iD', $hash) !== 1) {
        throw new RuntimeException('Раздача не выбрана.');
    }
    return strtolower($hash);
}

function inDirectory(string $path, string $directory): bool
{
    $root = realpath($directory);
    $actual = realpath($path);
    return $root !== false && $actual !== false && ($actual === $root || str_starts_with($actual, $root . '/'));
}

function torrentDataCanBeDeleted(array $torrent): bool
{
    if ((float) ($torrent['percentDone'] ?? 0) < 1) {
        return false;
    }
    return inDirectory((string) ($torrent['downloadDir'] ?? ''), GIGA_MOVIES);
}

function transmissionTorrents(array $ids = []): array
{
    $args = ['fields' => ['hashString', 'name', 'status', 'percentDone', 'totalSize', 'sizeWhenDone', 'rateDownload', 'downloadDir']];
    if ($ids !== []) {
        $args['ids'] = $ids;
    }
    return transmissionRpc('torrent-get', $args)['torrents'] ?? [];
}

function videoFile(string $relative): string
{
    $root = realpath(GIGA_MOVIES);
    if ($root === false || $relative === '' || strlen($relative) > 3500 ||
        preg_match('/[\x00-\x1f\x7f]/', $relative) ||
        preg_match('/\.(mkv|mp4|avi|mov|m4v|mpg|mpeg|ts|m2ts|webm|wmv)$/iD', $relative) !== 1) {
        throw new RuntimeException('Видео в Movies/download не найдено.');
    }
    $path = $root;
    foreach (explode('/', $relative) as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            throw new RuntimeException('Недопустимый путь к видео.');
        }
        $path .= '/' . $part;
        if (is_link($path)) {
            throw new RuntimeException('Удаление через символическую ссылку недоступно.');
        }
    }
    if (!is_file($path) || !inDirectory($path, GIGA_MOVIES)) {
        throw new RuntimeException('Видео в Movies/download не найдено.');
    }
    return $path;
}

function localVideos(): array
{
    $root = realpath(GIGA_MOVIES);
    if ($root === false || !is_dir($root)) {
        return [];
    }
    $list = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $item) {
        if ($item->isFile() && !$item->isLink() &&
            preg_match('/\.(mkv|mp4|avi|mov|m4v|mpg|mpeg|ts|m2ts|webm|wmv)$/iD', $item->getFilename())) {
            $list[] = [substr($item->getPathname(), strlen($root) + 1), $item->getSize(), $item->getMTime()];
        }
    }
    usort($list, static fn (array $a, array $b): int => $b[2] <=> $a[2]);
    return $list;
}

function checkDetachedVideo(string $path): void
{
    $args = ['fields' => ['name', 'downloadDir', 'files']];
    foreach (transmissionRpc('torrent-get', $args)['torrents'] ?? [] as $torrent) {
        $directory = (string) ($torrent['downloadDir'] ?? '');
        if ($directory === '') {
            continue;
        }
        foreach ($torrent['files'] ?? [] as $file) {
            if (realpath($directory . '/' . ($file['name'] ?? '')) === $path) {
                throw new RuntimeException('Это видео входит в раздачу. Откройте «Загрузки» и выберите «Удалить с диска».');
            }
        }
    }
}

function fileStamp(string $path): string
{
    clearstatcache(true, $path);
    $stat = @stat($path);
    if ($stat === false) {
        throw new RuntimeException('Файл уже перемещён или удалён.');
    }
    return implode(':', [$stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
}

function prepareRemoval(string $kind, string $target): array
{
    if ($kind === 'file') {
        $path = videoFile($target);
        checkDetachedVideo($path);
        return [$kind, $target, basename($target), fileStamp($path)];
    }
    if (!in_array($kind, ['torrent', 'torrent-data'], true)) {
        throw new RuntimeException('Неизвестный способ удаления.');
    }
    $hash = torrentHash($target);
    $torrent = transmissionTorrents([$hash])[0] ?? null;
    if ($torrent === null) {
        throw new RuntimeException('Раздача уже убрана из Transmission.');
    }
    if ($kind === 'torrent-data' && !torrentDataCanBeDeleted($torrent)) {
        throw new RuntimeException('Удаление файлов доступно для завершённых раздач в Movies/download.');
    }
    return [$kind, $hash, (string) $torrent['name'], ''];
}

function finishRemoval(array $confirmation): string
{
    [$kind, $target, $name, $stamp] = $confirmation;
    if ($kind === 'file') {
        $path = videoFile($target);
        if ($stamp !== fileStamp($path)) {
            throw new RuntimeException('Файл изменился. Выберите его снова.');
        }
        checkDetachedVideo($path);
        if (!unlink($path)) {
            throw new RuntimeException('Роутер не смог удалить выбранное видео.');
        }
        return 'Видео удалено с диска.';
    }
    prepareRemoval($kind, $target);
    transmissionRpc('torrent-remove', ['ids' => [$target], 'delete-local-data' => $kind === 'torrent-data']);
    return $kind === 'torrent-data' ? 'Раздача и её файлы удалены.' : 'Раздача убрана из Transmission. Файлы остались на диске.';
}

function readableBytes(int $bytes): string
{
    return $bytes >= 1073741824
        ? number_format($bytes / 1073741824, 1, ',', ' ') . ' ГБ'
        : number_format($bytes / 1048576, 1, ',', ' ') . ' МБ';
}

function csrfField(): string
{
    global $gigaSession;
    return '<input type="hidden" name="csrf" value="' . h($gigaSession['csrf']) . '">';
}

ini_set('display_errors', '0');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data: " . LF_HOME . "; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Content-Type-Options: nosniff');

$familyEntry = GIGA_URL === GIGA_FAMILY_URL;
if (!$familyEntry && empty($_SERVER['REMOTE_USER']) && empty($_SERVER['PHP_AUTH_USER'])) {
    http_response_code(403);
    exit('Войдите в домашнюю панель ruTorrent.');
}

$gigaSession = [];
$query = mb_substr(field($_GET, 'q'), 0, 120);
$series = field($_GET, 'series');
$detail = field($_GET, 'detail');
if (!lfTitlePath($detail)) {
    $detail = '';
}
$sections = ['search' => 'Поиск', 'downloads' => 'Загрузки', 'files' => 'Файлы'];
$section = field($_GET, 'section');
if (!isset($sections[$section])) {
    $section = 'search';
}
$hits = $episodes = $torrents = $videos = [];
$notice = $error = $captcha = '';
$showLogin = $showTransmission = $showFileSelection = false;
$showFamilyLogin = $familyEntry;
$confirmation = $picker = null;
$titleDetails = ['', ''];
$stage = 'открытие страницы';
try {
    $isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $action = $isPost ? field($_POST, 'action') : '';
    if ($familyEntry && $action === 'family-login') {
        checkFamilyLogin();
        startGigaSession('');
        $gigaSession['family_access'] = true;
        gigaCookie('gigafamily_login', '', time() - 3600);
        header('Location: ' . GIGA_URL, true, 303);
        exit;
    }
    $id = currentGigaSessionId();
    if (!$familyEntry || $id !== '') {
        startGigaSession($id, $action !== 'family-logout');
    }
    $showFamilyLogin = $familyEntry && empty($gigaSession['family_access']);
    if ($familyEntry && field($_GET, 'asset') === 'header') {
        if ($showFamilyLogin) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: image/jpeg');
        @readfile(__DIR__ . '/giga-family-cat.jpg');
        exit;
    }
    if ($showFamilyLogin) {
        throw new FamilyLoginRequired();
    }
    if ($isPost) {
        if (!hash_equals($gigaSession['csrf'], field($_POST, 'csrf'))) {
            throw new RuntimeException('Страница устарела. Обновите её и повторите.');
        }
        $query = mb_substr(field($_POST, 'q'), 0, 120);
        $series = field($_POST, 'series');
        if (!lfTitlePath($series) || !str_starts_with($series, '/series/')) {
            $series = '';
        }
        $detail = field($_POST, 'detail');
        if (!lfTitlePath($detail)) {
            $detail = '';
        }
        $returnSection = field($_POST, 'section');
        $section = isset($sections[$returnSection]) ? $returnSection : 'search';
        if ($familyEntry && $action === 'family-logout') {
            clearTorrentPreview($gigaSession['release_picker'] ?? null);
            $gigaSession = [];
            gigaCookie(gigaSessionCookie(), '', time() - 3600);
            header('Location: ' . GIGA_URL, true, 303);
            exit;
        }
        $extra = [];
        $ticket = field($_POST, 'pick');
        if ($ticket !== '' && in_array($action, ['login', 'connect', 'choose-release', 'download-files'], true)) {
            $picker = releasePicker($ticket);
            if ($picker === null) {
                throw new RuntimeException('Список раздач устарел. Нажмите «Скачать» у фильма или серии ещё раз.');
            }
            $section = 'search';
            $query = $picker['query'];
            $series = $picker['series'];
            $detail = $picker['detail'] ?? '';
            $showFileSelection = isset($picker['preview']) &&
                ($action === 'download-files' || field($_POST, 'file-selection') === '1');
        }
        $torrent = null;
        $quality = '';
        $selected = [];
        $fileCount = 0;
        if ($action === 'login') {
            $stage = 'вход в LostFilm';
            $showLogin = true;
            lfLogin(field($_POST, 'email'), is_string($_POST['password'] ?? null) ? $_POST['password'] : '', field($_POST, 'captcha'));
            $showLogin = false;
            $notice = 'Вы вошли в LostFilm.';
        } elseif ($action === 'connect') {
            $stage = 'подключение к Transmission';
            $showTransmission = true;
            transmissionConnect(
                field($_POST, 'user'),
                is_string($_POST['password'] ?? null) ? $_POST['password'] : '',
                field($_POST, 'move_incomplete') === '1'
            );
            $showTransmission = false;
            $notice = 'Transmission подключён.';
        } elseif ($action === 'prepare-download') {
            $target = field($_POST, 'target');
            $isFilm = lfTitlePath($target) && str_starts_with($target, '/movies/');
            if (!$isFilm && preg_match('/^\d{7,14}$/D', $target) !== 1) {
                throw new RuntimeException('Выберите фильм или серию.');
            }
            clearTorrentPreview($gigaSession['release_picker'] ?? null);
            $picker = $gigaSession['release_picker'] = [
                'ticket' => bin2hex(random_bytes(16)),
                'expires' => time() + 900,
                'target' => $target,
                'is_film' => $isFilm,
                'title' => mb_substr(field($_POST, 'title'), 0, 240),
                'query' => $query,
                'series' => $series,
                'detail' => $detail,
            ];
        } elseif ($action === 'choose-release') {
            $choice = $picker['variants'][field($_POST, 'variant')] ?? null;
            if ($choice === null) {
                throw new RuntimeException('Выберите один из доступных вариантов качества.');
            }
            $stage = 'получение выбранной раздачи LostFilm';
            $torrent = lfTorrent($choice['url']);
            $quality = $choice['quality'];
            if (!$picker['is_film']) {
                $files = torrentFileList($torrent);
                $episodeFiles = torrentEpisodeChoices($files);
                if (count($episodeFiles) > 1 || (count($files) > 1 && $episodeFiles === []) ||
                    seasonRelease($choice['title'])) {
                    $picker['preview'] = prepareTorrentPreview($picker, $choice, $torrent, $episodeFiles ?: $files, count($files));
                    $picker['expires'] = time() + 900;
                    $gigaSession['release_picker'] = $picker;
                    $showFileSelection = true;
                    $torrent = null;
                }
            }
        } elseif ($action === 'download-files') {
            $preview = $picker['preview'] ?? null;
            if ($preview === null || !hash_equals($preview['nonce'], field($_POST, 'preview'))) {
                throw new RuntimeException('Список файлов устарел. Откройте выбранное качество ещё раз.');
            }
            $selected = requestedTorrentFiles($preview['files']);
            $picker['preview']['selected'] = $selected;
            $gigaSession['release_picker'] = $picker;
            $stage = 'чтение выбранной раздачи';
            $torrent = @file_get_contents(GIGA_STATE . '/release-' . $picker['ticket'], false, null, 0, LF_BYTE_LIMIT + 1);
            if ($torrent === false || !hash_equals($preview['sha'], hash('sha256', $torrent))) {
                throw new RuntimeException('Файл раздачи устарел. Вернитесь к выбору качества и откройте его снова.');
            }
            $fileCount = $preview['file_count'];
            $quality = $preview['quality'];
        } elseif ($action === 'prepare-removal') {
            $stage = 'проверка перед удалением';
            $kind = field($_POST, 'kind');
            $section = $kind === 'file' ? 'files' : 'downloads';
            $gigaSession['removal'] = [
                'ticket' => bin2hex(random_bytes(16)),
                'value' => prepareRemoval($kind, field($_POST, 'target')),
                'section' => $section,
                'expires' => time() + 300,
            ];
            $extra['confirm'] = '1';
        } elseif ($action === 'confirm-removal') {
            $stage = 'удаление выбранного элемента';
            $request = $gigaSession['removal'] ?? null;
            if ($request === null || $request['expires'] < time() ||
                !hash_equals($request['ticket'], field($_POST, 'ticket'))) {
                throw new RuntimeException('Подтверждение устарело. Выберите элемент снова.');
            }
            $section = $request['section'];
            unset($gigaSession['removal']);
            $notice = finishRemoval($request['value']);
        } else {
            throw new RuntimeException('Неизвестное действие.');
        }
        if ($torrent !== null) {
            if (empty($gigaSession['transmission'])) {
                throw new TransmissionLoginRequired();
            }
            $stage = 'добавление в Transmission';
            $notice = queueOnGiga($torrent, $selected, $fileCount)
                ? 'Добавлено в Transmission' . ($quality === '' ? '' : ' · ' . $quality) .
                    ($selected === [] ? '.' : ' · Выбрано файлов ' . count($selected) . '.')
                : 'Раздача уже есть в списке Transmission.';
            clearTorrentPreview($picker);
            unset($gigaSession['release_picker']);
            $picker = null;
            $section = 'downloads';
        }
        if ($picker !== null) {
            if (!isset($picker['variants'])) {
                if (empty($gigaSession['lf_login'])) {
                    throw new LostFilmLoginRequired();
                }
                $stage = 'получение вариантов качества LostFilm';
                $target = $picker['target'];
                $picker['variants'] = lfReleases($picker['is_film'] ? lfFilmId($target) : $target);
                $picker['expires'] = time() + 900;
                $gigaSession['release_picker'] = $picker;
            }
            $extra['pick'] = $picker['ticket'];
            if ($showFileSelection) {
                $extra['files'] = '1';
            }
        }
        $gigaSession['notice'] = $notice;
        $params = ['section' => $section] + $extra;
        if ($section === 'search' && $query !== '') {
            $params['q'] = $query;
        }
        if ($section === 'search' && $series !== '') {
            $params['series'] = $series;
        }
        if ($section === 'search' && $detail !== '') {
            $params['detail'] = $detail;
        }
        header('Location: ' . GIGA_URL . '?' . http_build_query($params), true, 303);
        exit;
    }
    $notice = (string) ($gigaSession['notice'] ?? '');
    unset($gigaSession['notice']);
    $request = $gigaSession['removal'] ?? null;
    if (field($_GET, 'confirm') === '1' && $request !== null &&
        $request['section'] === $section && $request['expires'] >= time()) {
        $confirmation = $request;
    }
    if ($section === 'downloads') {
        $stage = 'чтение списка Transmission';
        if (empty($gigaSession['transmission'])) {
            $showTransmission = true;
        } elseif ($confirmation === null) {
            $torrents = transmissionTorrents();
        }
    } elseif ($section === 'files') {
        $stage = 'чтение видео с диска';
        if (empty($gigaSession['transmission'])) {
            $showTransmission = true;
        } elseif ($confirmation === null) {
            $videos = localVideos();
        }
    } else {
        $ticket = field($_GET, 'pick');
        if ($ticket !== '') {
            $picker = releasePicker($ticket);
            if (!isset($picker['variants'])) {
                $picker = null;
                $error = 'Список раздач устарел. Нажмите «Скачать» у фильма или серии ещё раз.';
            }
            $showFileSelection = isset($picker['preview']) && field($_GET, 'files') === '1';
        }
        if ($picker === null && $detail !== '') {
            $stage = 'загрузка описания LostFilm';
            $titleDetails = lfTitleDetails($detail);
        } elseif ($picker === null && lfTitlePath($series) && str_starts_with($series, '/series/')) {
            $stage = 'поиск серий LostFilm';
            $episodes = lfEpisodes($series);
        } elseif ($picker === null && $query !== '') {
            $stage = 'поиск в LostFilm';
            $hits = lfSearch($query);
        }
    }
} catch (FamilyLoginRequired) {
    $showFamilyLogin = true;
} catch (LostFilmLoginRequired) {
    unset($gigaSession['lf_login'], $gigaSession['lf_cookies']);
    $showLogin = true;
} catch (TransmissionLoginRequired $exception) {
    $showTransmission = true;
    $error = $exception->getMessage();
} catch (RuntimeException $exception) {
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    @file_put_contents(GIGA_STATE . '/last-error.log', sprintf(
        "%s %s in %s:%d\n",
        $stage,
        get_class($exception),
        basename($exception->getFile()),
        $exception->getLine()
    ), LOCK_EX);
    $error = 'Сбой на этапе «' . $stage . '».';
}
if ($showLogin) {
    try {
        $captcha = lfCaptcha();
    } catch (RuntimeException $exception) {
        if ($error === '') {
            $error = $exception->getMessage();
        }
    }
}
$showPicker = isset($picker['variants']) && !$showLogin && !$showTransmission;
$backToSearch = searchUrl($picker['query'] ?? $query, $picker['series'] ?? $series, $picker['detail'] ?? $detail);
$headerPhoto = $familyEntry ? ($showFamilyLogin ? GIGA_ICON : GIGA_URL . '?asset=header') : '/rutorrent/giga-family-cat.jpg';
$familyCsrf = $showFamilyLogin ? familyLoginToken() : '';
?>
<!doctype html>
<html lang="ru">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#101820">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="Фильмы семьи Печеневых">
<link rel="apple-touch-icon" sizes="180x180" href="<?= GIGA_ICON ?>">
<link rel="icon" type="image/png" sizes="180x180" href="<?= GIGA_ICON ?>">
<title>Фильмы семьи Печеневых</title>
<style>
:root{color-scheme:dark;--bg:#101820;--panel:#192631;--line:#31424d;--text:#f2f5f1;--muted:#b7c5c9;--accent:#a4d7fa;--danger:#ffc2b5}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:16px/1.45 system-ui,sans-serif}
main{max-width:660px;margin:auto;padding:max(26px,calc(env(safe-area-inset-top) + 12px)) max(20px,env(safe-area-inset-right)) max(44px,calc(env(safe-area-inset-bottom) + 18px)) max(20px,env(safe-area-inset-left))}
.family-header{position:relative;isolation:isolate;display:flex;align-items:center;min-height:clamp(152px,40vw,230px);margin-bottom:20px;padding:clamp(16px,5vw,32px);overflow:hidden;border:1px solid #3b4951;border-radius:20px;background:linear-gradient(145deg,#2a3033,#192631 65%)}
.family-header img{position:absolute;inset:0 0 0 auto;width:49%;height:100%;object-fit:cover;object-position:54% 74%;-webkit-mask-image:linear-gradient(to right,transparent,#000 30%);mask-image:linear-gradient(to right,transparent,#000 30%)}
.family-header h1{position:relative;z-index:1;margin:0;color:#f8f4ed;font-size:clamp(24px,7vw,46px);font-weight:780;line-height:1.06;letter-spacing:-.048em}
.family-header h1 span{display:block;margin-top:.1em;color:#f2d5ad}
h2{margin:0 0 12px;font-size:23px;letter-spacing:-.03em}
a{color:var(--accent)}form{margin:0}.search{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;margin-bottom:20px}
input,button,.button{font:inherit;min-height:48px;border-radius:10px;padding:11px 13px}
input{min-width:0;width:100%;border:1px solid var(--line);background:var(--panel);color:var(--text)}
button,.button{display:inline-flex;align-items:center;justify-content:center;background:var(--accent);border:0;color:#132334;font-weight:700;white-space:nowrap;text-decoration:none;cursor:pointer}
.tabs{display:flex;gap:5px;margin:0 0 24px;padding:5px;border:1px solid var(--line);border-radius:12px}
.tabs a{flex:1;display:grid;place-items:center;min-height:41px;padding:5px 8px;border-radius:8px;color:var(--muted);text-decoration:none;font-weight:650}
.tabs a[aria-current]{background:var(--panel);color:var(--text)}
.row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:15px 0;border-bottom:1px solid var(--line)}
.row strong{display:block;overflow-wrap:anywhere}.secondary,.empty,footer{color:var(--muted)}.secondary{display:block;font-size:14px}
.result{align-items:flex-start}.film{min-width:0;display:flex;align-items:flex-start;gap:12px}
.film img{flex:none;width:clamp(64px,20vw,104px);height:auto;aspect-ratio:5/3;object-fit:cover;background:var(--panel);border-radius:7px}
.film a{color:var(--text);text-decoration:none}.film a:hover{text-decoration:underline}
.film .metadata{margin-top:4px;overflow-wrap:anywhere}.rating{color:var(--accent);font-size:13px}
.notice,.error{padding:12px 14px;border:1px solid var(--line);border-radius:10px}.notice{color:var(--accent)}.error{color:#ffb5a7}
.login{display:grid;gap:12px;padding:16px;background:var(--panel);border-radius:12px}.login label{display:grid;gap:4px}
.login img{display:block;background:white;border-radius:4px;max-width:100%;height:auto}.login button{justify-self:start}
.login .check{display:flex;align-items:flex-start;gap:10px;color:var(--muted);font-size:14px}
.family-login h2{margin:0}.family-login p{margin:0}
.check input{width:19px;height:19px;min-height:0;margin:2px 0;flex:none;accent-color:var(--accent)}
.toolbar,.actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.toolbar{justify-content:space-between;margin-bottom:12px}.toolbar h2{margin:0}
.actions{margin-top:11px}.quiet{background:var(--panel);color:var(--text);font-size:14px}
.danger{color:var(--danger)}.confirm{background:var(--danger);color:#38201a}
.job{padding:16px 0;border-bottom:1px solid var(--line)}
.job strong,.confirm-box p{overflow-wrap:anywhere}.job .secondary{margin-top:4px}
progress{display:block;width:100%;height:7px;margin-top:10px;accent-color:var(--accent)}
.file-info{min-width:0;overflow-wrap:anywhere}.confirm-box{background:var(--panel);padding:16px;border-radius:12px}
.picker-backdrop{position:fixed;inset:0;z-index:2;display:grid;place-items:center;padding:20px;background:#080f17bd;backdrop-filter:blur(5px)}
.picker{width:min(100%,560px);max-height:calc(100vh - 40px);max-height:calc(100dvh - 40px);overflow:auto;overscroll-behavior:contain;padding:23px;border:1px solid #466478;border-radius:23px;background:linear-gradient(155deg,#243947 0,#1a2935 140px);box-shadow:0 24px 80px #030b14b0}
.picker-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;margin-bottom:16px}
.picker h2{margin:0;font-size:clamp(23px,6vw,30px);line-height:1.12}.picker-title{margin:7px 0 0;overflow-wrap:anywhere}
.picker-cancel{min-height:44px;border:1px solid #526e80;background:#172530}
.release-list{display:grid;gap:10px;margin:0;padding:0;list-style:none}
.release{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:10px;padding:13px;border:1px solid #3b5160;border-radius:14px;background:#14232e}
.release-info{min-width:0;overflow-wrap:anywhere}
.release-quality{display:inline-block;margin:0 0 5px;padding:2px 8px;border-radius:6px;background:#273f51;color:#c2e7ff;font-weight:750;font-size:13px}
.release-name{display:block;font-size:15px;line-height:1.3}
.release .secondary{margin-top:4px;line-height:1.35}
.release button{min-height:44px;font-size:14px}
.release button:hover,.release button:focus-visible{background:#c1e6ff}
.detail-card{background:var(--panel);padding:18px;border:1px solid var(--line);border-radius:14px}
.detail-card p{margin:0 0 14px;overflow-wrap:anywhere}
.detail-actions{display:flex;align-items:center;flex-wrap:wrap;gap:12px}
.result .film a.description-link{display:inline-flex;align-items:center;min-height:32px;margin-top:2px;color:var(--accent);font-size:14px}
.episode-list{display:grid;gap:8px}
.episode-file{display:flex;align-items:center;gap:12px;min-height:54px;padding:9px 12px;border:1px solid #3b5160;border-radius:12px;background:#14232e;cursor:pointer}
.episode-file input{width:20px;height:20px;min-height:0;flex:none;margin:0;accent-color:var(--accent)}
.episode-file:has(input:checked){border-color:#8cb7cf;background:#203545}
.episode-file strong{overflow-wrap:anywhere}
.episode-actions{display:flex;flex-wrap:wrap;gap:8px;margin-top:14px}
body:has(>.picker-backdrop){overflow:hidden}
footer{margin-top:28px;font-size:14px}:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
@media(max-width:540px){
    main{padding-top:max(18px,calc(env(safe-area-inset-top) + 10px));padding-left:max(16px,env(safe-area-inset-left));padding-right:max(16px,env(safe-area-inset-right))}
    .family-header{min-height:clamp(152px,42vw,195px);margin-bottom:16px}
    .family-header img{width:52%}
    .family-header h1{font-size:clamp(25px,7.45vw,36px)}
    .tabs{margin-bottom:16px;background:#141f29}.tabs a{min-height:44px;font-size:15px}
    .tabs a[aria-current]{background:#263744}
    .search{gap:9px;margin-bottom:15px}
    .result{display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;margin-bottom:8px;padding:12px;border:1px solid var(--line);border-radius:13px;background:#15212b}
    .result .film{grid-column:1/-1;width:100%;gap:11px}
    .result .film img{width:76px;aspect-ratio:4/3;object-position:center}
    .result>form,.result>.button{grid-column:2}
    .result>form button,.result>.button{min-height:44px;font-size:14px}
    .picker-backdrop{place-items:end center;padding:max(14px,env(safe-area-inset-top)) 0 0}
    .picker{width:100%;max-height:calc(100vh - max(14px,env(safe-area-inset-top)));max-height:calc(100dvh - max(14px,env(safe-area-inset-top)));padding:19px max(15px,env(safe-area-inset-right)) max(20px,calc(env(safe-area-inset-bottom) + 10px)) max(15px,env(safe-area-inset-left));border-radius:23px 23px 0 0}
    .release{padding:10px}.release button{padding-inline:10px}
}
@media(max-width:360px){main{padding-left:max(14px,env(safe-area-inset-left));padding-right:max(14px,env(safe-area-inset-right))}button,.button{padding-inline:9px}.row{gap:8px}}
</style>
<main<?= $showPicker ? ' inert' : '' ?>>
<header class="family-header">
    <img src="<?= h($headerPhoto) ?>" width="675" height="900" alt="Кошка спит, прикрыв мордочку лапой">
    <h1>Фильмы семьи <span>Печеневых</span></h1>
</header>
<?php if (!$showFamilyLogin): ?>
<nav class="tabs" aria-label="Разделы">
    <?php foreach ($sections as $key => $label): ?>
        <a href="<?= h(GIGA_URL . '?section=' . $key) ?>"<?= $key === $section ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
<?php if ($notice !== ''): ?><p class="notice" role="status"><?= h($notice) ?></p><?php endif; ?>
<?php if ($error !== '' && !$showPicker): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif; ?>
<?php if ($showFamilyLogin): ?>
<form class="login family-login" method="post" action="<?= GIGA_URL ?>">
    <h2>Вход в семейную медиатеку</h2>
    <p class="secondary">Вход сохраняется на этом устройстве на 30 дней.</p>
    <input type="hidden" name="action" value="family-login">
    <input type="hidden" name="csrf" value="<?= h($familyCsrf) ?>">
    <label>Имя пользователя <input name="user" value="media" autocomplete="username" autocapitalize="none" spellcheck="false" required></label>
    <label>Пароль <input name="password" type="password" autocomplete="current-password" required></label>
    <button>Войти</button>
</form>
<?php elseif ($showTransmission): ?>
<form class="login" method="post" action="<?= GIGA_URL ?>">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="connect">
    <input type="hidden" name="section" value="<?= h($section) ?>">
    <input type="hidden" name="q" value="<?= h($query) ?>">
    <?php if ($picker !== null): ?>
        <input type="hidden" name="pick" value="<?= h($picker['ticket']) ?>">
        <input type="hidden" name="series" value="<?= h($picker['series']) ?>">
        <?php if ($showFileSelection): ?><input type="hidden" name="file-selection" value="1"><?php endif; ?>
    <?php endif; ?>
    <strong>Подключить Transmission</strong>
    <p class="secondary">Войдите под пользователем Netcraze с правом «BitTorrent-клиент».</p>
    <label>Пользователь Netcraze <input name="user" autocomplete="username" required></label>
    <label>Пароль <input name="password" type="password" autocomplete="current-password" required></label>
    <label class="check"><input type="checkbox" name="move_incomplete" value="1" checked>
        Хранить незавершённые загрузки Transmission в папке Incoming. Готовые видео из этой страницы попадут в Movies/download.
    </label>
    <button>Подключить</button>
    <?php if ($picker !== null): ?><a href="<?= h($backToSearch) ?>">К результатам</a><?php endif; ?>
</form>
<?php elseif ($showLogin): ?>
<form class="login" method="post" action="<?= GIGA_URL ?>">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="login">
    <input type="hidden" name="q" value="<?= h($query) ?>">
    <?php if ($picker !== null): ?>
        <input type="hidden" name="pick" value="<?= h($picker['ticket']) ?>">
        <input type="hidden" name="series" value="<?= h($picker['series']) ?>">
    <?php endif; ?>
    <strong>Войти в LostFilm</strong>
    <label>E-mail <input name="email" type="email" autocomplete="username" required></label>
    <label>Пароль <input name="password" type="password" autocomplete="current-password" required></label>
    <?php if ($captcha !== ''): ?>
        <img src="<?= h($captcha) ?>" alt="Код подтверждения LostFilm">
        <label>Код с картинки <input name="captcha" autocomplete="off" required></label>
    <?php endif; ?>
    <button><?= $picker !== null ? 'Войти и выбрать качество' : 'Войти' ?></button>
    <?php if ($picker !== null): ?><a href="<?= h($backToSearch) ?>">К результатам</a><?php endif; ?>
</form>
<?php elseif ($confirmation !== null): ?>
    <?php [$kind, , $name] = $confirmation['value']; ?>
    <section class="confirm-box">
        <h2><?= $kind === 'torrent' ? 'Убрать раздачу из Transmission?' : 'Удалить с диска?' ?></h2>
        <p><strong><?= h($name) ?></strong></p>
        <p class="secondary"><?= $kind === 'torrent' ? 'Видео останется на диске.' :
            ($kind === 'file' ? 'Будет удалён этот видеофайл.' : 'Будут удалены раздача и все её локальные файлы.') ?></p>
        <div class="actions">
            <a class="button quiet" href="<?= h(GIGA_URL . '?section=' . $section) ?>">Отмена</a>
            <form method="post" action="<?= GIGA_URL ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="confirm-removal">
                <input type="hidden" name="section" value="<?= h($section) ?>">
                <input type="hidden" name="ticket" value="<?= h($confirmation['ticket']) ?>">
                <button class="<?= $kind === 'torrent' ? '' : 'confirm' ?>"><?= $kind === 'torrent' ? 'Убрать раздачу' : 'Удалить с диска' ?></button>
            </form>
        </div>
    </section>
<?php elseif ($section === 'downloads'): ?>
    <div class="toolbar"><h2>Загрузки</h2><a href="<?= GIGA_URL ?>?section=downloads">Обновить</a></div>
    <?php foreach ($torrents as $torrent): ?>
        <?php $progress = min(100, (int) floor((float) ($torrent['percentDone'] ?? 0) * 100)); ?>
        <?php $state = $progress >= 100 ? 'Готово' : match ((int) ($torrent['status'] ?? 0)) {
            3 => 'В очереди', 4 => 'Скачивается', 1, 2 => 'Проверяется', default => 'Приостановлено'
        }; ?>
        <article class="job">
            <strong><?= h((string) ($torrent['name'] ?? 'Раздача')) ?></strong>
            <span class="secondary"><?= h($state . ' · ' . $progress . '% · ' . readableBytes((int) ($torrent['sizeWhenDone'] ?? $torrent['totalSize'] ?? 0))) ?></span>
            <?php if ($progress < 100): ?><progress value="<?= $progress ?>" max="100" aria-label="Ход загрузки"></progress><?php endif; ?>
            <div class="actions">
                <?php $actions = ['torrent' => 'Убрать раздачу']; ?>
                <?php if (torrentDataCanBeDeleted($torrent)): $actions['torrent-data'] = 'Удалить с диска'; endif; ?>
                <?php foreach ($actions as $kind => $label): ?>
                    <form method="post" action="<?= GIGA_URL ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="prepare-removal">
                        <input type="hidden" name="section" value="downloads">
                        <input type="hidden" name="kind" value="<?= h($kind) ?>">
                        <input type="hidden" name="target" value="<?= h((string) ($torrent['hashString'] ?? '')) ?>">
                        <button class="quiet<?= $kind === 'torrent-data' ? ' danger' : '' ?>"><?= h($label) ?></button>
                    </form>
                <?php endforeach; ?>
            </div>
        </article>
    <?php endforeach; ?>
    <?php if (!$torrents && !$error): ?><p class="empty">В Transmission пока нет раздач.</p><?php endif; ?>
<?php elseif ($section === 'files'): ?>
    <h2>Файлы на диске</h2>
    <p class="secondary">Видео в Movies/download. Если файл входит в раздачу, удалите его через «Загрузки».</p>
    <?php foreach ($videos as [$relative, $size]): ?>
        <div class="row">
            <div class="file-info">
                <strong><?= h(basename($relative)) ?></strong>
                <span class="secondary"><?= h(readableBytes($size) . (dirname($relative) === '.' ? '' : ' · ' . dirname($relative))) ?></span>
            </div>
            <form method="post" action="<?= GIGA_URL ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="prepare-removal">
                <input type="hidden" name="section" value="files">
                <input type="hidden" name="kind" value="file">
                <input type="hidden" name="target" value="<?= h($relative) ?>">
                <button class="quiet danger">Удалить</button>
            </form>
        </div>
    <?php endforeach; ?>
    <?php if (!$videos && !$error): ?><p class="empty">В этой папке пока нет видео.</p><?php endif; ?>
<?php else: ?>
<form class="search" method="get" action="<?= GIGA_URL ?>">
    <input type="search" name="q" value="<?= h($query) ?>" placeholder="Название фильма или сериала" aria-label="Название фильма или сериала" required>
    <button>Найти</button>
</form>
<?php if ($detail !== '' && !$showPicker): ?>
    <p><a href="<?= h(searchUrl($query, $series)) ?>"><?= $series === '' ? 'К результатам' : 'К сериям' ?></a></p>
    <?php [$detailTitle, $synopsis] = $titleDetails; ?>
    <?php $isFilmDetail = str_starts_with($detail, '/movies/'); ?>
    <section class="detail-card">
        <h2><?= h($detailTitle !== '' ? $detailTitle : basename($detail)) ?></h2>
        <p class="<?= $synopsis === '' ? 'secondary' : '' ?>"><?= h($synopsis === '' ? 'LostFilm не предоставил описание.' : $synopsis) ?></p>
        <div class="detail-actions">
            <?php if ($isFilmDetail): ?>
                <form method="post" action="<?= GIGA_URL ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="prepare-download">
                    <input type="hidden" name="q" value="<?= h($query) ?>">
                    <input type="hidden" name="detail" value="<?= h($detail) ?>">
                    <input type="hidden" name="target" value="<?= h($detail) ?>">
                    <input type="hidden" name="title" value="<?= h($detailTitle) ?>">
                    <button>Скачать</button>
                </form>
            <?php else: ?>
                <a class="button" href="<?= h(searchUrl($query, $detail)) ?>">Серии</a>
            <?php endif; ?>
            <a href="<?= h(LF_HOME . $detail) ?>" target="_blank" rel="noopener noreferrer">На LostFilm</a>
        </div>
    </section>
<?php elseif ($series !== ''): ?>
    <div class="toolbar">
        <a href="<?= h(searchUrl($query)) ?>">К результатам</a>
        <?php if (lfTitlePath($series)): ?><a href="<?= h(searchUrl($query, $series, $series)) ?>">О сериале</a><?php endif; ?>
    </div>
    <?php foreach ($episodes as $id => [$title, $original]): ?>
        <div class="row">
            <div><strong><?= h($title) ?></strong><span class="secondary"><?= h($original) ?></span></div>
            <form method="post" action="<?= GIGA_URL ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="prepare-download">
                <input type="hidden" name="q" value="<?= h($query) ?>">
                <input type="hidden" name="series" value="<?= h($series) ?>">
                <input type="hidden" name="target" value="<?= h((string) $id) ?>">
                <input type="hidden" name="title" value="<?= h($title . ($original === '' ? '' : ' · ' . $original)) ?>">
                <button>Скачать</button>
            </form>
        </div>
    <?php endforeach; ?>
    <?php if (!$episodes && !$error && !$showPicker): ?><p class="empty">У сериала пока нет доступных серий.</p><?php endif; ?>
<?php else: ?>
    <?php foreach ($hits as [$title, $original, $path, $poster, $details, $rating]): ?>
        <div class="row result">
            <div class="film">
                <?php if ($poster !== ''): ?><img src="<?= h($poster) ?>" alt="" width="240" height="144" loading="lazy"><?php endif; ?>
                <div>
                    <strong><?= h($title) ?></strong>
                    <?php if ($original !== ''): ?><span class="secondary"><?= h($original) ?></span><?php endif; ?>
                    <?php if ($details !== ''): ?><span class="secondary metadata"><?= h($details) ?></span><?php endif; ?>
                    <?php if ($rating !== ''): ?><span class="rating">★ <?= h($rating) ?> LostFilm</span><?php endif; ?>
                    <div><a class="description-link" href="<?= h(searchUrl($query, '', $path)) ?>">Описание</a></div>
                </div>
            </div>
            <?php if (str_starts_with($path, '/movies/')): ?>
                <form method="post" action="<?= GIGA_URL ?>">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="prepare-download">
                    <input type="hidden" name="q" value="<?= h($query) ?>">
                    <input type="hidden" name="target" value="<?= h($path) ?>">
                    <input type="hidden" name="title" value="<?= h($title) ?>">
                    <button>Скачать</button>
                </form>
            <?php else: ?>
                <a class="button" href="<?= h(GIGA_URL . '?' . http_build_query(['q' => $query, 'series' => $path])) ?>">Серии</a>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($query !== '' && !$hits && !$error && !$showPicker): ?><p class="empty">В каталоге LostFilm ничего не найдено.</p><?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<?php if ($familyEntry && !$showFamilyLogin): ?>
    <footer>
        <form method="post" action="<?= GIGA_URL ?>">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="family-logout">
            <button class="quiet">Выйти</button>
        </form>
    </footer>
<?php endif; ?>
</main>
<?php if ($showPicker): ?>
    <div class="picker-backdrop">
        <section class="picker" role="dialog" aria-modal="true" aria-labelledby="picker-heading">
            <div class="picker-head">
                <div>
                    <h2 id="picker-heading"><?= $showFileSelection ? 'Выберите эпизоды' : 'Выберите качество' ?></h2>
                    <?php if ($picker['title'] !== ''): ?><p class="picker-title secondary"><?= h($picker['title']) ?></p><?php endif; ?>
                </div>
                <a class="button quiet picker-cancel"
                   href="<?= h($showFileSelection ? $backToSearch . (str_contains($backToSearch, '?') ? '&' : '?') .
                       http_build_query(['pick' => $picker['ticket']]) : $backToSearch) ?>"
                   autofocus><?= $showFileSelection ? 'К качеству' : 'Отмена' ?></a>
            </div>
            <?php if ($error !== ''): ?><p class="error" role="alert"><?= h($error) ?></p><?php endif; ?>
            <form method="post" action="<?= GIGA_URL ?>">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="<?= $showFileSelection ? 'download-files' : 'choose-release' ?>">
                <input type="hidden" name="pick" value="<?= h($picker['ticket']) ?>">
                <input type="hidden" name="q" value="<?= h($picker['query']) ?>">
                <input type="hidden" name="series" value="<?= h($picker['series']) ?>">
                <?php if ($showFileSelection): ?>
                    <?php $preview = $picker['preview']; ?>
                    <input type="hidden" name="preview" value="<?= h($preview['nonce']) ?>">
                    <p class="secondary"><?= h(implode(' · ', array_filter([$preview['quality'], $preview['title']]))) ?></p>
                    <?php if (count($preview['files']) === 1): ?>
                        <p class="secondary">В этой раздаче один файл. Скачать отдельную серию можно, если она лежит отдельным файлом.</p>
                    <?php endif; ?>
                    <div class="episode-list">
                        <?php foreach ($preview['files'] as $index => [$name, $size]): ?>
                            <label class="episode-file">
                                <input type="checkbox" name="files[]" value="<?= $index ?>"<?= in_array($index, $preview['selected'], true) ? ' checked' : '' ?>>
                                <span><strong><?= h($name) ?></strong><span class="secondary"><?= h(readableBytes($size)) ?></span></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="episode-actions">
                        <button name="selection" value="checked">Скачать выбранное</button>
                        <?php if (count($preview['files']) > 1): ?><button class="quiet" name="selection" value="all">Скачать все</button><?php endif; ?>
                    </div>
                <?php else: ?>
                <ul class="release-list">
                    <?php foreach ($picker['variants'] as $index => $variant): ?>
                        <?php $wholeSeason = !$picker['is_film'] && seasonRelease($variant['title']); ?>
                        <li class="release">
                            <div class="release-info" id="release-<?= $index ?>">
                                <?php if ($variant['quality'] !== ''): ?><span class="release-quality"><?= h($variant['quality']) ?></span><?php endif; ?>
                                <?php if ($wholeSeason): ?><span class="release-quality">Весь сезон</span><?php endif; ?>
                                <strong class="release-name"><?= h($variant['title'] === '' ? 'Раздача LostFilm' : $variant['title']) ?></strong>
                                <?php if ($variant['description'] !== ''): ?><span class="secondary"><?= h($variant['description']) ?></span><?php endif; ?>
                            </div>
                            <button name="variant" value="<?= $index ?>" aria-describedby="release-<?= $index ?>"><?= $wholeSeason ? 'Эпизоды' : 'Скачать' ?></button>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </form>
        </section>
    </div>
<?php endif; ?>
</html>
