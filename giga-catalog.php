<?php
declare(strict_types=1);

const CATALOG_TMDB_API = 'https://api.themoviedb.org/3';
const CATALOG_TMDB_IMAGES = 'https://image.tmdb.org';
const CATALOG_JACRED_API = 'https://jacred.su';
const CATALOG_RELEASE_LIMIT = 60;

/**
 * Fetch a bounded JSON response over HTTPS. No redirects can receive credentials.
 */
function catalogFetch(string $endpoint, array $params, array $headers, string $service): array
{
    $url = $endpoint;
    if ($params !== []) {
        $url .= '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    $handle = curl_init($url);
    if ($handle === false) {
        throw new RuntimeException('Не удалось подключиться к ' . $service . '.');
    }
    $body = '';
    curl_setopt_array($handle, [
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_CONNECTTIMEOUT_MS => 3500,
        CURLOPT_TIMEOUT_MS => 8500,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Kino Giga',
        CURLOPT_HTTPHEADER => array_merge(['Accept: application/json'], $headers),
        CURLOPT_WRITEFUNCTION => static function ($handle, string $piece) use (&$body): int {
            if (strlen($body) + strlen($piece) > 2097152) {
                return 0;
            }
            $body .= $piece;
            return strlen($piece);
        },
    ]);
    $caBundle = ini_get('curl.cainfo');
    if (is_string($caBundle) && $caBundle !== '') {
        curl_setopt($handle, CURLOPT_CAINFO, $caBundle);
    }

    $ok = curl_exec($handle);
    $status = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
    unset($handle);

    if ($status === 401 || $status === 403) {
        throw new RuntimeException($service . ' отклонил запрос. Проверьте доступ и ключ в настройках.');
    }
    if ($status === 404 && $service === 'TMDB') {
        throw new RuntimeException('Карточка не найдена в TMDB.');
    }
    if ($status === 429) {
        throw new RuntimeException($service . ' получил слишком много запросов. Попробуйте чуть позже.');
    }
    if ($ok === false || $status !== 200) {
        throw new RuntimeException('Не удалось получить ответ от ' . $service . '. Попробуйте ещё раз.');
    }

    try {
        $decoded = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new RuntimeException($service . ' вернул неожиданный ответ.');
    }
    if (!is_array($decoded)) {
        throw new RuntimeException($service . ' вернул неожиданный ответ.');
    }
    return $decoded;
}

function catalogTmdbHeaders(string $token): array
{
    if ($token === '') {
        throw new RuntimeException('Добавьте ключ TMDB в настройках каталога.');
    }
    if (preg_match('#^[A-Za-z0-9._~+\/=-]{1,2048}$#D', $token) !== 1) {
        throw new RuntimeException('Проверьте формат ключа TMDB.');
    }
    return ['Authorization: Bearer ' . $token];
}

function catalogSearch(string $query, string $tmdbToken): array
{
    $query = trim($query);
    if ($query === '') {
        return [];
    }

    $data = catalogFetch(CATALOG_TMDB_API . '/search/multi', [
        'query' => mb_substr($query, 0, 120, 'UTF-8'),
        'language' => 'ru-RU',
        'include_adult' => 'false',
    ], catalogTmdbHeaders($tmdbToken), 'TMDB');
    return catalogTmdbSearchItems($data);
}

function catalogTmdbSearchItems(array $data): array
{
    $rows = $data['results'] ?? null;
    if (!is_array($rows) || !array_is_list($rows)) {
        throw new RuntimeException('TMDB вернул неожиданный список результатов.');
    }

    $items = [];
    foreach ($rows as $row) {
        if (!is_array($row) || !is_string($row['media_type'] ?? null)) {
            continue;
        }
        $item = catalogTmdbItem($row, $row['media_type']);
        if ($item === null) {
            continue;
        }
        $item['synopsis'] = mb_strimwidth($item['synopsis'], 0, 420, '…', 'UTF-8');
        $key = $item['type'] . ':' . $item['id'];
        $items[$key] ??= $item;
        if (count($items) === 16) {
            break;
        }
    }
    return array_values($items);
}

function catalogDetails(string $type, string $id, string $tmdbToken): array
{
    if (!in_array($type, ['movie', 'tv'], true) || preg_match('/^[1-9][0-9]{0,9}$/D', $id) !== 1) {
        throw new RuntimeException('Выберите фильм или сериал из каталога.');
    }

    $data = catalogFetch(CATALOG_TMDB_API . '/' . $type . '/' . $id, [
        'language' => 'ru-RU',
    ], catalogTmdbHeaders($tmdbToken), 'TMDB');
    $item = catalogTmdbItem($data, $type);
    if ($item === null || $item['id'] !== $id) {
        throw new RuntimeException('Карточка не найдена в TMDB.');
    }
    return $item;
}

function catalogTmdbItem(array $row, string $type): ?array
{
    if (!in_array($type, ['movie', 'tv'], true) || ($row['adult'] ?? false) === true) {
        return null;
    }
    $rawId = $row['id'] ?? null;
    if ((!is_int($rawId) && !is_string($rawId)) || preg_match('/^[1-9][0-9]{0,9}$/D', (string) $rawId) !== 1) {
        return null;
    }

    $movie = $type === 'movie';
    $title = catalogText($row[$movie ? 'title' : 'name'] ?? '', 240);
    $original = catalogText($row[$movie ? 'original_title' : 'original_name'] ?? '', 240);
    $title = $title === '' ? $original : $title;
    if ($title === '') {
        return null;
    }
    $date = catalogText($row[$movie ? 'release_date' : 'first_air_date'] ?? '', 10);
    $year = preg_match('/^([1-9][0-9]{3})-[0-9]{2}-[0-9]{2}$/D', $date, $matches) === 1 ? $matches[1] : '';

    $path = $row['poster_path'] ?? null;
    $poster = is_string($path) && preg_match('~^/[A-Za-z0-9_-]{1,120}\.(?:jpg|jpeg|png|webp)$~iD', $path) === 1
        ? CATALOG_TMDB_IMAGES . '/t/p/w500' . $path
        : '';

    $rating = $row['vote_average'] ?? 0;
    return [
        'id' => (string) $rawId,
        'rating' => is_numeric($rating) && $rating > 0 && $rating <= 10
            ? number_format((float) $rating, 1, ',', '') : '',
        'type' => $type,
        'title' => $title,
        'original_title' => $original,
        'year' => $year,
        'poster' => $poster,
        'synopsis' => catalogText($row['overview'] ?? '', 2600),
    ];
}

function catalogText(mixed $value, int $maxLength): string
{
    if (!is_string($value)) {
        return '';
    }
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value) ?? '';
    return mb_substr(trim($value), 0, $maxLength, 'UTF-8');
}

function catalogReleases(array $item, string $jacredKey = ''): array
{
    $title = catalogText($item['title'] ?? '', 240);
    $original = catalogText($item['original_title'] ?? '', 240);
    $type = $item['type'] ?? '';
    $year = $item['year'] ?? '';
    if ($title === '' || !in_array($type, ['movie', 'tv'], true)) {
        throw new RuntimeException('Выберите фильм или сериал из каталога.');
    }
    $year = is_string($year) && preg_match('/^[1-9][0-9]{3}$/D', $year) === 1 ? (int) $year : 0;

    if ($jacredKey !== '' && preg_match('/^[!-~]{1,512}$/D', $jacredKey) !== 1) {
        throw new RuntimeException('Проверьте формат ключа JacRed.');
    }
    $headers = $jacredKey === '' ? [] : ['X-Api-Key: ' . $jacredKey];
    $data = catalogFetch(CATALOG_JACRED_API . '/api/v2.0/indexers/all/results', [
        'title' => $title,
        'title_original' => $original === '' ? $title : $original,
        'year' => $year,
        'is_serial' => $type === 'tv' ? 1 : 0,
    ], $headers, 'JacRed');
    return catalogReleaseItems($data, $type === 'movie' ? $year : 0);
}

function catalogReleaseItems(array $data, int $year): array
{
    $rows = $data['Results'] ?? null;
    if (!is_array($rows) || !array_is_list($rows)) {
        throw new RuntimeException('JacRed вернул неожиданный список раздач.');
    }
    $releases = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $info = is_array($row['info'] ?? null) ? $row['info'] : [];
        $releaseYear = catalogNonnegativeInt($info['relased'] ?? 0);
        if ($year !== 0 && $releaseYear !== 0 && $releaseYear !== $year) {
            continue;
        }

        $title = catalogText($row['Title'] ?? '', 280);
        $magnet = catalogPublicMagnet($row['MagnetUri'] ?? null);
        if ($title === '' || $magnet === null) {
            continue;
        }
        [$id, $url] = $magnet;
        $seeds = catalogNonnegativeInt($row['Seeders'] ?? 0);
        if (isset($releases[$id]) && $releases[$id]['seeds'] >= $seeds) {
            continue;
        }
        [$resolution, $quality] = catalogResolution($info['quality'] ?? null, $title);
        [$topicSource, $topicId] = catalogReleaseTopic($row['Details'] ?? null);
        $releases[$id] = [
            'id' => $id,
            'title' => $title,
            'tracker' => catalogText($row['Tracker'] ?? '', 100),
            'size' => catalogNonnegativeInt($row['Size'] ?? 0),
            'seeds' => $seeds,
            'quality' => $quality,
            'resolution' => $resolution,
            'magnet' => $url,
            'topic_source' => $topicSource,
            'topic_id' => $topicId,
        ];
    }
    // Keep the first page of every order in one cache entry.
    $cached = [];
    foreach (['seeds', 'size', 'quality'] as $sort) {
        $cached += catalogOrderedReleases($releases, $sort, 'desc') + catalogOrderedReleases($releases, $sort, 'asc');
    }
    return array_values($cached);
}

function catalogResolution(mixed $value, string $title): array
{
    $height = catalogNonnegativeInt($value);
    if ($height > 0 && $height <= 99999) {
        return [$height, match ($height) { 2160 => '4K', 4320 => '8K', default => $height . 'p' }];
    }
    $label = is_string($value) ? $value . ' ' . $title : $title;
    if (preg_match('/(?<![\p{L}\d])([1-9][0-9]{0,4})([piр])(?![\p{L}\d])/iu', $label, $match) === 1) {
        return [(int) $match[1], $match[1] . (strtolower($match[2]) === 'i' ? 'i' : 'p')];
    }
    if (preg_match('/(?<![\p{L}\d])([1-9][0-9]?(?:[.,][0-9]{1,2})?)[kк](?![\p{L}\d])/iu', $label, $match) === 1) {
        $width = str_replace(',', '.', $match[1]);
        // K names describe the width. Use the nominal 16:9 height for ordering.
        return [(int) round((float) $width * 540), $width . 'K'];
    }
    if (preg_match('/(?<![\p{L}\d])[1-9][0-9]{2,4}\s*[x×х]\s*([1-9][0-9]{1,4})(?![\p{L}\d])/iu', $label, $match) === 1) {
        return [(int) $match[1], $match[0]];
    }
    if (preg_match('/(?<![\p{L}\d])(FUHD|UHD|Ultra[ .-]*HD|W?QHD|FHD|Full[ .-]*HD|HD(?:[ .-]*Ready)?|SD)(?![\p{L}\d])/iu',
        $label, $match) === 1) {
        $name = strtoupper(str_replace([' ', '.', '-'], '', $match[1]));
        return [match ($name) {
            'FUHD' => 4320,
            'UHD', 'ULTRAHD' => 2160,
            'WQHD', 'QHD' => 1440,
            'FHD', 'FULLHD' => 1080,
            'HD', 'HDREADY' => 720,
            default => 480,
        }, $match[1]];
    }
    return [0, ''];
}

function catalogOrderedReleases(array $releases, string $sort, string $direction = 'desc'): array
{
    $field = match ($sort) {
        'quality' => 'resolution',
        'size' => 'size',
        default => 'seeds',
    };
    uasort($releases, static function (array $a, array $b) use ($field, $direction): int {
        $left = $a[$field];
        $right = $b[$field];
        if ($field !== 'seeds' && ($left === 0 || $right === 0)) {
            $knownFirst = ($right > 0) <=> ($left > 0);
            if ($knownFirst !== 0) {
                return $knownFirst;
            }
        }
        return ($direction === 'asc' ? ($left <=> $right) : ($right <=> $left))
            ?: ($b['seeds'] <=> $a['seeds']) ?: ($b['size'] <=> $a['size']);
    });
    return array_slice($releases, 0, CATALOG_RELEASE_LIMIT, true);
}

function catalogReleaseTopic(mixed $value): array
{
    if (!is_string($value) || strlen($value) > 1024 || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
        return ['', ''];
    }
    $parts = parse_url($value);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' ||
        isset($parts['user']) || isset($parts['pass']) || isset($parts['port']) ||
        ($parts['path'] ?? '') !== '/forum/viewtopic.php' ||
        preg_match('/^t=([1-9][0-9]{0,11})$/D', $parts['query'] ?? '', $matches) !== 1) {
        return ['', ''];
    }
    $source = match (strtolower($parts['host'] ?? '')) {
        'nnmclub.to', 'www.nnmclub.to' => 'nnmclub',
        'rutracker.org', 'www.rutracker.org', 'rutracker.net', 'www.rutracker.net' => 'rutracker',
        default => '',
    };
    return $source === '' ? ['', ''] : [$source, $matches[1]];
}

function catalogNonnegativeInt(mixed $value): int
{
    if (is_int($value)) {
        return max(0, $value);
    }
    if (!is_string($value) || preg_match('/^[0-9]{1,19}$/D', $value) !== 1) {
        return 0;
    }
    $digits = ltrim($value, '0');
    $limit = (string) PHP_INT_MAX;
    if (strlen($digits) > strlen($limit) ||
        (strlen($digits) === strlen($limit) && strcmp($digits, $limit) > 0)) {
        return 0;
    }
    return (int) $digits;
}

/**
 * Rebuild the URI from the infohash and approved stateless tracker addresses.
 * User credentials, local network URLs and arbitrary web seeds do not propagate.
 */
function catalogPublicMagnet(mixed $value): ?array
{
    if (!is_string($value) || strlen($value) > 8192 || !str_starts_with($value, 'magnet:?') ||
        preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
        return null;
    }

    $hash = null;
    $trackers = [];
    foreach (explode('&', substr($value, 8)) as $field) {
        [$name, $encoded] = array_pad(explode('=', $field, 2), 2, '');
        $decoded = rawurldecode($encoded);
        if ($name === 'xt' && preg_match('/^urn:btih:([0-9a-f]{40}|[a-z2-7]{32})$/iD', $decoded, $matches) === 1) {
            $nextHash = catalogInfohash($matches[1]);
            if ($hash !== null && $hash !== $nextHash) {
                return null;
            }
            $hash = $nextHash;
        } elseif ($name === 'tr' && preg_match(
            '~^(?:https?://bt[0-9]{0,2}\.t-ru\.org/ann\?magnet|udp://opentor\.net:6969(?:/announce|/)?)$~iD',
            $decoded
        ) === 1) {
            $trackers[strtolower($decoded)] = true;
        }
    }
    if ($hash === null) {
        return null;
    }

    $magnet = 'magnet:?xt=urn:btih:' . $hash;
    foreach (array_slice(array_keys($trackers), 0, 4) as $tracker) {
        $magnet .= '&tr=' . rawurlencode($tracker);
    }
    return [$hash, $magnet];
}

function catalogInfohash(string $value): string
{
    if (strlen($value) === 40) {
        return strtolower($value);
    }
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = $count = 0;
    $bytes = '';
    foreach (str_split(strtoupper($value)) as $character) {
        $bits = ($bits << 5) | strpos($alphabet, $character);
        $count += 5;
        if ($count >= 8) {
            $count -= 8;
            $bytes .= chr(($bits >> $count) & 255);
            $bits &= (1 << $count) - 1;
        }
    }
    return bin2hex($bytes);
}
