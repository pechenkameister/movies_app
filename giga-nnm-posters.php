<?php
declare(strict_types=1);

function nnmSearchPosterPages(array $paths): array
{
    $multi = curl_multi_init();
    $handles = $bodies = $pages = [];
    foreach ($paths as $key => $path) {
        $handle = curl_init(NNM_HOME . $path);
        $bodies[$key] = '';
        curl_setopt_array($handle, [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT_MS => 1200,
            CURLOPT_TIMEOUT_MS => 2200,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => 'Giga Films',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $piece) use (&$bodies, $key): int {
                if (strlen($bodies[$key]) + strlen($piece) > 393216) {
                    return 0;
                }
                $bodies[$key] .= $piece;
                return strlen($piece);
            },
        ]);
        if (curl_multi_add_handle($multi, $handle) === CURLM_OK) {
            $handles[$key] = $handle;
        }
    }

    do {
        $status = curl_multi_exec($multi, $running);
        if ($status === CURLM_OK && $running > 0) {
            if (curl_multi_select($multi, 0.1) === -1) {
                usleep(1000);
            }
        }
    } while ($status === CURLM_OK && $running > 0);

    while (($completed = curl_multi_info_read($multi)) !== false) {
        $handle = $completed['handle'];
        if ($completed['result'] !== CURLE_OK || curl_getinfo($handle, CURLINFO_HTTP_CODE) !== 200) {
            continue;
        }
        $key = array_search($handle, $handles, true);
        if ($key === false || $bodies[$key] === '') {
            continue;
        }
        $pages[$key] = trackerHtml($bodies[$key]);
    }
    foreach ($handles as $handle) {
        curl_multi_remove_handle($multi, $handle);
    }
    return $pages;
}

function nnmPortalSearchPosters(DOMXPath $page): array
{
    $posters = [];
    $prefix = NNM_POSTER_ORIGIN . '/forum/image.php?link=';
    foreach ($page->query('//a[starts-with(@href,"viewtopic.php?t=")]/var[contains(concat(" ",normalize-space(@class)," ")," portalImg ")]') as $image) {
        $topicLink = $image->parentNode->getAttribute('href');
        if (!preg_match('/^viewtopic\.php\?t=([1-9]\d{0,11})$/D', $topicLink, $match)) {
            continue;
        }
        $url = trim($image->getAttribute('title'));
        if (strlen($url) <= 2048 && str_starts_with($url, $prefix) &&
            preg_match('~^(?:https?:)?//[^\s#]+$~iD', rawurldecode(substr($url, strlen($prefix)))) === 1) {
            $posters[$match[1]] = $url;
        }
    }
    return $posters;
}

function nnmWithSearchPosters(string $query, array $hits): array
{
    if ($hits === []) {
        return [];
    }
    // The tracker table takes UTF-8; the site's portal search takes CP1251.
    $portalQuery = rawurlencode(mb_convert_encoding($query, 'Windows-1251', 'UTF-8'));
    $portal = nnmSearchPosterPages(['portal' => '/forum/portal.php?q=' . $portalQuery . '&w=title']);
    $posters = isset($portal['portal']) ? nnmPortalSearchPosters($portal['portal']) : [];
    $fallback = [];
    foreach ($hits as $hit) {
        $id = $hit['topic'];
        if (!isset($posters[$id]) && nnmId($id)) {
            $fallback[$id] = '/forum/viewtopic.php?t=' . $id;
            if (count($fallback) === 4) {
                break;
            }
        }
    }
    foreach (nnmSearchPosterPages($fallback) as $id => $page) {
        $post = $page->query('(//div[contains(concat(" ",normalize-space(@class)," ")," postbody ")])[1]')->item(0);
        if ($post instanceof DOMElement) {
            $posters[$id] = nnmPosterUrl($page, $post);
        }
    }
    foreach ($hits as &$hit) {
        $hit['poster'] = $posters[$hit['topic']] ?? '';
    }
    unset($hit);
    return $hits;
}
