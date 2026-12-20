<?php
declare(strict_types=1);

define('GIGA_FAMILY_DEVICE_COOKIE', defined('GIGA_NATIVE') && GIGA_NATIVE ? 'giganative_device' : 'gigafamily_device');
const GIGA_FAMILY_DEVICE_STATE = '/opt/var/lib/giga-family-devices';
const GIGA_FAMILY_DEVICE_COOKIE_TTL = 400 * 86400;

function familyDevicePresented(): bool
{
    return array_key_exists(GIGA_FAMILY_DEVICE_COOKIE, $_COOKIE);
}

function familyDeviceToken(): string
{
    $value = $_COOKIE[GIGA_FAMILY_DEVICE_COOKIE] ?? null;
    return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1 ? $value : '';
}

function familyDeviceStore(bool $create = false): bool
{
    if ($create && !is_dir(GIGA_FAMILY_DEVICE_STATE)) {
        $parent = dirname(GIGA_FAMILY_DEVICE_STATE);
        if (!is_dir($parent) && !@mkdir($parent, 0755, true) && !is_dir($parent)) {
            return false;
        }
        @mkdir(GIGA_FAMILY_DEVICE_STATE, 0700);
    }

    clearstatcache(true, GIGA_FAMILY_DEVICE_STATE);
    $dir = @lstat(GIGA_FAMILY_DEVICE_STATE);
    if ($dir === false || ($dir['mode'] & 0170777) !== 0040700 ||
        (function_exists('posix_geteuid') && $dir['uid'] !== posix_geteuid())) {
        return false;
    }
    // Establish the migration cutoff at first use, even if the first device
    // seen is recent and no new devices are registered for months.
    if (!is_file(GIGA_FAMILY_DEVICE_STATE . '/.web-ttl-start')) {
        familyWebIdleStart();
    }
    return true;
}

function familyDevicePath(string $token): string
{
    $prefix = GIGA_FAMILY_DEVICE_COOKIE === 'giganative_device' ? '/android-' : '/';
    return GIGA_FAMILY_DEVICE_STATE . $prefix . hash('sha256', $token);
}

/** @return resource|null */
function lockFamilyDevice(string $path, int $lock = LOCK_EX)
{
    clearstatcache(true, $path);
    $entry = @lstat($path);
    if ($entry === false || ($entry['mode'] & 0170777) !== 0100600 || $entry['nlink'] !== 1) {
        return null;
    }
    $file = @fopen($path, 'r+b');
    if ($file === false) {
        return null;
    }
    if (!flock($file, $lock)) {
        fclose($file);
        return null;
    }

    clearstatcache(true, $path);
    $entry = @lstat($path);
    $opened = fstat($file);
    if ($entry === false || $opened === false || $entry['dev'] !== $opened['dev'] ||
        $entry['ino'] !== $opened['ino'] || ($opened['mode'] & 0170777) !== 0100600 ||
        $opened['nlink'] !== 1 || $opened['size'] !== 0 ||
        (function_exists('posix_geteuid') && $opened['uid'] !== posix_geteuid())) {
        fclose($file);
        return null;
    }
    return $file;
}

// Old iPhone records only tracked creation. Start their first idle interval
// once per store, without ever moving the cutoff on subsequent deployments.
function familyWebIdleStart(): int
{
    $path = GIGA_FAMILY_DEVICE_STATE . '/.web-ttl-start';
    if (!file_exists($path)) {
        $mask = umask(0077);
        try {
            $new = @fopen($path, 'x+b');
            if ($new !== false) {
                fclose($new);
            }
        } finally {
            umask($mask);
        }
    }
    $file = lockFamilyDevice($path, LOCK_SH);
    if ($file === null) {
        return 0;
    }
    try {
        return (int) (fstat($file)['mtime'] ?? 0);
    } finally {
        fclose($file);
    }
}

function familyDeviceExpired(int $seen, bool $android): bool
{
    $limit = time() - GIGA_FAMILY_DEVICE_COOKIE_TTL;
    return $seen <= $limit && ($android || familyWebIdleStart() <= $limit);
}

function familyDeviceValid(): bool
{
    $token = familyDeviceToken();
    if ($token === '' || !familyDeviceStore()) {
        return false;
    }
    $path = familyDevicePath($token);
    $file = lockFamilyDevice($path);
    if ($file === null) {
        return false;
    }
    try {
        $seen = (int) (fstat($file)['mtime'] ?? 0);
        $android = GIGA_FAMILY_DEVICE_COOKIE === 'giganative_device';
        if ($seen <= 0 || familyDeviceExpired($seen, $android)) {
            return false;
        }
        // Avoid a flash write on every two-second download progress poll.
        if ($seen <= time() - 3600 && !@touch($path)) {
            return false;
        }
        gigaCookie(GIGA_FAMILY_DEVICE_COOKIE, $token, time() + GIGA_FAMILY_DEVICE_COOKIE_TTL);
        return true;
    } finally {
        fclose($file);
    }
}

function revokeFamilyDevice(string $token): void
{
    if ($token === '' || !familyDeviceStore()) {
        return;
    }
    $path = familyDevicePath($token);
    $file = lockFamilyDevice($path);
    if ($file !== null) {
        @unlink($path);
        fclose($file);
    }
}

function forgetFamilyDevice(): void
{
    revokeFamilyDevice(familyDeviceToken());
    gigaCookie(GIGA_FAMILY_DEVICE_COOKIE, '', time() - 3600);
}

function rememberFamilyDevice(): bool
{
    if (!familyDeviceStore(true)) {
        return false;
    }
    $token = bin2hex(random_bytes(32));
    $path = familyDevicePath($token);
    $previousMask = umask(0077);
    try {
        $file = @fopen($path, 'x+b');
    } finally {
        umask($previousMask);
    }
    if ($file === false) {
        return false;
    }
    fclose($file);
    $created = lockFamilyDevice($path);
    if ($created === null) {
        @unlink($path);
        return false;
    }
    fclose($created);
    revokeFamilyDevice(familyDeviceToken());
    gigaCookie(GIGA_FAMILY_DEVICE_COOKIE, $token, time() + GIGA_FAMILY_DEVICE_COOKIE_TTL);
    return true;
}

// Direct, local CLI invocation only. Never print tokens, filenames or paths.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/giga-device-pairing.php';
    $listing = $argc === 2 && $argv[1] === 'list';
    $revoking = $argc === 3 && $argv[1] === 'revoke' && preg_match('/\A[a-f0-9]{16}\z/', $argv[2]);
    if (!familyPairAdmin() || (!$listing && !$revoking)) {
        fwrite(STDERR, "Usage: list | revoke <device-id>\n");
        exit(2);
    }
    if (!familyDeviceStore()) {
        if ($listing && !file_exists(GIGA_FAMILY_DEVICE_STATE) && !is_link(GIGA_FAMILY_DEVICE_STATE)) {
            echo "[]\n";
            exit;
        }
        exit(1);
    }
    $devices = $matches = [];
    foreach (@glob(GIGA_FAMILY_DEVICE_STATE . '/*', GLOB_NOSORT) ?: [] as $path) {
        $name = basename($path);
        if (!preg_match('/\A(?:android-)?[a-f0-9]{64}\z/', $name)) {
            continue;
        }
        $id = substr(hash('sha256', $name), 0, 16);
        if ($revoking) {
            if (hash_equals($id, $argv[2])) {
                $matches[] = $path;
            }
            continue;
        }
        $file = lockFamilyDevice($path, LOCK_SH);
        if ($file === null) {
            continue;
        }
        $seen = (int) (fstat($file)['mtime'] ?? 0);
        fclose($file);
        $android = str_starts_with($name, 'android-');
        $devices[] = ['id' => $id, 'type' => $android ? 'android' : 'web',
            'last_seen_utc' => gmdate('c', $seen), 'expired' => familyDeviceExpired($seen, $android)];
    }
    if ($listing) {
        echo json_encode($devices, JSON_THROW_ON_ERROR), "\n";
        exit;
    }
    if (count($matches) !== 1 || ($file = lockFamilyDevice($matches[0])) === null) {
        exit(1);
    }
    $removed = @unlink($matches[0]);
    fclose($file);
    exit($removed ? 0 : 1);
}
