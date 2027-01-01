<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class Uploads
{
    public const CHUNK_SIZE = 1048576;
    public const MAX_SIZE = 4294967296;
    private const LIFETIME = 86400;

    public static function handle(string $op, array $data, array $files): array
    {
        Core::requireAdmin();
        if ($op === 'upload_init') {
            return Core::locked(fn() => self::init($data));
        }
        $id = self::hex($data['upload'] ?? null);
        if ($op === 'upload_complete') {
            return self::complete($id);
        }
        return Core::locked(static function () use ($id, $op, $data, $files) {
            $row = self::session($id);
            return match ($op) {
                'upload_chunk' => self::chunk($row, $data, $files['chunk'] ?? null),
                'upload_status' => ['received' => (int) $row['received']],
                'upload_cancel' => self::discard($id),
                default => throw new DriveError('bad_request'),
            };
        });
    }

    private static function hex(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A[a-f0-9]{64}\z/', $value)) {
            throw new DriveError('bad_request');
        }
        return $value;
    }

    private static function number(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[0-9]+\z/', (string) $value)) {
            throw new DriveError('bad_request');
        }
        return (int) $value;
    }

    private static function query(string $where, array $params): ?array
    {
        global $wpdb;
        $table = Core::table('uploads');
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table WHERE $where LIMIT 1", $params), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new DriveError('database', 500);
        }
        return $row;
    }

    private static function session(string $id): array
    {
        $row = self::query('id = %s AND user_id = %d AND expires_at > %d', [$id, get_current_user_id(), time()]);
        if (!$row || (int) $row['chunk_size'] !== self::CHUNK_SIZE) {
            throw new DriveError('upload_expired', 410);
        }
        return $row;
    }

    private static function init(array $data): array
    {
        global $wpdb;
        $parent = self::number($data['parent'] ?? 0);
        $name = Tree::name(is_string($data['name'] ?? null) ? $data['name'] : '');
        $size = self::number($data['size'] ?? null);
        if ($size > self::MAX_SIZE) {
            throw new DriveError('too_large', 413);
        }
        $fingerprint = self::hex($data['fingerprint'] ?? null);
        Tree::folder($parent);
        $user = get_current_user_id();
        $now = time();
        $table = Core::table('uploads');
        $row = self::query(
            'user_id = %d AND parent_id = %d AND fingerprint = %s AND size_bytes = %d
             AND CAST(name AS BINARY) = CAST(%s AS BINARY) AND chunk_size = %d AND expires_at > %d',
            [$user, $parent, $fingerprint, $size, $name, self::CHUNK_SIZE, $now]
        );
        if ($row) {
            $id = $row['id'];
            if (@file_exists(Storage::path($id, true))) {
                $received = (int) $row['received'];
                fclose(Storage::open($id, $received, true));
                if ($wpdb->update($table, ['expires_at' => $now + self::LIFETIME], ['id' => $id]) === false) {
                    throw new DriveError('database', 500);
                }
                return ['upload' => $id, 'received' => $received];
            }
            self::forget($id);
        }
        $id = bin2hex(random_bytes(32));
        Storage::createPart($id);
        try {
            if ($wpdb->insert($table, [
                'id' => $id,
                'user_id' => $user,
                'parent_id' => $parent,
                'name' => $name,
                'size_bytes' => $size,
                'fingerprint' => $fingerprint,
                'chunk_size' => self::CHUNK_SIZE,
                'received' => 0,
                'created_at' => $now,
                'expires_at' => $now + self::LIFETIME,
            ]) !== 1) {
                throw new DriveError('database', 500);
            }
        } catch (\Throwable $exception) {
            Storage::remove($id, true);
            throw $exception;
        }
        return ['upload' => $id, 'received' => 0];
    }

    private static function chunk(array $row, array $data, mixed $file): array
    {
        $offset = self::number($data['offset'] ?? null);
        $sha256 = self::hex($data['sha256'] ?? null);
        if ($offset !== (int) $row['received'] || $offset >= (int) $row['size_bytes']) {
            throw new DriveError('offset', 409);
        }
        if (!is_array($file)) {
            throw new DriveError('bad_request');
        }
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new DriveError('too_large', 413);
        }
        $path = $file['tmp_name'] ?? null;
        $length = min(self::CHUNK_SIZE, (int) $row['size_bytes'] - $offset);
        if ($error !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
            || ($file['size'] ?? null) !== $length) {
            throw new DriveError('bad_request');
        }
        $bytes = @file_get_contents($path, false, null, 0, $length + 1);
        if ($bytes === false || strlen($bytes) !== $length || !hash_equals($sha256, hash('sha256', $bytes))) {
            throw new DriveError('integrity', 409);
        }
        return self::append($row, $bytes);
    }

    private static function append(array $row, string $bytes): array
    {
        global $wpdb;
        $offset = (int) $row['received'];
        $next = $offset + strlen($bytes);
        $stream = Storage::open($row['id'], $offset, true);
        try {
            if (@fseek($stream, $offset) !== 0 || @fwrite($stream, $bytes) !== strlen($bytes)
                || !@fflush($stream) || !@ftruncate($stream, $next)) {
                throw new DriveError('storage', 503);
            }
            if ($wpdb->update(
                Core::table('uploads'),
                ['received' => $next, 'expires_at' => time() + self::LIFETIME],
                ['id' => $row['id'], 'received' => $offset]
            ) !== 1) {
                throw new DriveError('database', 500);
            }
        } catch (\Throwable $exception) {
            @ftruncate($stream, $offset);
            throw $exception;
        } finally {
            fclose($stream);
        }
        return ['received' => $next];
    }

    public static function digest($stream, int $size): array
    {
        $hash = hash_init('sha256');
        $manifest = hash_init('sha256');
        $mime = 'application/octet-stream';
        if (!@rewind($stream)) {
            throw new DriveError('storage', 503);
        }
        for ($offset = 0; $offset < $size; $offset += self::CHUNK_SIZE) {
            $length = min(self::CHUNK_SIZE, $size - $offset);
            $bytes = @fread($stream, $length);
            if ($bytes === false || strlen($bytes) !== $length) {
                throw new DriveError('integrity', 409);
            }
            if (!$offset) {
                $mime = Transfer::detect($bytes);
            }
            hash_update($hash, $bytes);
            hash_update($manifest, hash('sha256', $bytes));
        }
        if (@fread($stream, 1) !== '') {
            throw new DriveError('integrity', 409);
        }
        return ['sha256' => hash_final($hash), 'fingerprint' => hash_final($manifest), 'mime' => $mime];
    }

    private static function complete(string $id): array
    {
        [$size, $stream] = Core::locked(static function () use ($id) {
            $row = self::session($id);
            $size = (int) $row['size_bytes'];
            if ((int) $row['received'] !== $size) {
                throw new DriveError('offset', 409);
            }
            Tree::folder((int) $row['parent_id']);
            return [$size, Storage::open($id, $size, true)];
        });
        try {
            if (function_exists('set_time_limit')) {
                @set_time_limit(0);
            }
            $digest = self::digest($stream, $size);
            return Core::locked(static function () use ($id, $size, $stream, $digest) {
                $row = self::session($id);
                fclose($stream);
                if (!hash_equals($row['fingerprint'], $digest['fingerprint'])) {
                    self::discard($id);
                    throw new DriveError('integrity', 409);
                }
                $parent = (int) $row['parent_id'];
                Tree::folder($parent);
                $node = Storage::publish($id, static fn(string $key) => Tree::createFile(
                    $parent,
                    $row['name'],
                    $key,
                    $size,
                    $digest['mime'],
                    $digest['sha256']
                ));
                self::forget($id);
                return ['node' => $node];
            });
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    private static function forget(string $id): void
    {
        global $wpdb;
        if ($wpdb->delete(Core::table('uploads'), ['id' => $id]) === false) {
            throw new DriveError('database', 500);
        }
    }

    private static function discard(string $id): array
    {
        Storage::remove($id, true);
        self::forget($id);
        return [];
    }

    public static function cleanup(): void
    {
        global $wpdb;
        $table = Core::table('uploads');
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $table WHERE expires_at <= %d ORDER BY expires_at LIMIT 200",
            time()
        ));
        if ($wpdb->last_error !== '') {
            throw new DriveError('database', 500);
        }
        foreach ($ids as $id) {
            try {
                Core::locked(static function () use ($id) {
                    if (self::query('id = %s AND expires_at <= %d', [$id, time()])) {
                        self::discard($id);
                    }
                });
            } catch (DriveError $error) {
                if ($error->error !== 'busy') {
                    throw $error;
                }
            }
        }
    }
}
