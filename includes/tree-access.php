<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

trait TreeAccess
{
    private ?array $grants = null;

    private function resolve(int $id, string $share = '', bool $includeTrash = false): array
    {
        $active = $includeTrash ? '' : ' AND trash_root_id = 0 AND trash_at = 0';
        if ($share !== '') {
            if (!preg_match('/^[a-f0-9]{32}$/iD', $share)) {
                throw new DriveError('not_found', 404);
            }
            $match = self::rows("SELECT * FROM $this->nodes WHERE share_id = %s$active", $share);
            if (!$match) {
                throw new DriveError('not_found', 404);
            }
            $id = (int) $match[0]['id'];
            $this->cache[$id] = $match[0];
        }

        $chain = [];
        $cursor = $id;
        while ($cursor !== 0) {
            if (isset($chain[$cursor])) {
                throw new DriveError('not_found', 404);
            }
            $row = $this->cache[$cursor] ?? self::rows("SELECT * FROM $this->nodes WHERE id = %d$active", $cursor)[0] ?? null;
            if (!$row || ($chain && $row['type'] !== 'folder')
                || (!$includeTrash && ($row['trash_root_id'] || $row['trash_at']))) {
                throw new DriveError('not_found', 404);
            }
            $this->cache[$cursor] = $chain[$cursor] = $row;
            $cursor = (int) $row['parent_id'];
        }

        $state = ['row' => null, 'scope' => '', 'secrets' => [], 'locked' => false];
        $crumbs = [];
        foreach (array_reverse($chain) as $row) {
            $state = $this->enter($state, $row);
            if ($state['locked']) {
                if ($share === '' && (int) $row['id'] !== $id) {
                    throw new DriveError('not_found', 404);
                }
                break;
            }
            if ($row['type'] === 'folder') {
                $crumbs[] = ['id' => (int) $row['id'], 'name' => $row['name']];
            }
        }
        $state['crumbs'] = $crumbs;
        return $state;
    }

    private function enter(array $parent, array $row): array
    {
        if ($parent['locked'] || !in_array($row['type'], ['folder', 'file'], true)
            || (int) $row['parent_id'] !== (int) ($parent['row']['id'] ?? 0)) {
            throw new DriveError('not_found', 404);
        }
        $scope = hash('sha256', $parent['scope'] . ':' . $row['id'] . ':' . $row['auth_version']);
        $secrets = $parent['secrets'];
        $digest = $row['password_hash'];
        $locked = false;
        if ($digest !== '') {
            if (!$this->admin && !isset($secrets[$digest])) {
                $grant = $this->grants()[(int) $row['id']] ?? '';
                $locked = !hash_equals($scope, $grant);
            }
            $secrets[$digest] = true;
        }
        return compact('row', 'scope', 'secrets', 'locked');
    }

    private static function passwordHash(mixed $password): string
    {
        if (!is_string($password) || strlen($password) > 4096) {
            throw new DriveError('bad_request');
        }
        if ($password === '') {
            return '';
        }
        $salt = hash_hmac('sha256', 'xtr-drive-password-v1', wp_salt('auth'), true);
        return 'v1:' . hash_pbkdf2('sha256', $password, $salt, 600000);
    }

    private static function cookieName(): string
    {
        $suffix = substr(hash('sha256', Core::table('grants')), 0, 12);
        return (is_ssl() ? '__Host-' : '') . 'xtr_drive_' . $suffix;
    }

    private static function tokenHash(string $token): string
    {
        $user = get_current_user_id();
        $session = $user ? wp_get_session_token() : '';
        return hash_hmac('sha256', "xtr-drive:$user:$session:$token", wp_salt('nonce'));
    }

    private function grants(): array
    {
        if ($this->grants === null) {
            $this->grants = [];
            $token = $_COOKIE[self::cookieName()] ?? '';
            if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $table = Core::table('grants');
                $rows = self::rows(
                    "SELECT node_id, scope_hash FROM $table WHERE token_hash = %s AND expires_at > %d",
                    self::tokenHash($token),
                    time()
                );
                $this->grants = array_column($rows, 'scope_hash', 'node_id');
            }
        }
        return $this->grants;
    }

    private function issue(int $id, string $scope): void
    {
        $name = self::cookieName();
        $token = $this->grants() ? $_COOKIE[$name] : bin2hex(random_bytes(32));
        $expires = time() + 1800;
        $table = Core::table('grants');
        self::execute(
            "INSERT INTO $table (token_hash, node_id, scope_hash, expires_at) VALUES (%s, %d, %s, %d)
             ON DUPLICATE KEY UPDATE scope_hash = VALUES(scope_hash), expires_at = VALUES(expires_at)",
            self::tokenHash($token),
            $id,
            $scope,
            $expires
        );
        if (headers_sent() || !setcookie($name, $token, [
            'expires' => $expires,
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Strict',
        ])) {
            throw new DriveError('internal', 500);
        }
        $_COOKIE[$name] = $token;
    }

    private static function reserveAttempt(int $id): void
    {
        $address = inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: 'local';
        if (strlen($address) === 16) {
            $address = substr($address, 0, 8);
        }
        $limits = Core::table('limits');
        $now = time();
        foreach ([0 => 60, $id => 8] as $target => $maximum) {
            $bucket = hash_hmac('sha256', "xtr-drive:$target:$address", wp_salt('nonce'));
            self::execute(
                "INSERT INTO $limits (bucket, attempts, expires_at) VALUES (%s, 1, %d)
                 ON DUPLICATE KEY UPDATE attempts = IF(expires_at <= %d, 1, attempts + 1),
                 expires_at = IF(expires_at <= %d, VALUES(expires_at), expires_at)",
                $bucket,
                $now + 300,
                $now,
                $now
            );
            $count = self::rows("SELECT attempts FROM $limits WHERE bucket = %s", $bucket);
            if (!$count || (int) $count[0]['attempts'] > $maximum) {
                throw new DriveError('rate_limited', 429);
            }
        }
    }

    private static function unlock(int $id, mixed $password): array
    {
        if (!is_string($password) || strlen($password) > 4096) {
            throw new DriveError('bad_request');
        }
        $challenge = Core::locked(static fn() => Core::transaction(static function () use ($id) {
            $state = (new self())->resolve($id);
            if (!$state['locked']) {
                return null;
            }
            self::reserveAttempt($id);
            return $state;
        }));
        if (!$challenge) {
            return [];
        }

        if (!hash_equals($challenge['row']['password_hash'], self::passwordHash($password))) {
            throw new DriveError('wrong_password', 403);
        }
        Core::locked(static fn() => Core::transaction(static function () use ($id, $challenge) {
            $tree = new self();
            $state = $tree->resolve($id);
            if (!hash_equals($challenge['scope'], $state['scope'])) {
                throw new DriveError('locked', 403);
            }
            $tree->issue($id, $state['scope']);
        }));
        return [];
    }
}
