<?php
/**
 * Plugin Name: XTR Drive
 * Plugin URI: https://github.com/xtr169/xtr-drive
 * Description: 用 [xtr_drive] 在前台浏览、分享和管理保存在 Web 根目录之外的文件。
 * Version: 1.1.0
 * Requires at least: 6.3
 * Requires PHP: 8.1
 * Author: xtr169
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: xtr-drive
 */

namespace XTRDrive;

defined('ABSPATH') || exit;

define('XTR_DRIVE_VERSION', '1.1.0');
define('XTR_DRIVE_FILE', __FILE__);

require_once __DIR__ . '/includes/core.php';
require_once __DIR__ . '/includes/install.php';
require_once __DIR__ . '/includes/tree.php';
require_once __DIR__ . '/includes/captcha.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/http.php';

register_activation_hook(__FILE__, [Install::class, 'activate']);
register_deactivation_hook(__FILE__, [Install::class, 'deactivate']);
add_action(Install::CRON, [Install::class, 'cleanup']);
add_action('admin_init', [Install::class, 'upgrade']);
add_action('admin_menu', [Settings::class, 'menu']);
add_action('admin_init', [Settings::class, 'register']);
add_filter('plugin_action_links_' . plugin_basename(__FILE__), [Settings::class, 'links']);
add_action('wp_enqueue_scripts', [Http::class, 'assets']);
add_shortcode('xtr_drive', [Http::class, 'shortcode']);
Http::register();
