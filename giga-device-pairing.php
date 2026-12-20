<?php
declare(strict_types=1);

define('GIGA_FAMILY_PAIR_COOKIE', defined('GIGA_NATIVE') && GIGA_NATIVE ? 'giganative_pair' : 'gigafamily_pair');
const GIGA_FAMILY_PAIR_STATE = '/tmp/giga-family-pairing';
const GIGA_FAMILY_PAIR_UID = 0;
const GIGA_FAMILY_PAIR_TTL = 600;
const GIGA_FAMILY_PAIR_LIMIT = 12;

function isPrivateFamilyPairFile(array $entry): bool
{
    return ($entry['mode'] & 0170777) === 0100600 &&
        $entry['uid'] === GIGA_FAMILY_PAIR_UID && $entry['nlink'] === 1;
}

function withFamilyPairLock(callable $action, bool $create = false): mixed
{
    clearstatcache(true, GIGA_FAMILY_PAIR_STATE);
    $dir = @lstat(GIGA_FAMILY_PAIR_STATE);
    if ($dir === false && $create) {
        @mkdir(GIGA_FAMILY_PAIR_STATE, 0700);
        clearstatcache(true, GIGA_FAMILY_PAIR_STATE);
        $dir = @lstat(GIGA_FAMILY_PAIR_STATE);
    }
    if ($dir === false || ($dir['mode'] & 0170777) !== 0040700 ||
        $dir['uid'] !== GIGA_FAMILY_PAIR_UID) {
        return null;
    }

    $path = GIGA_FAMILY_PAIR_STATE . '/.lock';
    clearstatcache(true, $path);
    $entry = @lstat($path);
    if ($entry !== false && !isPrivateFamilyPairFile($entry)) {
        return null;
    }
    $mask = umask(0077);
    try {
        $lock = @fopen($path, 'c+b');
    } finally {
        umask($mask);
    }
    if ($lock === false) {
        return null;
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            return null;
        }
        clearstatcache(true, $path);
        $entry = @lstat($path);
        $opened = fstat($lock);
        if ($entry === false || $opened === false || !isPrivateFamilyPairFile($opened) ||
            $entry['dev'] !== $opened['dev'] || $entry['ino'] !== $opened['ino']) {
            return null;
        }
        return $action();
    } finally {
        fclose($lock);
    }
}

function familyPairPath(string $token): string
{
    return GIGA_FAMILY_PAIR_STATE . (GIGA_FAMILY_PAIR_COOKIE === 'giganative_pair' ? '/android-' : '/') . hash('sha256', $token);
}

function familyPairCookiePath(): string
{
    $token = $_COOKIE[GIGA_FAMILY_PAIR_COOKIE] ?? null;
    return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/', $token) === 1
        ? familyPairPath($token) : '';
}

function readFamilyPairRecord(string $path): ?array
{
    clearstatcache(true, $path);
    $entry = @lstat($path);
    if ($entry === false || !isPrivateFamilyPairFile($entry) || $entry['size'] > 256) {
        return null;
    }
    $json = @file_get_contents($path, false, null, 0, 257);
    $record = is_string($json) ? json_decode($json, true) : null;
    if (!is_array($record) || !is_string($record['code'] ?? null) ||
        preg_match('/\A[0-9]{6}\z/', $record['code']) !== 1 ||
        !is_bool($record['approved'] ?? null) || !is_int($record['expires'] ?? null)) {
        return null;
    }
    return ['code' => $record['code'], 'approved' => $record['approved'], 'expires' => $record['expires']];
}

function writeFamilyPairRecord(string $path, array $record): bool
{
    $temporary = @tempnam(GIGA_FAMILY_PAIR_STATE, '.write-');
    if ($temporary === false) {
        return false;
    }
    try {
        if (realpath(dirname($temporary)) !== realpath(GIGA_FAMILY_PAIR_STATE)) {
            return false;
        }
        $entry = @lstat($temporary);
        if ($entry === false || !isPrivateFamilyPairFile($entry)) {
            return false;
        }
        $json = json_encode($record, JSON_THROW_ON_ERROR);
        return @file_put_contents($temporary, $json) === strlen($json) && @rename($temporary, $path);
    } finally {
        if (file_exists($temporary)) {
            @unlink($temporary);
        }
    }
}

function familyPairRecords(): array
{
    $records = [];
    $now = time();
    foreach (@glob(GIGA_FAMILY_PAIR_STATE . '/*', GLOB_NOSORT) ?: [] as $path) {
        if (preg_match('/\A(?:android-)?[a-f0-9]{64}\z/', basename($path)) !== 1) {
            continue;
        }
        $record = readFamilyPairRecord($path);
        if ($record === null) {
            continue;
        }
        if ($record['expires'] <= $now) {
            @unlink($path);
        } else {
            $records[$path] = $record;
        }
    }
    return $records;
}

function familyPairStatus(): ?array
{
    $path = familyPairCookiePath();
    if ($path === '') {
        return null;
    }
    return withFamilyPairLock(static function () use ($path): ?array {
        $record = readFamilyPairRecord($path);
        return $record !== null && $record['expires'] > time() ? $record : null;
    });
}

function familyPairRequest(): array
{
    $request = withFamilyPairLock(static function (): array {
        $records = familyPairRecords();
        $previous = familyPairCookiePath();
        if (isset($records[$previous])) {
            return $records[$previous];
        }
        if (count($records) >= GIGA_FAMILY_PAIR_LIMIT) {
            throw new RuntimeException('Слишком много запросов на подключение. Повторите через несколько минут.');
        }

        $codes = array_column($records, 'code');
        do {
            $code = (string) random_int(100000, 999999);
        } while (in_array($code, $codes, true));

        $token = bin2hex(random_bytes(32));
        $record = ['code' => $code, 'approved' => false, 'expires' => time() + GIGA_FAMILY_PAIR_TTL];
        if (!writeFamilyPairRecord(familyPairPath($token), $record)) {
            throw new RuntimeException('Кинотеатр не смог сохранить запрос на подключение.');
        }
        gigaCookie(GIGA_FAMILY_PAIR_COOKIE, $token, $record['expires']);
        return $record;
    }, true);
    if ($request === null) {
        throw new RuntimeException('Хранилище запросов на подключение недоступно.');
    }
    return $request;
}

function familyPairClaim(callable $remember): bool
{
    $path = familyPairCookiePath();
    if ($path === '') {
        return false;
    }
    return withFamilyPairLock(static function () use ($path, $remember): bool {
        $record = readFamilyPairRecord($path);
        if ($record === null || !$record['approved'] || $record['expires'] <= time()) {
            return false;
        }
        // Consume before invoking the callback so a process failure cannot leave a redeemable token.
        if (!@unlink($path)) {
            return false;
        }
        $remembered = false;
        try {
            $remembered = $remember() === true;
        } finally {
            if (!$remembered) {
                writeFamilyPairRecord($path, $record);
            }
        }
        if ($remembered) {
            gigaCookie(GIGA_FAMILY_PAIR_COOKIE, '', time() - 3600);
        }
        return $remembered;
    }) === true;
}

function familyPairAdmin(): bool
{
    return PHP_SAPI === 'cli' &&
        (!function_exists('posix_geteuid') || posix_geteuid() === GIGA_FAMILY_PAIR_UID);
}

// The shared lock and code uniqueness span both clients. Approval and inspection
// default to the legacy web client, so existing iPhone commands remain scoped.
function familyPairScoped(string $type): array
{
    if (!in_array($type, ['android', 'web'], true)) {
        return [];
    }
    return array_filter(familyPairRecords(), static fn (string $path): bool =>
        str_starts_with(basename($path), 'android-') === ($type === 'android'), ARRAY_FILTER_USE_KEY);
}

function familyPairPending(string $type = 'web'): array
{
    return familyPairAdmin() ? (withFamilyPairLock(static fn (): array => array_values(familyPairScoped($type))) ?? []) : [];
}

function familyPairApprove(string $code, string $type = 'web'): bool
{
    if (!familyPairAdmin() || preg_match('/\A[0-9]{6}\z/', $code) !== 1) {
        return false;
    }
    return withFamilyPairLock(static function () use ($code, $type): bool {
        foreach (familyPairScoped($type) as $path => $record) {
            if (!hash_equals($record['code'], $code)) {
                continue;
            }
            if ($record['approved']) {
                return true;
            }
            $record['approved'] = true;
            return writeFamilyPairRecord($path, $record);
        }
        return false;
    }) === true;
}
