<?php
declare(strict_types=1);

const RT_HOME = 'https://rutracker.org';
const RT_POSTER_ORIGINS = [
    'https://i.imgur.com',
    'https://i.ibb.co',
    'https://i122.fastpic.org',
    'https://i123.fastpic.org',
    'https://i124.fastpic.org',
    'https://i1.imageban.ru',
    'https://i2.imageban.ru',
    'https://i3.imageban.ru',
    'https://i4.imageban.ru',
    'https://i5.imageban.ru',
    'https://i6.imageban.ru',
    'https://st.kp.yandex.net',
    'https://avatars.mds.yandex.net',
];

final class RuTrackerChallenge extends RuntimeException {}
final class RuTrackerLoginRequired extends RuntimeException {}

function rtId(string $value): bool
{
    return preg_match('/^[1-9]\d{0,11}$/D', $value) === 1;
}

function rtSearchUrl(string $query): string
{
    return RT_HOME . '/forum/tracker.php?nm=' . rawurlencode(mb_convert_encoding($query, 'Windows-1251', 'UTF-8'));
}

function rtHandle(string $url, ?array $form, array &$response, int $timeout = 12000, int $limit = LF_BYTE_LIMIT): CurlHandle
{
    global $gigaSession;
    if (preg_match('~^https://rutracker\.org/forum/(?:tracker|viewtopic|dl|login|index)\.php(?:\?[^#\s]+)?$~D', $url) !== 1) {
        throw new RuntimeException('Выберите раздачу RuTracker.');
    }

    $handle = curl_init($url);
    $response = ['body' => '', 'location' => '', 'challenge' => false];
    curl_setopt_array($handle, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT_MS => min(5000, $timeout),
        CURLOPT_TIMEOUT_MS => $timeout,
        CURLOPT_ENCODING => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_COOKIEFILE => '',
        CURLOPT_USERAGENT => 'Giga Films',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$response): int {
            if (strncasecmp($line, 'cf-mitigated:', 13) === 0) {
                $response['challenge'] = strcasecmp(trim(substr($line, 13)), 'challenge') === 0;
            } elseif (strncasecmp($line, 'location:', 9) === 0) {
                $response['location'] = trim(substr($line, 9));
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $piece) use (&$response, $limit): int {
            if (strlen($response['body']) + strlen($piece) > $limit) {
                return 0;
            }
            $response['body'] .= $piece;
            return strlen($piece);
        },
    ]);
    foreach ($gigaSession['rt_cookies'] ?? [] as $cookie) {
        curl_setopt($handle, CURLOPT_COOKIELIST, $cookie);
    }
    if ($form !== null) {
        $fields = array_map(static fn (string $value): string => mb_convert_encoding($value, 'Windows-1251', 'UTF-8'), $form);
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($fields, '', '&'),
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', 'Origin: ' . RT_HOME],
            CURLOPT_REFERER => RT_HOME . '/forum/index.php',
        ]);
    }
    return $handle;
}

function rtRequest(string $url, ?array $form = null): array
{
    global $gigaSession;
    $response = [];
    $handle = rtHandle($url, $form, $response);
    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    $type = strtolower(trim(explode(';', (string) curl_getinfo($handle, CURLINFO_CONTENT_TYPE), 2)[0]));
    $cookies = curl_getinfo($handle, CURLINFO_COOKIELIST);
    unset($handle);

    if ($response['challenge']) {
        throw new RuTrackerChallenge('Cloudflare отклоняет автоматические запросы к RuTracker с роутера. Для поиска сейчас доступны LostFilm и NNMClub.');
    }
    if ($ok === false || $status === 0) {
        throw new RuntimeException('Роутер не получил ответ от RuTracker. Попробуйте ещё раз.');
    }
    if ($status === 401 || preg_match('~(?:^|/)login\.php(?:[?#]|$)~', $response['location']) === 1) {
        throw new RuTrackerLoginRequired('Войдите в RuTracker для этого действия.');
    }
    if ($status >= 400) {
        throw new RuntimeException('RuTracker вернул ошибку HTTP ' . $status . '.');
    }
    if (is_array($cookies)) {
        $gigaSession['rt_cookies'] = array_slice($cookies, 0, 20);
    }
    return [$response['body'], $status, $type];
}

function rtHtml(string $html): DOMXPath
{
    return trackerHtml($html);
}

function rtLogin(string $user, string $password): void
{
    global $gigaSession;
    if ($user === '' || strlen($user) > 160 || $password === '' || strlen($password) > 512) {
        throw new RuTrackerLoginRequired('Введите имя пользователя и пароль RuTracker.');
    }
    foreach ([$user, $password] as $value) {
        if (mb_convert_encoding(mb_convert_encoding($value, 'Windows-1251', 'UTF-8'), 'UTF-8', 'Windows-1251') !== $value) {
            throw new RuTrackerLoginRequired('RuTracker не поддерживает один из символов в имени пользователя или пароле.');
        }
    }
    unset($gigaSession['rt_cookies']);
    [$body] = rtRequest(RT_HOME . '/forum/login.php');
    if (preg_match('/(?:name|id)\s*=\s*["\'](?:cap_code|cap_sid|captcha)["\']/i', $body)) {
        throw new RuTrackerChallenge('RuTracker требует дополнительную проверку при входе. Для поиска сейчас доступны LostFilm и NNMClub.');
    }
    [$body, $status] = rtRequest(RT_HOME . '/forum/login.php', [
        'login_username' => $user,
        'login_password' => $password,
        'login' => 'вход',
    ]);
    if (in_array($status, [302, 303], true)) {
        [$body] = rtRequest(RT_HOME . '/forum/index.php');
    }
    $page = rtHtml($body);
    if ($page->query('//*[@id="logged-in-username" or @id="logged-in-as-uname" or
        contains(concat(" ",normalize-space(@class)," ")," logged-in-username ") or
        contains(concat(" ",normalize-space(@class)," ")," logged-in-as-uname ")]')->length !== 0) {
        return;
    }
    unset($gigaSession['rt_cookies']);
    if ($page->query('//input[@name="cap_code" or @name="cap_sid" or @name="captcha"]')->length !== 0) {
        throw new RuTrackerChallenge('RuTracker требует дополнительную проверку при входе. Для поиска сейчас доступны LostFilm и NNMClub.');
    }
    throw new RuTrackerLoginRequired('RuTracker не принял вход. Проверьте имя пользователя и пароль.');
}

function rtSearch(string $query): array
{
    [$body] = rtRequest(rtSearchUrl($query));
    return rtSearchPosters(rtSearchRows(rtHtml($body)));
}

function rtSearchPosters(array $hits): array
{
    $candidates = array_filter(array_slice($hits, 0, 8, true), static fn (array $hit): bool => $hit['poster'] === '');
    if ($candidates === []) {
        return $hits;
    }

    $responses = $handles = $finished = [];
    $multi = curl_multi_init();
    foreach ($candidates as $key => $hit) {
        $responses[$key] = [];
        $handle = rtHandle(RT_HOME . '/forum/viewtopic.php?t=' . $hit['topic'], null, $responses[$key], 2200, 524288);
        $handles[$key] = $handle;
        curl_multi_add_handle($multi, $handle);
    }
    do {
        $status = curl_multi_exec($multi, $running);
        while (($info = curl_multi_info_read($multi)) !== false) {
            $finished[spl_object_id($info['handle'])] = $info['result'] === CURLE_OK;
        }
        if ($status !== CURLM_OK || !$running || in_array(true, array_column($responses, 'challenge'), true)) {
            break;
        }
        if (curl_multi_select($multi, 0.1) === -1) {
            usleep(10000);
        }
    } while (true);

    foreach ($handles as $key => $handle) {
        curl_multi_remove_handle($multi, $handle);
        if (empty($finished[spl_object_id($handle)]) || $responses[$key]['challenge'] ||
            (int) curl_getinfo($handle, CURLINFO_HTTP_CODE) !== 200) {
            continue;
        }
        try {
            $detail = rtTopicData(rtHtml($responses[$key]['body']), $hits[$key]['topic']);
            $hits[$key]['poster'] = $detail['poster'];
        } catch (RuntimeException) {
            // A thumbnail must not hide a matching search result.
        }
    }
    return $hits;
}

function rtSearchRows(DOMXPath $page): array
{
    $table = $page->query('//table[@id="tor-tbl"]')->item(0);
    if ($table === null && $page->query('//form[@id="login-form-full"]')->length !== 0) {
        throw new RuTrackerLoginRequired('RuTracker просит войти для поиска.');
    }
    if ($table === null && preg_match('/ничего не найдено|результатов поиска:\h*0/iu', $page->document->textContent) !== 1) {
        throw new RuntimeException('RuTracker вернул неожиданную страницу поиска.');
    }
    if ($table === null) {
        return [];
    }

    $hits = [];
    foreach ($page->query('.//tr[.//a[@data-topic_id]]', $table) as $row) {
        $titleNode = $page->query('(.//a[@data-topic_id])[1]', $row)->item(0);
        $id = $titleNode->getAttribute('data-topic_id');
        $title = trim($titleNode->textContent);
        $category = trim($page->evaluate('string((.//td[contains(concat(" ",normalize-space(@class)," ")," f-name-col ")]//a)[1])', $row));
        if (!rtId($id) || $title === '' || isset($hits[$id]) ||
            ($category !== '' && preg_match('/кино|фильм|сериал|аниме|телепередач|телешоу|документал|театр|видео|мульт/iu', $category) !== 1)) {
            continue;
        }
        $size = $page->evaluate('string((.//td[contains(concat(" ",normalize-space(@class)," ")," tor-size ")])[1]/@data-ts_text)', $row);
        $seeds = trim($page->evaluate('string((.//td[contains(concat(" ",normalize-space(@class)," ")," seedmed ")]//b)[1])', $row));
        $hits[$id] = [
            'title' => $title,
            'topic' => $id,
            'id' => $id,
            'details' => implode(' · ', array_filter([
                $category,
                ctype_digit($size) ? readableBytes((int) $size) : '',
                ctype_digit($seeds) ? 'Сиды: ' . $seeds : '',
            ])),
            'poster' => rtPosterUrl($page, $row),
        ];
        if (count($hits) === 25) {
            break;
        }
    }
    return array_values($hits);
}

function rtTopicDetails(string $topic): array
{
    if (!rtId($topic)) {
        throw new RuntimeException('Выберите раздачу RuTracker.');
    }
    [$body] = rtRequest(RT_HOME . '/forum/viewtopic.php?t=' . $topic);
    return rtTopicData(rtHtml($body), $topic);
}

function rtTopicData(DOMXPath $page, string $topic): array
{
    $title = trim($page->evaluate('string((//h1[@id="topic-title" or contains(concat(" ",normalize-space(@class)," ")," maintitle ")])[1])'));
    $post = $page->query('(//*[contains(concat(" ",normalize-space(@class)," ")," post_body ")])[1]')->item(0);
    if ($title === '' || !$post instanceof DOMElement) {
        if ($page->query('//form[@id="login-form-full"]')->length !== 0) {
            throw new RuTrackerLoginRequired('Войдите в RuTracker для просмотра раздачи.');
        }
        throw new RuntimeException('RuTracker не открыл тему раздачи.');
    }

    $markup = $page->document->saveHTML($post) ?: '';
    $markup = preg_replace('~<(script|style)\b[^>]*>.*?</\1>~is', '', $markup) ?? '';
    $markup = preg_replace('~<(?:br\b[^>]*|/?hr\b[^>]*|/(?:div|p|tr|li)\s*)>~i', "\n", $markup) ?? '';
    $text = html_entity_decode(strip_tags($markup), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\h+/u', ' ', $text) ?? '';
    $text = preg_replace('/^ +| +$/m', '', $text) ?? '';

    $synopsis = '';
    if (preg_match('/^(?:описание(?:\h+(?:фильма|сериала|серии))?|сюжет|о\h+(?:фильме|сериале))\h*:\h*\n*([^\n][\s\S]*?)(?=\n(?:\n|(?:качество|видео|аудио|битрейт[^:\n]*|скриншоты|контейнер|субтитры|перевод|продолжительность)[^:\n]*:)|\z)/imu',
        $text, $match)) {
        $synopsis = mb_strimwidth(trim($match[1]), 0, 1800, '…', 'UTF-8');
    }
    $size = trim(preg_replace('/\h+/u', ' ', $page->evaluate('string((//*[@id="tor-size-humn"])[1])')) ?? '');

    return [
        'title' => $title,
        'synopsis' => $synopsis,
        'size' => strtr($size, ['.' => ',', 'KB' => 'КБ', 'MB' => 'МБ', 'GB' => 'ГБ', 'TB' => 'ТБ']),
        'bitrate' => nnmVideoBitrate($text),
        'poster' => rtPosterUrl($page, $post),
        'id' => $topic,
    ];
}

function rtPosterUrl(DOMXPath $page, DOMElement $node): string
{
    $posters = $page->query(
        './/*[self::var or self::img][contains(concat(" ",normalize-space(@class)," ")," postImgAligned ") or contains(concat(" ",normalize-space(@class)," ")," poster ") or @alt="Постер"]',
        $node
    );
    foreach ($posters as $poster) {
        foreach (['title', 'data-src', 'src'] as $attribute) {
            $url = trim($poster->getAttribute($attribute));
            if (str_starts_with($url, '//')) {
                $url = 'https:' . $url;
            } elseif (str_starts_with($url, 'http://')) {
                $url = 'https://' . substr($url, 7);
            }
            if (strlen($url) > 2048 || preg_match('~^https://[a-z0-9.-]+/[^#\s]+$~iD', $url) !== 1) {
                continue;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            $path = (string) parse_url($url, PHP_URL_PATH);
            if (in_array('https://' . $host, RT_POSTER_ORIGINS, true) &&
                preg_match('/\.(?:jpe?g|png|webp|avif)$/iD', $path) === 1) {
                return $url;
            }
        }
    }
    return '';
}

function rtTorrent(string $id): string
{
    if (!rtId($id)) {
        throw new RuntimeException('Выберите раздачу RuTracker.');
    }
    [$body, $status, $type] = rtRequest(RT_HOME . '/forum/dl.php?t=' . $id, []);
    if ($type === 'text/html') {
        throw new RuTrackerLoginRequired('Войдите в RuTracker, чтобы получить файл раздачи.');
    }
    if ($status !== 200 || !in_array($type, ['application/x-bittorrent', 'application/octet-stream'], true) ||
        !str_starts_with($body, 'd') || !str_ends_with($body, 'e')) {
        throw new RuntimeException('RuTracker не выдал файл раздачи. Откройте тему на сайте.');
    }
    return $body;
}
