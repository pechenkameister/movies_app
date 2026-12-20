<?php
declare(strict_types=1);

// Only the family entry point can opt into this representation. Session, pairing,
// CSRF, torrent and deletion decisions stay in the shared controller.
if (!defined('GIGA_FAMILY_ENTRY') || !defined('GIGA_NATIVE') || !GIGA_NATIVE) {
    http_response_code(404);
    exit;
}

function nativeReply(string $status, array $fields = [], int $http = 200): never
{
    global $gigaSession;
    $csrf = !empty($gigaSession['family_access']) ? $gigaSession['csrf'] : familyLoginToken();
    $json = json_encode(['status' => $status, 'csrf' => $csrf] + $fields,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Giga-Native: 3');
    echo $json;
    exit;
}

function nativePairRequired(?array $pair = null, int $http = 200): never
{
    nativeReply('pair-required', $pair === null ? [] : [
        'code' => $pair['code'], 'approved' => $pair['approved'], 'expires' => $pair['expires'],
    ], $http);
}

function nativeCatalogItem(array $item): array
{
    // Older, still-valid catalog cache entries may predate the rating field.
    return array_intersect_key($item, array_flip([
        'id', 'type', 'title', 'original_title', 'year', 'poster', 'synopsis', 'rating',
    ])) + ['rating' => ''];
}

function nativeRead(string $action, string $query, string $type, string $id, string $sort, string $dir): never
{
    switch ($action) {
        case 'session':
            nativeReply('ready');
        case 'search':
            nativeReply('ok', ['items' => array_map('nativeCatalogItem', catalogSearchCached($query))]);
        case 'details':
            if ($id === '') {
                throw new RuntimeException('Выберите фильм или сериал из каталога.');
            }
            $bundle = catalogTitleCached($type, $id);
            $publicFields = array_flip(['id', 'title', 'tracker', 'size', 'quality', 'resolution', 'seeds']);
            $releases = [];
            foreach (catalogOrderedReleases($bundle['releases'], $sort, $dir) as $release) {
                $releases[] = array_intersect_key($release, $publicFields);
            }
            nativeReply('ok', ['item' => nativeCatalogItem($bundle['item']), 'releases' => $releases]);
        case 'downloads':
            nativeReply('ok', ['torrents' => array_map('downloadCard', transmissionTorrents())]);
        case 'files':
            if (!transmissionAvailable()) {
                throw new TransmissionLoginRequired();
            }
            if (!is_dir(GIGA_MOVIES)) {
                throw new RuntimeException('Папка с фильмами недоступна. Проверьте подключение USB-диска.');
            }
            nativeReply('ok', ['files' => array_map(
                static fn (array $file): array => ['name' => $file[0], 'size' => $file[1]], localVideos()
            )]);
        default:
            throw new RuntimeException('Неизвестный запрос к кинотеатру.');
    }
}

function nativeSelection(array $picker): never
{
    $files = [];
    foreach ($picker['preview']['files'] as $index => [$name, $size]) {
        // Keep the original torrent index, even when ignored files create gaps.
        $files[] = ['index' => $index, 'name' => $name, 'size' => $size];
    }
    nativeReply('select-files', [
        'pick' => $picker['ticket'], 'preview' => $picker['preview']['nonce'], 'files' => $files,
    ]);
}
