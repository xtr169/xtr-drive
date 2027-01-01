<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class Http
{
    private const ACTIONS = ['xtr_drive', 'xtr_drive_file', 'xtr_drive_zip'];
    private const PUBLIC_OPS = ['browse', 'unlock'];
    private const MANAGEMENT = ['trash', 'mkdir', 'rename', 'move', 'password', 'delete', 'restore', 'purge'];
    private const UPLOADS = ['upload_init', 'upload_chunk', 'upload_status', 'upload_complete', 'upload_cancel'];

    public static function register(): void
    {
        foreach (self::ACTIONS as $action) {
            foreach (['wp_ajax_', 'wp_ajax_nopriv_'] as $hook) {
                add_action($hook . $action, static fn() => self::respond($action));
            }
        }
    }

    public static function assets(): void
    {
        wp_enqueue_style('xtr-drive', plugins_url('assets/drive.css', XTR_DRIVE_FILE), [], XTR_DRIVE_VERSION);
        wp_enqueue_script('xtr-drive', plugins_url('assets/drive.js', XTR_DRIVE_FILE), [], XTR_DRIVE_VERSION, [
            'strategy' => 'defer',
            'in_footer' => true,
        ]);
    }

    public static function shortcode(): string
    {
        return sprintf(
            '<div class="xtr-drive" data-xtr-drive data-ajax="%s" data-language="%s" data-title-zh="%s" data-title-en="%s"></div><noscript>%s</noscript>',
            esc_url(admin_url('admin-ajax.php')),
            esc_attr(Core::language()),
            esc_attr(Core::title('zh')),
            esc_attr(Core::title('en')),
            esc_html('请启用 JavaScript 使用 XTR Drive。 / Enable JavaScript to use XTR Drive.')
        );
    }

    private static function headers(): void
    {
        nocache_headers();
        header_remove('Access-Control-Allow-Origin');
        header_remove('Access-Control-Allow-Credentials');
        header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('X-Frame-Options: SAMEORIGIN');
    }

    private static function respond(string $action): never
    {
        global $wpdb;
        $wpdb->suppress_errors();
        self::headers();
        try {
            if (!Install::ready()) {
                throw new DriveError('database', 503);
            }
            if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
                throw new DriveError('forbidden', 403);
            }
            $method = $_SERVER['REQUEST_METHOD'] ?? '';
            if ($action === 'xtr_drive_file') {
                if (!in_array($method, ['GET', 'HEAD'], true)) {
                    throw new DriveError('bad_request', 405);
                }
                Transfer::file(
                    self::positiveId($_GET['id'] ?? ''),
                    ($_GET['preview'] ?? '') === '1',
                    self::ticket($_GET)
                );
                exit;
            }
            if ($method !== 'POST') {
                throw new DriveError('bad_request', 405);
            }
            $data = wp_unslash($_POST);
            if ($action === 'xtr_drive_zip') {
                self::nonce($data);
                Transfer::zip(self::selection($data['ids'] ?? ''), self::ticket($data));
                exit;
            }
            $result = self::dispatch($data, $_FILES);
        } catch (\Throwable $exception) {
            $failure = $exception instanceof DriveError ? $exception : new DriveError('internal', 500);
            if (headers_sent()) {
                exit;
            }
            if ($action !== 'xtr_drive') {
                status_header($failure->status);
                header_remove('Content-Disposition');
                header_remove('Content-Length');
                header('Content-Type: text/plain; charset=UTF-8');
                if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
                    echo esc_html($failure->error);
                }
                exit;
            }
            wp_send_json_error(['code' => $failure->error], $failure->status);
            exit;
        }
        wp_send_json_success((object) $result);
        exit;
    }

    public static function dispatch(array $data, array $files = []): array
    {
        $op = $data['op'] ?? '';
        if ($op === 'boot') {
            $error = Core::storageError();
            return [
                'nonce' => wp_create_nonce('xtr_drive'),
                'admin' => Core::admin(),
                'captchaRequired' => Captcha::required(),
                'storageReady' => $error === '',
                'storageError' => Core::admin() ? $error : '',
                'chunkSize' => Uploads::CHUNK_SIZE,
                'maxSize' => Uploads::MAX_SIZE,
            ];
        }
        self::nonce($data);
        foreach ($data as $field) {
            if (!is_string($field)) {
                throw new DriveError('bad_request');
            }
        }
        if ($op === 'captcha' || $op === 'captcha_verify') {
            $scope = $data['scope'] ?? '';
            $ids = match ($scope) {
                'download', 'preview' => [self::positiveId($data['ids'] ?? '')],
                'zip' => self::selection($data['ids'] ?? ''),
                default => throw new DriveError('bad_request'),
            };
            return $op === 'captcha'
                ? Captcha::issue($scope, $ids, $data['previous'] ?? '')
                : Captcha::verify($scope, $ids, $data['challenge'] ?? '', $data['answer'] ?? '');
        }
        if (in_array($op, self::PUBLIC_OPS, true)) {
            return Tree::handle($op, $data);
        }
        if (in_array($op, self::MANAGEMENT, true)) {
            Core::requireAdmin();
            return Tree::handle($op, $data);
        }
        if (in_array($op, self::UPLOADS, true)) {
            Core::requireAdmin();
            return Uploads::handle($op, $data, $files);
        }
        throw new DriveError('bad_request');
    }

    private static function nonce(array $data): void
    {
        $nonce = $data['nonce'] ?? '';
        if (!is_string($nonce) || !wp_verify_nonce($nonce, 'xtr_drive')) {
            throw new DriveError('nonce', 403);
        }
    }

    private static function ticket(array $data): string
    {
        $ticket = $data['ticket'] ?? '';
        if (!is_string($ticket)) {
            throw new DriveError('bad_request');
        }
        return $ticket;
    }

    private static function positiveId(mixed $value): int
    {
        if (!is_string($value) || (int) $value < 1 || (string) (int) $value !== $value) {
            throw new DriveError('bad_request');
        }
        return (int) $value;
    }

    private static function selection(mixed $value): array
    {
        if (!is_string($value) || strlen($value) > 4000) {
            throw new DriveError('bad_request');
        }
        $ids = explode(',', $value);
        if (count($ids) > 200) {
            throw new DriveError('too_large', 413);
        }
        return array_values(array_unique(array_map([self::class, 'positiveId'], $ids)));
    }
}
