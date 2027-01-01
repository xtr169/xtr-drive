<?php

use XTRDrive\Captcha;
use XTRDrive\Core;
use XTRDrive\DriveError;
use XTRDrive\Http;
use XTRDrive\Install;
use XTRDrive\Transfer;
use XTRDrive\Tree;

if (PHP_SAPI !== 'cli' || !defined('WP_CLI') || !WP_CLI || !defined('ABSPATH')) {
    exit(1);
}
if (($args ?? []) !== ['xtr-drive-disposable-site'] || wp_get_environment_type() !== 'local' || is_multisite()) {
    WP_CLI::error('仅限专用 local 单站测试环境，并须显式传入 xtr-drive-disposable-site。');
}
if (!defined('XTR_DRIVE_VERSION') || XTR_DRIVE_VERSION !== '1.1.0' || !Install::ready()
    || !current_user_can('manage_options') || !get_current_user_id()) {
    WP_CLI::error('请先激活 XTR Drive 1.1.0，再用 --user 指定测试管理员。');
}
if (headers_sent()) {
    WP_CLI::error('已有输出，无法测试解锁 Cookie；请先排除其他插件或环境输出。');
}

global $wpdb;
$adminId = get_current_user_id();
$originalPrefix = $wpdb->prefix;
$testPrefix = 'xtrtest_' . bin2hex(random_bytes(10)) . '_';
$created = [];
$checks = 0;
$failure = null;
$check = static function (bool $condition, string $label) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($label);
    }
    ++$checks;
};
$rejects = static function (string|array $expected, callable $operation) use ($check): void {
    try {
        $operation();
    } catch (DriveError $exception) {
        $check(in_array($exception->error, (array) $expected, true), "意外错误码：$exception->error");
        return;
    }
    throw new RuntimeException('操作未被拒绝，应为：' . implode('/', (array) $expected));
};
$call = static function (string $op, array $fields = []): array {
    return Http::dispatch(['op' => $op, 'nonce' => wp_create_nonce('xtr_drive')] + array_map('strval', $fields));
};
$folder = static function (int $parent, string $name, string $password = '') use ($call): array {
    return $call('mkdir', compact('parent', 'name', 'password'))['node'];
};
$file = static function (int $parent, string $name): array {
    return Tree::createFile($parent, $name, bin2hex(random_bytes(32)), 3, 'image/png', hash('sha256', 'abc'));
};
$withoutManagement = static fn(array $caps): array => array_diff_key($caps, ['manage_options' => true]);
$fixtureOptions = ['title_zh' => '网盘 & 文件', 'language' => 'en'];
$readOptions = static function () use (&$fixtureOptions): array {
    return $fixtureOptions;
};
$settingsHook = 'pre_option_' . Core::OPTION;
$linksHook = 'plugin_action_links_' . plugin_basename(XTR_DRIVE_FILE);
$bufferLevel = ob_get_level();
ob_start();
try {
    foreach (['nodes', 'grants', 'limits', 'garbage', 'uploads', 'captcha'] as $suffix) {
        $source = Core::table($suffix);
        $target = $testPrefix . 'xtr_drive_' . $suffix;
        $check((bool) preg_match('/^[a-zA-Z0-9_]+$/D', $source), '表名不受支持');
        $check($wpdb->query($wpdb->prepare('CREATE TEMPORARY TABLE %i LIKE %i', $target, $source)) !== false,
            "创建临时表失败：{$suffix}，请检查 CREATE TEMPORARY TABLES 权限");
        $created[$suffix] = $target;
    }
    $wpdb->prefix = $testPrefix;
    foreach ($created as $suffix => $target) {
        $check(Core::table($suffix) === $target, '插件表前缀未隔离，停止执行');
    }
    add_filter($settingsHook, $readOptions);
    $challenge = static function (string $scope, string|int $ids) use ($call, $wpdb, $created, $check): array {
        $payload = $call('captcha', compact('scope', 'ids'));
        $challenge = $payload['challenge'];
        // Only the isolated temporary table receives a known answer hash. No production bypass.
        $hash = (new ReflectionMethod(Captcha::class, 'answerHash'))->invoke(null, $challenge, 'AB23');
        $check($wpdb->update($created['captcha'], ['answer_hash' => $hash],
            ['token_hash' => hash('sha256', $challenge)]) !== false, '向临时表写入受控挑战摘要');
        return compact('scope', 'ids', 'challenge') + ['answer' => 'ab23'];
    };
    $check(Core::admin() && shortcode_exists('xtr_drive'), '管理员与短代码注册');
    $markup = do_shortcode('[xtr_drive]');
    $check(str_contains($markup, 'data-xtr-drive') && str_contains($markup, 'data-title-zh="网盘 &amp; 文件"')
        && str_contains($markup, 'data-title-en="XTR Drive"'), '短代码标题安全转义及独立回退');
    $check(str_contains(apply_filters($linksHook, [])['settings'] ?? '', 'plugins.php?page=xtr-drive'),
        '已安装插件行内设置入口');
    $check(!$call('boot')['captchaRequired'], '管理员免验');
    $rejects('nonce', fn() => Http::dispatch(['op' => 'mkdir', 'name' => 'invalid']));
    add_filter('user_has_cap', $withoutManagement);
    try {
        $check(get_current_user_id() === $adminId && !Core::admin(), '模拟已登录但无管理能力');
        $check(!$call('boot')['captchaRequired'] && !isset(apply_filters($linksHook, [])['settings']),
            '普通登录用户免验证码且无插件设置入口');
        $rejects('forbidden', fn() => $call('mkdir', ['name' => 'denied']));
        $rejects('forbidden', fn() => $call('upload_init'));
    } finally {
        remove_filter('user_has_cap', $withoutManagement);
    }

    $top = $folder(0, '档案');
    $old = $file($top['id'], 'needle-old.png');
    $check(!$old['protected'] && !$old['locked'], '原文件初始公开');
    $call('password', ['id' => $top['id'], 'password' => 'outer']);
    $same = $folder($top['id'], '第二层', 'outer');
    $inner = $folder($same['id'], '第三层', 'inner');
    $new = $file($inner['id'], 'needle-new.png');
    $share = ['share' => $new['share']];
    $check($new['protected'] && !$new['ownPassword'] && !$new['locked'], '管理员跳过继承保护');
    $check($call('browse', ['id' => $old['id']])['current']['protected'], '旧文件也继承祖先保护');
    $check($call('mkdir', ['name' => '档案', 'reuse' => 1])['node']['id'] === $top['id'], '目录复用');
    $rejects('conflict', fn() => $folder(0, '档案'));
    $rejects('cycle', fn() => $call('move', ['id' => $top['id'], 'parent' => $inner['id']]));
    $call('rename', ['id' => $inner['id'], 'name' => '图集']);
    $call('password', ['id' => $old['id'], 'password' => '']);
    $check($call('browse', ['id' => $old['id']])['current']['protected'], '撤销本级不能撤销祖先保护');
    $hash = $wpdb->get_var($wpdb->prepare(
        'SELECT password_hash FROM %i WHERE id = %d', $created['nodes'], $top['id']
    ));
    $check(is_string($hash) && $hash !== '' && !str_contains($hash, 'outer'), '数据库不保存口令原文');
    $zipA = $folder(0, '空目录 A')['id'];
    $zipB = $folder(0, '空目录 B')['id'];

    wp_set_current_user(0);
    $check($call('boot')['captchaRequired'], '升级前的选项中未配置验证码时默认开启');
    $fixtureOptions['captcha'] = '0';
    $check(!$call('boot')['captchaRequired'], '站点显式关闭游客验证');
    unset($fixtureOptions['captcha']);
    $download = ['scope' => 'download', 'ids' => $new['id']];
    $rejects(['locked', 'not_found'], fn() => $call('captcha', $download));
    $rejects('locked', fn() => $call('captcha', ['scope' => 'zip', 'ids' => $top['id']]));
    $rejects('forbidden', fn() => $call('trash'));
    $rejects('forbidden', fn() => $call('delete', ['id' => $top['id']]));
    $locked = $call('browse', $share);
    $check($locked['challenge']['id'] === $top['id'] && $locked['challenge']['locked'], '分享先挑战最上层');
    $check($locked['items'] === [] && $locked['crumbs'] === [] && $locked['current'] === null
        && $locked['total'] === 0, '锁定时隐藏面包屑、内容与计数');
    $check($locked['challenge']['updated'] === 0 && $locked['challenge']['preview'] === ''
        && !array_intersect(['password_hash', 'storage_key', 'sha256'], array_keys($locked['challenge'])), '锁定 DTO 不泄露元数据');
    $search = $call('browse', ['q' => 'needle', 'sort' => 'size', 'order' => 'desc']);
    $check($search['items'] === [] && $search['total'] === 0, '搜索不泄露后代');
    $rejects(['locked', 'not_found'], fn() => Tree::file($new['id']));
    $rejects('locked', fn() => Tree::archive([$top['id']]));
    $rejects('wrong_password', fn() => $call('unlock', ['id' => $top['id'], 'password' => 'incorrect']));
    $call('unlock', ['id' => $top['id'], 'password' => 'outer']);
    $locked = $call('browse', $share);
    $check($locked['challenge']['id'] === $inner['id']
        && array_column($locked['crumbs'], 'id') === [$top['id'], $same['id']], '显式同密跳过，不同密再挑战');
    $check($call('browse', ['q' => 'needle'])['total'] === 1, '只搜索已解锁范围');
    $rejects('locked', fn() => Tree::archive([$old['id'], $top['id']]));
    $call('unlock', ['id' => $inner['id'], 'password' => 'inner']);
    $visible = $call('browse', $share);
    $check($visible['challenge'] === null && $visible['items'] === [$visible['current']]
        && $visible['current']['id'] === $new['id'], '解锁后分享定位同一文件');
    $check(Tree::file($new['id'])['name'] === $new['name'], '下载权限与分享一致');
    $wrong = $challenge('download', $new['id']);
    $rejects('captcha_invalid', fn() => $call('captcha_verify', ['answer' => 'AB24'] + $wrong));
    $rejects('captcha_invalid', fn() => $call('captcha_verify', $wrong));
    $zipFields = $challenge('zip', "$zipB,$zipA,$zipB");
    $zipGrant = $call('captcha_verify', ['ids' => "$zipA,$zipB"] + $zipFields)['ticket'];
    $rejects('captcha_invalid', fn() => $call('captcha_verify', $zipFields));
    $rejects('captcha_required', fn() => Transfer::zip([$zipA], $zipGrant));
    $rejects('captcha_required', fn() => Transfer::zip([$zipB, $top['id']], $zipGrant));
    ob_start();
    Transfer::zip([$zipB, $zipA], $zipGrant);
    $zip = ob_get_clean();
    $check(str_starts_with($zip, "PK\x03\x04") && str_contains($zip, '空目录 A/') && str_contains($zip, '空目录 B/'),
        '整组 ZIP 一次验证，顺序及重复选择不影响授权');
    $rejects('captcha_required', fn() => Transfer::zip([$zipA, $zipB], $zipGrant));
    $grant = $call('captcha_verify', $challenge('download', $new['id']))['ticket'];
    $rejects('captcha_required', fn() => Transfer::file($old['id'], false, $grant));
    $pending = $challenge('download', $new['id']);
    $archive = Tree::archive([$top['id'], $new['id'], $top['id']]);
    $paths = array_column($archive, 'path');
    $check(count($paths) === 5 && in_array('档案/第二层/图集/needle-new.png', $paths, true), '打包保留路径，去重重叠选择');
    Tree::countDownloads([$new['id'], $new['id']]);
    $search = $call('browse', ['q' => 'needle', 'sort' => 'downloads', 'order' => 'desc']);
    $check($search['total'] === 2 && $search['items'][0]['id'] === $new['id']
        && $search['items'][0]['downloads'] === 1, '下载计数去重并排序');

    wp_set_current_user($adminId);
    $call('move', ['id' => $inner['id'], 'parent' => $top['id']]);
    wp_set_current_user(0);
    $check($call('browse', $share)['challenge']['id'] === $inner['id'], '移动使旧范围凭证失效');
    $rejects(['locked', 'not_found'], fn() => $call('captcha_verify', $pending));
    $rejects(['locked', 'not_found'], fn() => Transfer::file($new['id'], false, $grant));
    $check($wpdb->update($created['captcha'], ['expires_at' => 1],
        ['token_hash' => hash('sha256', $grant)]) === 1, '模拟传输票据过期');
    $rejects('captcha_required', fn() => Transfer::file($new['id'], false, $grant));
    Captcha::cleanup();
    $check((string) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE expires_at = 1',
        $created['captcha'])) === '0', '回收过期验证码记录');
    $call('unlock', ['id' => $inner['id'], 'password' => 'inner']);
    wp_set_current_user($adminId);
    $call('delete', ['id' => $inner['id']]);
    $trash = $call('trash');
    $check($trash['total'] === 1 && $trash['items'][0]['id'] === $inner['id'], '回收站只显示已删除根项');
    wp_set_current_user(0);
    $rejects('not_found', fn() => $call('browse', $share));
    $rejects('not_found', fn() => Tree::file($new['id']));
    wp_set_current_user($adminId);
    $call('restore', ['id' => $inner['id']]);
    $empty = $folder(0, '待清理空目录');
    $call('delete', ['id' => $empty['id']]);
    $call('purge', ['id' => $empty['id']]);
    $check($call('trash')['total'] === 0, '彻底删除空目录');
    $rejects('not_found', fn() => $call('restore', ['id' => $empty['id']]));
    wp_set_current_user(0);
    $check($call('browse', $share)['challenge']['id'] === $inner['id'], '恢复后重新授权');
    wp_set_current_user($adminId);
    $call('password', ['id' => $inner['id'], 'password' => '']);
    $call('password', ['id' => $top['id'], 'password' => 'changed']);
    wp_set_current_user(0);
    $check($call('browse', $share)['challenge']['id'] === $top['id'], '祖先改密后旧凭证失效');
    $call('unlock', ['id' => $top['id'], 'password' => 'changed']);
    $check($call('browse', $share)['current']['protected'], '取消子密码后仍继承新祖先密码');
    $check($wpdb->query($wpdb->prepare('UPDATE %i SET expires_at = 1', $created['grants'])) > 0, '模拟凭证到期');
    $check($call('browse', $share)['challenge']['id'] === $top['id'], '过期凭证不能授权');
    $check($wpdb->query($wpdb->prepare('UPDATE %i SET attempts = 100', $created['limits'])) > 0, '模拟已达限速阈值');
    $rejects('rate_limited', fn() => $call('captcha', ['scope' => 'zip', 'ids' => $zipA]));
    $rejects('rate_limited', fn() => $call('captcha_verify', $zipFields));
    $rejects('rate_limited', fn() => $call('unlock', ['id' => $top['id'], 'password' => 'changed']));
} catch (Throwable $exception) {
    $failure = $exception->getMessage();
} finally {
    remove_filter($settingsHook, $readOptions);
    $wpdb->prefix = $originalPrefix;
    wp_set_current_user($adminId);
    foreach ($created as $target) {
        if ($wpdb->query($wpdb->prepare('DROP TEMPORARY TABLE IF EXISTS %i', $target)) === false) {
            $failure ??= '未能主动释放临时表，请检查数据库连接。';
        }
    }
    while (ob_get_level() > $bufferLevel) {
        ob_end_clean();
    }
}
if ($failure !== null) {
    WP_CLI::error($failure);
}
WP_CLI::success("XTR Drive 临时表集成检查通过：$checks 项。");
