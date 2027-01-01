<?php

namespace XTRDrive;

defined('ABSPATH') || exit;

final class Settings
{
    private const MESSAGES = [
        'storage_unset' => '尚未设置存储目录。先在 Web 根目录之外创建专用目录，再填写绝对路径。',
        'storage_missing' => '找不到存储目录。请先创建目录，并检查真实路径与 PHP open_basedir 配置。',
        'storage_unsafe' => '存储位置不安全。请使用与公开目录互不包含的真实绝对路径，不使用符号链接，不允许所有人写入。',
        'storage_unwritable' => 'PHP 无法读写该目录。请检查站点运行用户、父目录的进入权限和可用空间。',
        'storage_web_root' => '无法确定 Web 根目录。请在 wp-config.php 中指明 XTR_DRIVE_WEB_ROOT。',
    ];

    public static function menu(): void
    {
        add_options_page('XTR Drive', 'XTR Drive', 'manage_options', 'xtr-drive', [self::class, 'page']);
    }

    public static function register(): void
    {
        register_setting('xtr_drive', Core::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [self::class, 'sanitize'],
            'show_in_rest' => false,
        ]);
    }

    private static function explain(string $error): string
    {
        return self::MESSAGES[$error] ?? '存储目录不可用，请检查路径、权限和 PHP 配置。';
    }

    public static function sanitize(mixed $input): array
    {
        $current = get_option(Core::OPTION, []);
        $result = [
            'language' => Core::language(),
            'storage' => (string) ($current['storage'] ?? ''),
        ];
        if (!Core::admin() || !is_array($input)) {
            return $result;
        }
        if (in_array($input['language'] ?? '', ['zh', 'en', 'auto'], true)) {
            $result['language'] = $input['language'];
        }
        if (defined('XTR_DRIVE_STORAGE') || !is_string($input['storage'] ?? null)) {
            return $result;
        }
        $candidate = trim($input['storage']);
        $error = $candidate === '' ? '' : Core::storageError($candidate);
        if ($error !== '') {
            add_settings_error(Core::OPTION, $error, '未更改原存储路径。' . self::explain($error));
        } else {
            $result['storage'] = $candidate;
        }
        return $result;
    }

    public static function page(): void
    {
        if (!Core::admin()) {
            wp_die('没有权限访问此页面。', '', ['response' => 403]);
        }
        $error = Core::storageError();
        $locked = defined('XTR_DRIVE_STORAGE');
        $postLimit = wp_convert_hr_to_bytes(ini_get('post_max_size'));
        $languages = ['auto' => '跟随浏览器', 'zh' => '简体中文', 'en' => 'English'];
        ?>
        <div class="wrap">
            <h1>XTR Drive</h1>
            <p>在普通页面中插入短代码 <code>[xtr_drive]</code> 并发布。访问该页面即可使用网盘，管理员登录后可直接管理。</p>
            <?php if (!Install::ready()) : ?>
                <div class="notice notice-error inline"><p>数据表未就绪，请检查 64 位 PHP、InnoDB 以及建表权限后重新启用。</p></div>
            <?php endif; ?>
            <?php if ($error !== '') : ?>
                <div class="notice notice-error inline"><p><?php echo esc_html(self::explain($error)); ?> 文件传输已停用，不会回退到媒体库。</p></div>
            <?php else : ?>
                <div class="notice notice-success inline"><p>存储目录通过路径和读写检查。请另外确认服务器未将该目录映射为公开网址。</p></div>
            <?php endif; ?>
            <?php if (!ini_get('file_uploads') || wp_max_upload_size() < Uploads::CHUNK_SIZE || ($postLimit > 0 && $postLimit <= Uploads::CHUNK_SIZE)) : ?>
                <div class="notice notice-warning inline"><p>当前配置不足以接收完整分片。请启用 PHP 文件上传，建议单次上传至少 2 MiB，POST 和代理请求上限至少 4 MiB。</p></div>
            <?php endif; ?>
            <form method="post" action="options.php">
                <?php settings_fields('xtr_drive'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="xtr-drive-storage">私有存储目录</label></th>
                        <td>
                            <input type="text" class="large-text code" id="xtr-drive-storage"
                                name="xtr_drive_settings[storage]" value="<?php echo esc_attr(Core::storagePath()); ?>"
                                placeholder="/srv/private/xtr-drive" <?php disabled($locked); ?>>
                            <?php if ($locked) : ?>
                                <p class="description">路径由 <code>XTR_DRIVE_STORAGE</code> 常量指定；修改配置文件才能切换。</p>
                            <?php endif; ?>
                            <p class="description">例如 Web 根为 <code>/srv/www/public</code>，可另建 <code>/srv/private/xtr-drive</code>。仅授予站点 PHP 用户读写权限，不要公开映射、使用链接或与其他站点混用。</p>
                            <p class="description">修改路径不会迁移已有文件。切换前请停止写入、备份数据库并复制完整目录。部署和恢复步骤见插件 README。</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="xtr-drive-language">前台默认语言</label></th>
                        <td>
                            <select id="xtr-drive-language" name="xtr_drive_settings[language]">
                                <?php foreach ($languages as $value => $label) : ?>
                                    <option value="<?php echo esc_attr($value); ?>" <?php selected(Core::language(), $value); ?>><?php echo esc_html($label); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <p class="description">访客可在网盘内切换中文或英文，个人选择优先。</p>
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>
            <p>每个文件最多 4096 MiB，按 1 MiB 分片传输。访问口令限制读取权限，不对磁盘内容加密。请使用 HTTPS。</p>
        </div>
        <?php
    }
}
