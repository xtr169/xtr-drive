<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class Storage
{
    private static function absolute(string $path, string $error): string
    {
        if (str_contains($path, "\0")) {
            throw new DriveError($error, 503);
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $path = str_replace('\\', '/', $path);
            $absolute = preg_match('~^[a-z]:/~i', $path);
        } else {
            $absolute = str_starts_with($path, '/') && !str_starts_with($path, '//');
        }
        if (!$absolute || str_contains($path, '\\')) {
            throw new DriveError($error, 503);
        }
        return preg_replace('~(?<!:)/+$~', '', $path) ?: '/';
    }

    private static function comparable(string $path): string
    {
        $path = rtrim($path, '/') . '/';
        return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
    }

    public static function root(?string $candidate = null): string
    {
        $candidate ??= Core::storagePath();
        if (trim($candidate) === '') {
            throw new DriveError('storage_unset', 503);
        }
        $candidate = self::absolute($candidate, 'storage_unsafe');
        if (preg_match('~/(?:\.{1,2})(?:/|$)~', $candidate)) {
            throw new DriveError('storage_unsafe', 503);
        }
        clearstatcache(true);
        $real = @realpath($candidate);
        if ($real === false || !@is_dir($real)) {
            throw new DriveError('storage_missing', 503);
        }
        $root = self::comparable(self::absolute($real, 'storage_unsafe'));
        if ($root !== self::comparable($candidate) || @is_link($candidate)) {
            throw new DriveError('storage_unsafe', 503);
        }

        $document = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $override = defined('XTR_DRIVE_WEB_ROOT') ? XTR_DRIVE_WEB_ROOT : '';
        if ($document === '' && $override === '') {
            throw new DriveError('storage_web_root', 503);
        }
        $publicPaths = [ABSPATH, WP_CONTENT_DIR];
        if ($document !== '') {
            $publicPaths[] = $document;
        }
        if ($override !== '') {
            $publicPaths[] = $override;
        }
        foreach ($publicPaths as $publicPath) {
            if (!is_string($publicPath)) {
                throw new DriveError('storage_web_root', 503);
            }
            $publicPath = self::absolute($publicPath, 'storage_web_root');
            $resolved = @realpath($publicPath);
            if ($resolved === false || !@is_dir($resolved)) {
                throw new DriveError('storage_web_root', 503);
            }
            foreach ([$publicPath, self::absolute($resolved, 'storage_web_root')] as $location) {
                $web = self::comparable($location);
                if (str_starts_with($root, $web) || str_starts_with($web, $root)) {
                    throw new DriveError('storage_unsafe', 503);
                }
            }
        }
        $mode = @fileperms($real);
        if (!@is_readable($real) || !@is_writable($real) || $mode === false
            || (DIRECTORY_SEPARATOR === '/' && (!(0222 & $mode) || !@is_executable($real)))) {
            throw new DriveError('storage_unwritable', 503);
        }
        if (DIRECTORY_SEPARATOR === '/' && ($mode & 0002)) {
            throw new DriveError('storage_unsafe', 503);
        }
        return $real;
    }

    public static function path(string $key, bool $partial = false): string
    {
        if (!preg_match('/\A[a-f0-9]{64}\z/', $key)) {
            throw new DriveError('storage', 500);
        }
        return self::root() . DIRECTORY_SEPARATOR . $key . ($partial ? '.part' : '.blob');
    }

    private static function stat(string $path): ?array
    {
        clearstatcache(true, $path);
        $info = @lstat($path);
        if ($info === false) {
            return null;
        }
        if (($info['mode'] & 0170000) !== 0100000 || $info['nlink'] !== 1) {
            throw new DriveError('storage', 500);
        }
        return $info;
    }

    public static function createPart(string $id): void
    {
        $path = self::path($id, true);
        $stream = @fopen($path, 'x+b');
        if (!$stream) {
            throw new DriveError('storage', 503);
        }
        $private = DIRECTORY_SEPARATOR !== '/' || @chmod($path, 0600);
        fclose($stream);
        if (!$private) {
            self::remove($id, true);
            throw new DriveError('storage', 503);
        }
    }

    public static function open(string $key, int $size, bool $partial = false)
    {
        $path = self::path($key, $partial);
        $info = self::stat($path);
        if (!$info) {
            throw new DriveError('storage', 503);
        }
        $stream = @fopen($path, $partial ? 'r+b' : 'rb');
        if (!$stream) {
            throw new DriveError('storage', 503);
        }
        if ($partial && !@flock($stream, LOCK_EX | LOCK_NB)) {
            fclose($stream);
            throw new DriveError('busy', 409);
        }
        $actual = @fstat($stream);
        if (!$actual || $actual['dev'] !== $info['dev'] || $actual['ino'] !== $info['ino']
            || $actual['nlink'] !== 1 || $actual['size'] < $size || (!$partial && $actual['size'] !== $size)) {
            fclose($stream);
            throw new DriveError('storage', 503);
        }
        return $stream;
    }

    public static function publish(string $id, callable $create): array
    {
        $key = bin2hex(random_bytes(32));
        $part = self::path($id, true);
        $object = self::path($key);
        if (!self::stat($part) || self::stat($object) || !@rename($part, $object)) {
            throw new DriveError('storage', 503);
        }
        try {
            return $create($key);
        } catch (\Throwable $exception) {
            if (!@rename($object, $part)) {
                throw new DriveError('storage', 503);
            }
            throw $exception;
        }
    }

    public static function remove(string $key, bool $partial = false): void
    {
        $path = self::path($key, $partial);
        if (self::stat($path)) {
            if ($partial) {
                fclose(self::open($key, 0, true));
            }
            if (!@unlink($path)) {
                throw new DriveError('storage', 503);
            }
        }
    }
}

require_once __DIR__ . '/storage-uploads.php';
require_once __DIR__ . '/storage-transfer.php';
require_once __DIR__ . '/storage-zip.php';
