<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

require_once __DIR__ . '/captcha-image.php';

final class Captcha
{
    private const LIFETIME = 120;
    private const PREVIEW_LIFETIME = 7200;
    private const RESUME_LIFETIME = 86400;

    private function __construct(
        private readonly string $scope,
        private readonly array $ticket
    ) {
    }

    public static function required(): bool
    {
        return !is_user_logged_in() && Core::captchaEnabled();
    }

    private static function cookieName(): string
    {
        $suffix = substr(hash('sha256', Core::table('captcha')), 0, 12);
        return (is_ssl() ? '__Host-' : '') . 'xtr_captcha_' . $suffix;
    }

    private static function token(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/', $value) === 1;
    }

    private static function browser(bool $create = false): string
    {
        $name = self::cookieName();
        $cookie = $_COOKIE[$name] ?? '';
        if (self::token($cookie)) {
            return $cookie;
        }
        if (!$create) {
            return '';
        }
        $cookie = bin2hex(random_bytes(32));
        if (headers_sent() || !setcookie($name, $cookie, [
            'path' => '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Strict',
        ])) {
            throw new DriveError('captcha_unavailable', 503);
        }
        $_COOKIE[$name] = $cookie;
        return $cookie;
    }

    private static function mac(string $message): string
    {
        return hash_hmac('sha256', 'xtr-drive-captcha:' . $message, wp_salt('nonce'));
    }

    private static function answerHash(string $challenge, string $answer): string
    {
        return self::mac('answer:' . $challenge . ':' . strtoupper($answer));
    }

    private static function target(string $scope, array $ids): string
    {
        if (!in_array($scope, ['download', 'preview', 'zip'], true) || !$ids || count($ids) > 200) {
            throw new DriveError('bad_request');
        }
        foreach ($ids as $id) {
            if (!is_int($id) || $id < 1) {
                throw new DriveError('bad_request');
            }
        }
        $ids = array_unique($ids);
        if ($scope !== 'zip' && count($ids) !== 1) {
            throw new DriveError('bad_request');
        }
        sort($ids, SORT_REGULAR);
        return $scope . ':' . implode(',', $ids);
    }

    private static function authorize(string $scope, array $ids): void
    {
        if ($scope === 'zip') {
            Tree::archive($ids);
            return;
        }
        $file = Tree::file(reset($ids));
        if ($scope === 'preview' && !Transfer::preview($file['mime_type'], $file['name'])) {
            throw new DriveError('unsupported', 415);
        }
    }

    private static function throttle(string $action, string $browser): void
    {
        global $wpdb;
        $address = inet_pton($_SERVER['REMOTE_ADDR'] ?? '') ?: 'local';
        if (strlen($address) === 16) {
            $address = substr($address, 0, 8);
        }
        $limits = Core::table('limits');
        $now = time();
        // Charge the address first, so changing or dropping cookies cannot bypass the ceiling.
        foreach (['ip:' . $address => 90, 'browser:' . $browser => 30] as $key => $maximum) {
            $bucket = self::mac("limit:$action:$key");
            if ($wpdb->query($wpdb->prepare(
                "INSERT INTO $limits (bucket, attempts, expires_at) VALUES (%s, 1, %d)
                 ON DUPLICATE KEY UPDATE attempts = IF(expires_at <= %d, 1, attempts + 1),
                 expires_at = IF(expires_at <= %d, VALUES(expires_at), expires_at)",
                $bucket, $now + 300, $now, $now
            )) === false) {
                throw new DriveError('captcha_unavailable', 503);
            }
            $count = (int) $wpdb->get_var($wpdb->prepare("SELECT attempts FROM $limits WHERE bucket = %s", $bucket));
            if ($count < 1 || $wpdb->last_error !== '') {
                throw new DriveError('captcha_unavailable', 503);
            }
            if ($count > $maximum) {
                throw new DriveError('rate_limited', 429);
            }
        }
    }

    private static function save(string $token, string $binding, string $answerHash = ''): void
    {
        global $wpdb;
        if ($wpdb->insert(Core::table('captcha'), [
            'token_hash' => hash('sha256', $token),
            'scope_hash' => self::mac($binding),
            'answer_hash' => $answerHash,
            'started_at' => 0,
            'expires_at' => time() + self::LIFETIME,
        ]) !== 1) {
            throw new DriveError('captcha_unavailable', 503);
        }
    }

    private static function lookup(string $token, string $binding): ?array
    {
        global $wpdb;
        if (!self::token($token)) {
            return null;
        }
        $table = Core::table('captcha');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM $table WHERE token_hash = %s",
            hash('sha256', $token)
        ), ARRAY_A);
        if ($wpdb->last_error !== '') {
            throw new DriveError('captcha_unavailable', 503);
        }
        if (!$row || (int) $row['expires_at'] <= time() || !hash_equals($row['scope_hash'], self::mac($binding))) {
            return null;
        }
        return $row;
    }

    private static function remove(array $row): void
    {
        global $wpdb;
        if ($wpdb->delete(Core::table('captcha'), ['token_hash' => $row['token_hash']]) !== 1) {
            throw new DriveError('captcha_unavailable', 503);
        }
    }

    public static function issue(string $scope, array $ids, string $previous = ''): array
    {
        if (!self::required()) {
            throw new DriveError('forbidden', 403);
        }
        $target = self::target($scope, $ids);
        $browser = self::browser(true);
        Core::locked(static fn() => self::throttle('issue', $browser));
        self::authorize($scope, $ids);
        try {
            $challenge = bin2hex(random_bytes(32));
            $answer = CaptchaImage::answer();
            $image = CaptchaImage::render($answer);
        } catch (\Throwable) {
            throw new DriveError('captcha_unavailable', 503);
        }
        $binding = "challenge:$browser:$target";
        $digest = self::answerHash($challenge, $answer);
        Core::locked(static fn() => Core::transaction(static function () use ($previous, $binding, $challenge, $digest) {
            $old = self::lookup($previous, $binding);
            if ($old) {
                self::remove($old);
            }
            self::save($challenge, $binding, $digest);
        }));
        return compact('challenge', 'image');
    }

    public static function verify(string $scope, array $ids, string $challenge, string $answer): array
    {
        if (!self::required()) {
            throw new DriveError('forbidden', 403);
        }
        $target = self::target($scope, $ids);
        $browser = self::browser();
        if ($browser === '') {
            throw new DriveError('captcha_cookie', 403);
        }
        Core::locked(static function () use ($browser, $target, $challenge, $answer) {
            self::throttle('verify', $browser);
            $row = self::lookup($challenge, "challenge:$browser:$target");
            if (!$row) {
                throw new DriveError('captcha_invalid', 403);
            }
            // The DELETE must commit even when validation or the subsequent permission check fails.
            self::remove($row);
            if (strlen($answer) !== 4 || !hash_equals($row['answer_hash'], self::answerHash($challenge, $answer))) {
                throw new DriveError('captcha_invalid', 403);
            }
        });
        self::authorize($scope, $ids);
        $ticket = bin2hex(random_bytes(32));
        self::save($ticket, "ticket:$browser:$target");
        return compact('ticket');
    }

    // Transfer holds the site lock from this check through begin(), before sending any bytes.
    public static function ticket(string $scope, array $ids, string $ticket): ?self
    {
        if (!self::required()) {
            return null;
        }
        $browser = self::browser();
        $target = self::target($scope, $ids);
        $row = $browser !== '' ? self::lookup($ticket, "ticket:$browser:$target") : null;
        if (!$row) {
            throw new DriveError('captcha_required', 403);
        }
        return new self($scope, $row);
    }

    public function begin(bool $head = false, string $range = '', int $start = 0, string $etag = ''): void
    {
        global $wpdb;
        $now = time();
        if ((int) $this->ticket['expires_at'] <= $now) {
            throw new DriveError('captcha_required', 403);
        }
        if ($head) {
            return;
        }
        if ($this->scope === 'zip') {
            self::remove($this->ticket);
            return;
        }
        $started = (int) $this->ticket['started_at'] !== 0;
        if ($this->scope === 'download') {
            // Only the first GET can start at byte zero. A replay cannot switch to a suffix range.
            $explicit = preg_match('/\Abytes=[0-9]+-[0-9]*\z/i', trim($range));
            $validator = trim($_SERVER['HTTP_IF_RANGE'] ?? '');
            if (($range !== '' && !$explicit) || ($started !== ($start > 0))
                || ($started && $validator !== '' && !hash_equals($etag, $validator))) {
                throw new DriveError('captcha_required', 403);
            }
        }
        if ($started) {
            return;
        }
        $lifetime = $this->scope === 'download' ? self::RESUME_LIFETIME : self::PREVIEW_LIFETIME;
        $updated = $wpdb->update(Core::table('captcha'), [
            'started_at' => $now,
            'expires_at' => $now + $lifetime,
        ], ['token_hash' => $this->ticket['token_hash'], 'started_at' => 0]);
        if ($updated !== 1) {
            throw new DriveError('captcha_unavailable', 503);
        }
    }

    public static function cleanup(): void
    {
        global $wpdb;
        $table = Core::table('captcha');
        if ($wpdb->query($wpdb->prepare("DELETE FROM $table WHERE expires_at <= %d", time())) === false) {
            throw new DriveError('database', 500);
        }
    }
}
