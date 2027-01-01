<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class Install
{
    public const CRON = 'xtr_drive_cleanup';
    private const SCHEMA = 'xtr_drive_schema';

    public static function ready(): bool
    {
        return PHP_INT_SIZE === 8 && get_option(self::SCHEMA) === XTR_DRIVE_VERSION;
    }

    public static function activate(bool $networkWide = false): void
    {
        if ($networkWide) {
            wp_die('XTR Drive 不支持网络统一启用。请在独立站点中启用并配置专用存储目录。');
        }
        if (PHP_INT_SIZE !== 8 || !extension_loaded('fileinfo')) {
            wp_die('XTR Drive 需要 64 位 PHP 8.1 或更高版本，并启用 fileinfo 扩展。');
        }
        if (!self::migrate()) {
            wp_die('XTR Drive 无法建立 InnoDB 数据表。请检查数据库建表、索引和修改权限后重新启用。');
        }
        self::schedule();
    }

    public static function upgrade(): void
    {
        if (wp_doing_ajax() || !Core::admin()) {
            return;
        }
        if (!self::ready()) {
            self::migrate();
        }
        self::schedule();
    }

    private static function schedule(): void
    {
        if (!wp_next_scheduled(self::CRON)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CRON);
        }
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CRON);
    }

    public static function cleanup(): void
    {
        if (!self::ready()) {
            return;
        }
        foreach ([Tree::class, Uploads::class, Captcha::class] as $service) {
            try {
                $service::cleanup();
            } catch (\Throwable) {
                continue;
            }
        }
    }

    private static function migrate(): bool
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $collation = $wpdb->get_charset_collate();
        foreach (self::tables() as $suffix => $columns) {
            $name = Core::table($suffix);
            dbDelta("CREATE TABLE $name (\n$columns\n) ENGINE=InnoDB $collation;");
            $status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $name));
            if (!$status || strcasecmp((string) $status->Engine, 'InnoDB') !== 0) {
                return false;
            }
            $actual = $wpdb->get_col("SHOW COLUMNS FROM `$name`");
            preg_match_all('/^\s*([a-z_][a-z0-9_]*)\s+/m', $columns, $expected);
            if (array_diff($expected[1], $actual)) {
                return false;
            }
        }
        update_option(self::SCHEMA, XTR_DRIVE_VERSION, false);
        return self::ready();
    }

    private static function tables(): array
    {
        return [
            'nodes' => "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
                type varchar(8) NOT NULL DEFAULT '',
                name varchar(255) NOT NULL,
                share_id char(32) NOT NULL,
                password_hash varchar(255) NOT NULL DEFAULT '',
                auth_version bigint(20) unsigned NOT NULL DEFAULT 1,
                trash_at bigint(20) unsigned NOT NULL DEFAULT 0,
                trash_root_id bigint(20) unsigned NOT NULL DEFAULT 0,
                created_at bigint(20) unsigned NOT NULL DEFAULT 0,
                updated_at bigint(20) unsigned NOT NULL DEFAULT 0,
                storage_key char(64) NOT NULL DEFAULT '',
                size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
                mime_type varchar(127) NOT NULL DEFAULT '',
                sha256 char(64) NOT NULL DEFAULT '',
                download_count bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY share_id (share_id),
                KEY children (parent_id,trash_root_id),
                KEY trash (trash_root_id)",
            'grants' => "token_hash char(64) NOT NULL,
                node_id bigint(20) unsigned NOT NULL DEFAULT 0,
                scope_hash char(64) NOT NULL DEFAULT '',
                expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (token_hash,node_id),
                KEY expiry (expires_at)",
            'limits' => "bucket char(64) NOT NULL,
                attempts bigint(20) unsigned NOT NULL DEFAULT 0,
                expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (bucket),
                KEY expiry (expires_at)",
            'captcha' => "token_hash char(64) NOT NULL,
                scope_hash char(64) NOT NULL,
                answer_hash char(64) NOT NULL DEFAULT '',
                started_at bigint(20) unsigned NOT NULL DEFAULT 0,
                expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (token_hash),
                KEY expiry (expires_at)",
            'garbage' => "storage_key char(64) NOT NULL,
                created_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (storage_key)",
            'uploads' => "id char(64) NOT NULL,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
                name varchar(255) NOT NULL,
                size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
                fingerprint char(64) NOT NULL,
                chunk_size bigint(20) unsigned NOT NULL DEFAULT 0,
                received bigint(20) unsigned NOT NULL DEFAULT 0,
                created_at bigint(20) unsigned NOT NULL DEFAULT 0,
                expires_at bigint(20) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                KEY owner_fingerprint (user_id,parent_id,fingerprint),
                KEY expiry (expires_at)",
        ];
    }
}
