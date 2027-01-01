<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

require_once __DIR__ . '/tree-access.php';
require_once __DIR__ . '/tree-management.php';

final class Tree
{
    use TreeAccess;
    use TreeManagement;

    private const PAGE_SIZE = 50;

    private string $nodes;
    private bool $admin;
    private array $cache = [];

    private function __construct()
    {
        $this->nodes = Core::table('nodes');
        $this->admin = Core::admin();
    }

    public static function handle(string $op, array $data): array
    {
        if ($op === 'unlock') {
            return self::unlock(self::number($data['id'] ?? null), $data['password'] ?? null);
        }
        if ($op !== 'browse') {
            Core::requireAdmin();
        }
        if ($op === 'browse' || $op === 'trash') {
            return Core::transaction(static fn() => (new self())->browse($data, $op === 'trash'));
        }
        return self::manage($op, $data);
    }

    public static function name(string $value): string
    {
        if ($value === '' || strlen($value) > 255 || $value !== trim($value) || str_ends_with($value, '.')
            || preg_match('~[<>:"/\\\\|?*\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]~u', $value) !== 0
            || preg_match('/^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/iD', $value)) {
            throw new DriveError('bad_name');
        }
        return $value;
    }

    private static function number(mixed $value, int $minimum = 1): int
    {
        if ((!is_int($value) && !is_string($value)) || (string) (int) $value !== (string) $value
            || (int) $value < $minimum) {
            throw new DriveError('bad_request');
        }
        return (int) $value;
    }

    private static function rows(string $sql, mixed ...$args): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($args ? $wpdb->prepare($sql, $args) : $sql, ARRAY_A);
        if (!is_array($rows) || $wpdb->last_error !== '') {
            throw new DriveError('database', 500);
        }
        return $rows;
    }

    private static function execute(string $sql, mixed ...$args): void
    {
        global $wpdb;
        if ($wpdb->query($args ? $wpdb->prepare($sql, $args) : $sql) === false) {
            throw new DriveError('database', 500);
        }
    }

    private static function dto(array $state): array
    {
        $row = $state['row'];
        $locked = $state['locked'];
        return [
            'id' => (int) $row['id'],
            'parentId' => (int) $row['parent_id'],
            'type' => $row['type'],
            'name' => $row['name'],
            'share' => $row['share_id'],
            'locked' => $locked,
            'protected' => (bool) $state['secrets'],
            'ownPassword' => $row['password_hash'] !== '',
            'size' => $locked ? 0 : (int) $row['size_bytes'],
            'updated' => $locked ? 0 : (int) $row['updated_at'],
            'downloads' => $locked ? 0 : (int) $row['download_count'],
            'preview' => $locked || $row['type'] !== 'file' ? '' : Transfer::preview($row['mime_type'], $row['name']),
        ];
    }

    private function descendants(array $root, bool $recursive): \Generator
    {
        $parents = [(int) ($root['row']['id'] ?? 0) => $root];
        while ($parents) {
            $next = [];
            foreach (array_chunk($parents, 100, true) as $batch) {
                $ids = implode(',', array_keys($batch));
                $after = 0;
                do {
                    $rows = self::rows(
                        "SELECT * FROM $this->nodes WHERE parent_id IN ($ids)
                         AND trash_root_id = 0 AND trash_at = 0 AND id > %d ORDER BY id LIMIT 256",
                        $after
                    );
                    foreach ($rows as $row) {
                        $after = (int) $row['id'];
                        $parent = $batch[(int) $row['parent_id']];
                        $state = $this->enter($parent, $row);
                        if (isset($parent['path'])) {
                            $state['path'] = $parent['path'] . '/' . self::name($row['name']);
                            if (strlen($state['path']) > 65534) {
                                throw new DriveError('too_large', 413);
                            }
                        }
                        yield $state;
                        if ($recursive && !$state['locked'] && $row['type'] === 'folder') {
                            $next[$after] = $state;
                        }
                    }
                } while (count($rows) === 256);
            }
            $parents = $next;
        }
    }

    private function trashRoots(): \Generator
    {
        $rows = self::rows("SELECT * FROM $this->nodes WHERE trash_root_id = id AND trash_at > 0");
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $this->cache[$id] = $row;
            yield $this->resolve($id, '', true);
        }
    }

    private function browse(array $data, bool $trash): array
    {
        $share = $trash ? '' : ($data['share'] ?? '');
        $id = $trash || $share !== '' ? 0 : self::number($data['id'] ?? 0, 0);
        $query = $data['q'] ?? '';
        $sort = $data['sort'] ?? 'name';
        $order = $data['order'] ?? 'asc';
        $page = self::number($data['page'] ?? 1);
        if (!is_string($share) || !is_string($query) || strlen($query) > 1024 || !preg_match('//u', $query)
            || !in_array($sort, ['name', 'size', 'updated', 'downloads'], true)
            || !in_array($order, ['asc', 'desc'], true)) {
            throw new DriveError('bad_request');
        }
        $result = [
            'current' => null, 'crumbs' => [], 'items' => [], 'total' => 0,
            'page' => 1, 'pageSize' => self::PAGE_SIZE, 'challenge' => null,
        ];
        $state = $this->resolve($id, $share);
        $result['crumbs'] = $state['crumbs'];
        if ($state['locked']) {
            $result['challenge'] = self::dto($state);
            return $result;
        }
        if ($state['row']) {
            $result['current'] = self::dto($state);
            if ($state['row']['type'] === 'file') {
                $result['items'][] = $result['current'];
                $result['total'] = 1;
                return $result;
            }
        }

        $query = trim($query);
        $pattern = '/' . preg_quote($query, '/') . '/iu';
        $entries = $trash ? $this->trashRoots() : $this->descendants($state, $query !== '');
        $items = [];
        foreach ($entries as $entry) {
            if ($query === '' || preg_match($pattern, $entry['row']['name'])) {
                $items[] = self::dto($entry);
            }
        }
        usort($items, static function (array $first, array $second) use ($sort, $order): int {
            if ($first['type'] !== $second['type']) {
                return $first['type'] === 'folder' ? -1 : 1;
            }
            $comparison = $sort === 'name' ? 0 : ($first[$sort] <=> $second[$sort]);
            $comparison = $comparison ?: strnatcasecmp($first['name'], $second['name']) ?: ($first['id'] <=> $second['id']);
            return $order === 'asc' ? $comparison : -$comparison;
        });
        $result['total'] = count($items);
        $result['page'] = min($page, max(1, (int) ceil(count($items) / self::PAGE_SIZE)));
        $result['items'] = array_slice($items, ($result['page'] - 1) * self::PAGE_SIZE, self::PAGE_SIZE);
        return $result;
    }

    public static function file(int $id): array
    {
        return Core::transaction(static function () use ($id) {
            $state = (new self())->resolve(self::number($id));
            if ($state['locked']) {
                throw new DriveError('locked', 403);
            }
            if ($state['row']['type'] !== 'file') {
                throw new DriveError('not_found', 404);
            }
            return $state['row'];
        });
    }

    public static function archive(array $ids): array
    {
        if (!$ids) {
            throw new DriveError('bad_request');
        }
        if (count($ids) > 200) {
            throw new DriveError('too_large', 413);
        }
        $selection = array_fill_keys(array_map([self::class, 'number'], $ids), true);
        return Core::transaction(static fn() => (new self())->archiveRows($selection));
    }

    private function archiveRows(array $selection): array
    {
        $rows = [];
        $used = [];
        foreach ($selection as $id => $selected) {
            $state = $this->resolve($id);
            if ($state['locked']) {
                throw new DriveError('locked', 403);
            }
            foreach ($state['crumbs'] as $ancestor) {
                if ($ancestor['id'] !== $id && isset($selection[$ancestor['id']])) {
                    continue 2;
                }
            }
            $name = self::name($state['row']['name']);
            $key = function_exists('mb_strtolower') ? mb_strtolower($name, 'UTF-8') : strtolower($name);
            $state['path'] = $name;
            if (isset($used[$key])) {
                $key = "xtr-$id";
                while (isset($used[$key])) {
                    $key .= '-';
                }
                $state['path'] = "$key/$name";
            }
            $used[$key] = true;
            $rows[] = $state['row'] + ['path' => $state['path']];
            if ($state['row']['type'] === 'folder') {
                foreach ($this->descendants($state, true) as $child) {
                    if ($child['locked']) {
                        throw new DriveError('locked', 403);
                    }
                    $rows[] = $child['row'] + ['path' => $child['path']];
                }
            }
        }
        return $rows;
    }

    public static function countDownloads(array $ids): void
    {
        $ids = array_unique(array_map([self::class, 'number'], $ids));
        if (!$ids) {
            return;
        }
        Core::locked(static fn() => Core::transaction(static function () use ($ids) {
            $table = Core::table('nodes');
            foreach (array_chunk($ids, 500) as $batch) {
                $selection = implode(',', $batch);
                self::execute(
                    "UPDATE $table SET download_count = download_count + 1
                     WHERE type = 'file' AND trash_root_id = 0 AND trash_at = 0 AND id IN ($selection)"
                );
            }
        }));
    }
}
