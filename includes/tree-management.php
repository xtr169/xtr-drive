<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

trait TreeManagement
{
    public static function folder(int $id): void
    {
        Core::requireAdmin();
        Core::transaction(static fn() => (new self())->parentFolder($id));
    }

    private function parentFolder(int $id): array
    {
        $state = $this->resolve(self::number($id, 0));
        if ($id && $state['row']['type'] !== 'folder') {
            throw new DriveError('not_found', 404);
        }
        return $state;
    }

    private function collision(int $parent, string $name, int $except = 0): ?array
    {
        return self::rows(
            "SELECT * FROM $this->nodes WHERE parent_id = %d AND name = %s
             AND trash_root_id = 0 AND id <> %d LIMIT 1",
            $parent,
            $name,
            $except
        )[0] ?? null;
    }

    private function create(int $parent, string $name, array $fields, bool $reuse = false): array
    {
        global $wpdb;
        $destination = $this->parentFolder($parent);
        $name = self::name($name);
        $existing = $this->collision($parent, $name);
        if ($existing) {
            if ($reuse && $existing['type'] === 'folder' && $existing['name'] === $name) {
                return self::dto($this->enter($destination, $existing));
            }
            throw new DriveError('conflict', 409);
        }
        $now = time();
        $fields += [
            'name' => $name, 'parent_id' => $parent, 'share_id' => bin2hex(random_bytes(16)),
            'created_at' => $now, 'updated_at' => $now,
        ];
        if ($wpdb->insert($this->nodes, $fields) !== 1) {
            throw new DriveError('database', 500);
        }
        return self::dto($this->resolve((int) $wpdb->insert_id));
    }

    public static function createFile(
        int $parent,
        string $name,
        string $key,
        int $size,
        string $mime,
        string $sha256
    ): array {
        Core::requireAdmin();
        if ($size > 4294967296) {
            throw new DriveError('too_large', 413);
        }
        if ($size < 0 || !preg_match('/^[a-f0-9]{64}$/D', $key) || !preg_match('/^[a-f0-9]{64}$/D', $sha256)
            || strlen($mime) > 127 || !preg_match('~^[a-z0-9.+_-]+/[a-z0-9.+_-]+$~iD', $mime)) {
            throw new DriveError('bad_request');
        }
        $fields = [
            'type' => 'file', 'storage_key' => $key, 'size_bytes' => $size,
            'mime_type' => $mime, 'sha256' => $sha256,
        ];
        return Core::locked(static fn() => Core::transaction(
            static fn() => (new self())->create($parent, $name, $fields)
        ));
    }

    private static function manage(string $op, array $data): array
    {
        $digest = match ($op) {
            'password' => self::passwordHash($data['password'] ?? null),
            'mkdir' => self::passwordHash($data['password'] ?? ''),
            default => '',
        };
        return Core::locked(static function () use ($op, $data, $digest) {
            $result = Core::transaction(static fn() => (new self())->mutate($op, $data, $digest));
            if ($op === 'purge') {
                self::removeObjects($result);
                return [];
            }
            return $result;
        });
    }

    private function mutate(string $op, array $data, string $digest): array
    {
        if ($op === 'mkdir') {
            $node = $this->create(
                self::number($data['parent'] ?? 0, 0),
                is_string($data['name'] ?? null) ? $data['name'] : '',
                ['type' => 'folder', 'password_hash' => $digest],
                ($data['reuse'] ?? '') === '1'
            );
            return ['node' => $node];
        }
        $id = self::number($data['id'] ?? null);
        if ($op === 'restore' || $op === 'purge') {
            return $this->recycle($id, $op);
        }
        $state = $this->resolve($id);
        $row = $state['row'];
        switch ($op) {
            case 'rename':
                $name = self::name(is_string($data['name'] ?? null) ? $data['name'] : '');
                if ($this->collision((int) $row['parent_id'], $name, $id)) {
                    throw new DriveError('conflict', 409);
                }
                self::execute("UPDATE $this->nodes SET name = %s, updated_at = %d WHERE id = %d", $name, time(), $id);
                break;
            case 'move':
                $parent = self::number($data['parent'] ?? null, 0);
                $destination = $this->parentFolder($parent);
                if (in_array($id, array_column($destination['crumbs'], 'id'), true)) {
                    throw new DriveError('cycle', 409);
                }
                if ($this->collision($parent, $row['name'], $id)) {
                    throw new DriveError('conflict', 409);
                }
                self::execute(
                    "UPDATE $this->nodes SET parent_id = %d, auth_version = auth_version + 1, updated_at = %d WHERE id = %d",
                    $parent, time(), $id
                );
                break;
            case 'password':
                self::execute(
                    "UPDATE $this->nodes SET password_hash = %s, auth_version = auth_version + 1, updated_at = %d WHERE id = %d",
                    $digest, time(), $id
                );
                break;
            case 'delete':
                $this->trash($state);
                break;
            default:
                throw new DriveError('bad_request');
        }
        return [];
    }

    private function trash(array $root): void
    {
        $id = (int) $root['row']['id'];
        $ids = [$id];
        if ($root['row']['type'] === 'folder') {
            foreach ($this->descendants($root, true) as $child) {
                $ids[] = (int) $child['row']['id'];
            }
        }
        $now = time();
        foreach (array_chunk($ids, 500) as $batch) {
            $selection = implode(',', $batch);
            self::execute(
                "UPDATE $this->nodes SET trash_root_id = %d, trash_at = %d, updated_at = %d,
                 auth_version = auth_version + 1 WHERE id IN ($selection)",
                $id, $now, $now
            );
        }
    }

    private function recycle(int $id, string $operation): array
    {
        $row = $this->resolve($id, '', true)['row'];
        if ((int) $row['trash_root_id'] !== $id || !$row['trash_at']) {
            throw new DriveError('not_found', 404);
        }
        $now = time();
        if ($operation === 'restore') {
            $parent = (int) $row['parent_id'];
            if (($parent && $this->cache[$parent]['trash_root_id']) || $this->collision($parent, $row['name'])) {
                throw new DriveError('conflict', 409);
            }
            $this->parentFolder($parent);
            self::execute(
                "UPDATE $this->nodes SET trash_root_id = 0, trash_at = 0, updated_at = %d,
                 auth_version = auth_version + 1 WHERE trash_root_id = %d",
                $now, $id
            );
            return [];
        }

        $garbage = Core::table('garbage');
        $grants = Core::table('grants');
        $members = self::rows("SELECT id, storage_key FROM $this->nodes WHERE trash_root_id = %d", $id);
        foreach (array_chunk(array_column($members, 'id'), 500) as $batch) {
            $selection = implode(',', array_map('intval', $batch));
            if (self::rows(
                "SELECT id FROM $this->nodes WHERE parent_id IN ($selection) AND trash_root_id <> %d LIMIT 1",
                $id
            )) {
                throw new DriveError('conflict', 409);
            }
        }
        self::execute(
            "INSERT INTO $garbage (storage_key, created_at)
             SELECT storage_key, %d FROM $this->nodes WHERE trash_root_id = %d AND type = 'file'",
            $now, $id
        );
        self::execute(
            "DELETE auth FROM $grants auth INNER JOIN $this->nodes node ON node.id = auth.node_id
             WHERE node.trash_root_id = %d",
            $id
        );
        self::execute("DELETE FROM $this->nodes WHERE trash_root_id = %d", $id);
        return array_values(array_filter(array_column($members, 'storage_key')));
    }

    private static function removeObjects(array $keys): void
    {
        $garbage = Core::table('garbage');
        foreach (array_chunk($keys, 100) as $batch) {
            $removed = [];
            foreach ($batch as $key) {
                try {
                    Storage::remove($key);
                    $removed[] = $key;
                } catch (\Throwable) {
                    continue;
                }
            }
            if ($removed) {
                $placeholders = implode(',', array_fill(0, count($removed), '%s'));
                self::execute("DELETE FROM $garbage WHERE storage_key IN ($placeholders)", ...$removed);
            }
        }
    }

    public static function cleanup(): void
    {
        Core::locked(static function () {
            foreach (['limits', 'grants'] as $suffix) {
                $table = Core::table($suffix);
                self::execute("DELETE FROM $table WHERE expires_at <= %d", time());
            }
            $garbage = Core::table('garbage');
            $objects = self::rows("SELECT storage_key FROM $garbage ORDER BY created_at LIMIT 500");
            self::removeObjects(array_column($objects, 'storage_key'));
        });
    }
}
