<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class Transfer
{
    private const PREVIEW = [
        'image/jpeg' => ['jpg', 'jpeg', 'jpe'],
        'image/png' => ['png'],
        'image/gif' => ['gif'],
        'image/webp' => ['webp'],
        'image/avif' => ['avif'],
        'audio/mpeg' => ['mp3'],
        'audio/ogg' => ['ogg', 'oga', 'opus'],
        'audio/wav' => ['wav'],
        'audio/x-wav' => ['wav'],
        'audio/flac' => ['flac'],
        'audio/x-flac' => ['flac'],
        'audio/mp4' => ['m4a'],
        'audio/x-m4a' => ['m4a'],
        'audio/webm' => ['weba'],
        'video/mp4' => ['mp4', 'm4v'],
        'video/webm' => ['webm'],
        'video/ogg' => ['ogv'],
        'video/quicktime' => ['mov'],
        'application/pdf' => ['pdf'],
    ];

    public static function preview(string $mime, ?string $name = null): string
    {
        if (!isset(self::PREVIEW[$mime])) {
            return '';
        }
        if ($name !== null && !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::PREVIEW[$mime], true)) {
            return '';
        }
        return $mime === 'application/pdf' ? 'pdf' : strstr($mime, '/', true);
    }

    public static function detect(string $bytes): string
    {
        if ($bytes !== '' && class_exists(\finfo::class)) {
            try {
                $mime = @(new \finfo(FILEINFO_MIME_TYPE))->buffer(substr($bytes, 0, 65536));
                if (is_string($mime) && isset(self::PREVIEW[$mime])) {
                    return $mime;
                }
            } catch (\Throwable) {
                return 'application/octet-stream';
            }
        }
        return 'application/octet-stream';
    }

    public static function range(string $header, int $size): array
    {
        if ($header === '') {
            return [0, $size - 1];
        }
        if (!$size || !preg_match('/\Abytes=([0-9]*)-([0-9]*)\z/i', trim($header), $parts)) {
            throw new DriveError('range', 416);
        }
        if ($parts[1] === '') {
            if ((int) $parts[2] === 0) {
                throw new DriveError('range', 416);
            }
            return [max(0, $size - (int) $parts[2]), $size - 1];
        }
        $start = (int) $parts[1];
        $end = $parts[2] === '' ? $size - 1 : min((int) $parts[2], $size - 1);
        if ($start > $end) {
            throw new DriveError('range', 416);
        }
        return [$start, $end];
    }

    private static function prepare(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        if (PHP_SAPI !== 'cli') {
            while (ob_get_level() > 0) {
                if (!@ob_end_clean()) {
                    throw new DriveError('internal', 500);
                }
            }
        }
        if (headers_sent()) {
            throw new DriveError('internal', 500);
        }
    }

    private static function headers(string $name, string $mime, int $length, bool $inline): void
    {
        $disposition = $inline ? 'inline' : 'attachment';
        $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $name);
        header("Content-Disposition: $disposition; filename=\"$fallback\"; filename*=UTF-8''" . rawurlencode($name));
        header("Content-Type: $mime");
        header("Content-Length: $length");
        header('Content-Encoding: identity');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0, no-transform');
        header('X-Accel-Buffering: no');
        header("Content-Security-Policy: default-src 'none'; object-src 'self'; img-src 'self'; media-src 'self'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'");
    }

    public static function file(int $id, bool $preview, string $ticket = ''): void
    {
        $head = ($_SERVER['REQUEST_METHOD'] ?? '') === 'HEAD';
        $range = $_SERVER['HTTP_RANGE'] ?? '';
        [$row, $stream, $start, $end] = Core::locked(static function () use ($id, $preview, $range, $head, $ticket) {
            $grant = Captcha::ticket($preview ? 'preview' : 'download', [$id], $ticket);
            $row = Tree::file($id);
            $size = (int) $row['size_bytes'];
            $stream = Storage::open($row['storage_key'], $size);
            try {
                if ($preview) {
                    $mime = $row['mime_type'];
                    if (!self::preview($mime, $row['name']) || self::detect((string) @fread($stream, 65536)) !== $mime) {
                        throw new DriveError('unsupported', 415);
                    }
                }
                self::prepare();
                header('Accept-Ranges: bytes');
                try {
                    [$start, $end] = self::range($range, $size);
                } catch (DriveError $error) {
                    header("Content-Range: bytes */$size");
                    throw $error;
                }
                if (@fseek($stream, $start) !== 0) {
                    throw new DriveError('storage', 503);
                }
                if ($grant) {
                    $etag = '"' . hash('sha256', $id . ':' . $row['storage_key']) . '"';
                    $grant->begin($head, $range, $start, $etag);
                    header('ETag: ' . $etag);
                }
                if (!$head && !$preview && $start === 0) {
                    Tree::countDownloads([$id]);
                }
                return [$row, $stream, $start, $end];
            } catch (\Throwable $exception) {
                fclose($stream);
                throw $exception;
            }
        });
        try {
            $length = $end - $start + 1;
            if ($range !== '') {
                http_response_code(206);
                header("Content-Range: bytes $start-$end/" . $row['size_bytes']);
            }
            self::headers($row['name'], $preview ? $row['mime_type'] : 'application/octet-stream', $length, $preview);
            if (!$head) {
                self::copy($stream, $length, static function (string $bytes) {
                    echo $bytes;
                });
            }
        } finally {
            fclose($stream);
        }
    }

    public static function copy($stream, int $length, callable $write): void
    {
        while ($length > 0) {
            $bytes = @fread($stream, min($length, Uploads::CHUNK_SIZE));
            if ($bytes === false || $bytes === '') {
                throw new DriveError('storage', 503);
            }
            $write($bytes);
            $length -= strlen($bytes);
        }
    }

    public static function zip(array $ids, string $ticket = ''): void
    {
        self::prepare();
        $zip = Core::locked(static function () use ($ids, $ticket) {
            $grant = Captcha::ticket('zip', $ids, $ticket);
            $zip = new ZipStream(Tree::archive($ids));
            $grant?->begin();
            Tree::countDownloads($zip->ids());
            return $zip;
        });
        self::headers('xtr-drive-' . gmdate('Ymd-His') . '.zip', 'application/zip', $zip->size(), false);
        $zip->stream(static function (string $bytes) {
            echo $bytes;
        });
    }
}
