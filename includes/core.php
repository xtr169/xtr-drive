<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class DriveError extends \RuntimeException
{
    public function __construct(public readonly string $error, public readonly int $status = 400)
    {
        parent::__construct($error, $status);
    }
}

final class Core
{
    public const OPTION = 'xtr_drive_settings';
    private static bool $hasLock = false;
    private static bool $inTransaction = false;

    public static function table(string $suffix): string
    {
        global $wpdb;
        return $wpdb->prefix . 'xtr_drive_' . $suffix;
    }

    public static function admin(): bool
    {
        return current_user_can('manage_options');
    }

    public static function requireAdmin(): void
    {
        if (!self::admin()) {
            throw new DriveError('forbidden', 403);
        }
    }

    public static function storagePath(): string
    {
        if (defined('XTR_DRIVE_STORAGE')) {
            return is_string(XTR_DRIVE_STORAGE) ? XTR_DRIVE_STORAGE : '';
        }
        $options = get_option(self::OPTION, []);
        return (string) ($options['storage'] ?? '');
    }

    public static function language(): string
    {
        $options = get_option(self::OPTION, []);
        $language = $options['language'] ?? '';
        return in_array($language, ['zh', 'en'], true) ? $language : 'auto';
    }

    public static function title(string $language): string
    {
        $options = get_option(self::OPTION, []);
        $title = $options['title_' . $language] ?? '';
        $title = is_string($title) ? trim($title) : '';
        return $title === '' ? 'XTR Drive' : $title;
    }

    public static function captchaEnabled(): bool
    {
        $options = get_option(self::OPTION, []);
        return ($options['captcha'] ?? null) !== '0';
    }

    public static function storageError(?string $path = null): string
    {
        try {
            Storage::root($path);
            return '';
        } catch (DriveError $exception) {
            return $exception->error;
        } catch (\Throwable) {
            return 'storage';
        }
    }

    public static function locked(callable $fn): mixed
    {
        global $wpdb;
        if (self::$hasLock) {
            return $fn();
        }
        $key = 'xtr_drive_' . sha1(DB_NAME . ':' . $wpdb->prefix);
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $key)) !== '1') {
            throw new DriveError('busy', 503);
        }
        self::$hasLock = true;
        try {
            return $fn();
        } finally {
            self::$hasLock = false;
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $key));
        }
    }

    public static function transaction(callable $fn): mixed
    {
        global $wpdb;
        if (self::$inTransaction
            || $wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
            || $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT') === false) {
            throw new DriveError('database', 500);
        }
        self::$inTransaction = true;
        try {
            $value = $fn();
            if ($wpdb->query('COMMIT') === false) {
                throw new DriveError('database', 500);
            }
            return $value;
        } catch (\Throwable $exception) {
            $wpdb->query('ROLLBACK');
            throw $exception;
        } finally {
            self::$inTransaction = false;
        }
    }
}
