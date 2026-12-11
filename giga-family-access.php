<?php
declare(strict_types=1);

const GIGA_FAMILY_DEVICE_COOKIE = 'gigafamily_device';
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
    return $dir !== false && ($dir['mode'] & 0170777) === 0040700 &&
        (!function_exists('posix_geteuid') || $dir['uid'] === posix_geteuid());
}

function familyDevicePath(string $token): string
{
    return GIGA_FAMILY_DEVICE_STATE . '/' . hash('sha256', $token);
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

function familyDeviceValid(): bool
{
    $token = familyDeviceToken();
    if ($token === '' || !familyDeviceStore()) {
        return false;
    }
    $path = familyDevicePath($token);
    $file = lockFamilyDevice($path, LOCK_SH);
    if ($file === null) {
        return false;
    }
    try {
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
