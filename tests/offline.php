<?php

declare(strict_types=1);

namespace XTRDrive;

if (PHP_SAPI !== 'cli' || defined('ABSPATH')) {
    exit(1);
}

function current_user_can(string $capability): bool
{
    return $capability === 'manage_options' && $GLOBALS['admin'];
}

function get_current_user_id(): int
{
    return $GLOBALS['admin'] ? 7 : 0;
}

function is_uploaded_file(string $file): bool
{
    return $file === $GLOBALS['sandbox'] . '/request.bin' && is_file($file);
}

function get_option(string $key, mixed $default = false): mixed
{
    return $GLOBALS['options'][$key] ?? $default;
}

function wp_create_nonce(string $action): string
{
    return 'fixture-' . $action;
}

function wp_verify_nonce(string $value, string $action): bool
{
    return $value === wp_create_nonce($action);
}

function admin_url(string $path): string
{
    return '/wp-admin/' . $path;
}

function esc_url(string $url): string
{
    return htmlspecialchars($url);
}

function esc_attr(string $value): string
{
    return htmlspecialchars($value);
}

function esc_html(string $value): string
{
    return htmlspecialchars($value);
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException($message);
    }
    ++$GLOBALS['checks'];
}

function rejects(string $code, callable $operation): void
{
    try {
        $operation();
    } catch (DriveError $exception) {
        check($exception->error === $code && $exception->status >= 400, "预期 {$code}，实际 {$exception->error}");
        return;
    }
    throw new \RuntimeException("预期拒绝：$code");
}

$wpdb = new class {
    public string $prefix = 'fixture_';
    public string $last_error = '';
    public int $insert_id = 0;
    public ?array $upload = null;
    public ?array $node = null;
    public array $queries = [];
    public bool $busy = false;
    public bool $failCommit = false;

    public function prepare(string $sql, mixed ...$values): string
    {
        return $sql;
    }

    public function get_var(string $sql): int
    {
        $this->queries[] = $sql;
        return $this->busy ? 0 : 1;
    }

    public function query(string $sql): bool
    {
        $this->queries[] = $sql;
        return !($this->failCommit && $sql === 'COMMIT');
    }

    public function get_row(string $sql, string $format): ?array
    {
        return $this->upload;
    }

    public function get_results(string $sql, string $format): array
    {
        return $this->node ? [$this->node] : [];
    }

    public function insert(string $table, array $data): int
    {
        if ($table === Core::table('uploads') && !$this->upload) {
            $this->upload = $data;
            return 1;
        }
        if ($table === Core::table('nodes') && !$this->node) {
            $this->insert_id = 1;
            $this->node = $data + [
                'id' => 1, 'download_count' => 0, 'trash_at' => 0, 'trash_root_id' => 0,
                'auth_version' => 1, 'password_hash' => '',
            ];
            return 1;
        }
        throw new \RuntimeException('测试桩仅支持单个上传会话与文件');
    }

    public function update(string $table, array $values, array $where): int
    {
        if ($table !== Core::table('uploads') || !$this->upload || array_diff_assoc($where, $this->upload)) {
            return 0;
        }
        $this->upload = $values + $this->upload;
        return 1;
    }

    public function delete(string $table, array $where): int
    {
        if ($table !== Core::table('uploads') || !$this->upload || array_diff_assoc($where, $this->upload)) {
            return 0;
        }
        $this->upload = null;
        return 1;
    }
};

$checks = 0;
$admin = false;
$options = [];
$sandbox = __DIR__ . '/.fixture-' . bin2hex(random_bytes(12));
define('ABSPATH', $sandbox . '/wordpress/');
define('WP_CONTENT_DIR', $sandbox . '/content');
define('DB_NAME', 'fixture');
define('ARRAY_A', 'ARRAY_A');
define('XTR_DRIVE_VERSION', '1.0.0');
$_SERVER['DOCUMENT_ROOT'] = $sandbox . '/public';

foreach (['core', 'install', 'http', 'storage', 'tree'] as $module) {
    require dirname(__DIR__) . "/includes/$module.php";
}

check(PHP_INT_SIZE === 8, '需要 64 位 PHP');
check(Core::table('nodes') === 'fixture_xtr_drive_nodes', '使用当前站点前缀');
check(!Install::ready(), '无表版本时不得就绪');
$options['xtr_drive_schema'] = XTR_DRIVE_VERSION;
check(Install::ready(), '表版本正确时应就绪');
check(Core::locked(fn() => Core::locked(fn() => 42)) === 42, '锁可重入');
check(count($wpdb->queries) === 2 && str_contains($wpdb->queries[1], 'RELEASE_LOCK'), '仅最外层释放锁');
$wpdb->busy = true;
rejects('busy', fn() => Core::locked(fn() => null));
$wpdb->busy = false;
rejects('database', fn() => Core::locked(fn() => Core::transaction(fn() => Core::transaction(fn() => null))));
check(str_contains(end($wpdb->queries), 'RELEASE_LOCK'), '异常也释放锁');
check(Core::transaction(fn() => 7) === 7 && end($wpdb->queries) === 'COMMIT', '事务正常提交');
$wpdb->failCommit = true;
rejects('database', fn() => Core::transaction(fn() => null));
check(end($wpdb->queries) === 'ROLLBACK', '提交失败时回滚');
$wpdb->failCommit = false;

$boot = Http::dispatch(['op' => 'boot']);
check(!$boot['admin'] && !$boot['storageReady'] && $boot['storageError'] === '', '访客不应获知存储故障细节');
check($boot['chunkSize'] === 1048576 && $boot['maxSize'] === 4294967296, '分片与上限须完全匹配客户端协议');
$request = ['nonce' => $boot['nonce']];
$management = ['trash', 'mkdir', 'rename', 'move', 'password', 'delete', 'restore', 'purge'];
$uploads = ['upload_init', 'upload_chunk', 'upload_status', 'upload_complete', 'upload_cancel'];
foreach (array_merge(['browse', 'unlock'], $management, $uploads) as $operation) {
    rejects('nonce', fn() => Http::dispatch(['op' => $operation]));
}
foreach ($management as $operation) {
    rejects('forbidden', fn() => Http::dispatch($request + ['op' => $operation, 'admin' => '1']));
    rejects('forbidden', fn() => Tree::handle($operation, []));
}
foreach ($uploads as $operation) {
    rejects('forbidden', fn() => Http::dispatch($request + ['op' => $operation]));
    rejects('forbidden', fn() => Uploads::handle($operation, [], []));
}
$admin = true;
rejects('nonce', fn() => Http::dispatch(['op' => 'delete', 'nonce' => 'invalid']));
rejects('bad_request', fn() => Http::dispatch($request + ['op' => 'browse', 'id' => []]));
rejects('bad_request', fn() => Http::dispatch($request + ['op' => 'cleanup']));
$boot = Http::dispatch(['op' => 'boot']);
check($boot['admin'] && $boot['storageError'] === 'storage_unset', '管理员能看到存储配置错误');
foreach (['zh' => 'zh', 'en' => 'en', 'other' => 'auto'] as $language => $expected) {
    $options[Core::OPTION]['language'] = $language;
    $markup = Http::shortcode();
    check(str_contains($markup, 'data-xtr-drive') && str_contains($markup, 'data-ajax="/wp-admin/admin-ajax.php"')
        && str_contains($markup, 'data-language="' . $expected . '"'), '短代码挂载点与语言');
    check(!str_contains($markup, $boot['nonce']) && !str_contains($markup, 'storage_unset'), '短代码不携带会话数据');
}
foreach (['', '.', '..', 'test/title', 'test\\title', "title\0", "bad\nname"] as $name) {
    rejects('bad_name', fn() => Tree::name($name));
}
check(Tree::name('图集 2027.jpg') === '图集 2027.jpg', '有效的多语言单段名称');
foreach (['image/png' => 'image', 'audio/mpeg' => 'audio', 'video/mp4' => 'video', 'application/pdf' => 'pdf'] as $mime => $kind) {
    check(Transfer::preview($mime) === $kind, "预览 $mime");
}
foreach (['text/html', 'image/svg+xml', 'application/javascript', 'application/octet-stream', ''] as $mime) {
    check(Transfer::preview($mime) === '', "只允许下载 $mime");
}
check(Transfer::preview('image/png', 'test.html') === '', 'MIME 与扩展名不匹配不能预览');
check(Transfer::detect('<html><body>not an image</body></html>') === 'application/octet-stream', '非白名单内容只作附件');
check(Transfer::range('', 0) === [0, -1], '空文件无范围');
check(Transfer::range('bytes=0-0', 20) === [0, 0], '首字节');
check(Transfer::range('bytes=7-99', 20) === [7, 19], '截断上界');
check(Transfer::range('bytes=7-', 20) === [7, 19], '开放右边界');
check(Transfer::range('bytes=-5', 4294967296) === [4294967291, 4294967295], '4 GiB 末尾范围');
foreach (['bytes=20-', 'bytes=8-7', 'bytes=1-3,5-7', 'items=0-1', 'bytes=-0', 'bytes=-'] as $header) {
    rejects('range', fn() => Transfer::range($header, 20));
}
rejects('range', fn() => Transfer::range('bytes=0-', 0));

rejects('too_large', fn() => Http::dispatch($request + [
    'op' => 'upload_init', 'parent' => '0', 'size' => '4294967297', 'name' => 'oversize.bin',
]));
$first = str_repeat('a', Uploads::CHUNK_SIZE);
$tail = 'tail';
$stream = fopen('php://memory', 'w+b');
try {
    $empty = Uploads::digest($stream, 0);
    check($empty['sha256'] === hash('sha256', '') && $empty['fingerprint'] === hash('sha256', ''), '空文件指纹');
    fwrite($stream, $first . $tail);
    $length = strlen($first . $tail);
    $digest = Uploads::digest($stream, $length);
    check($digest['sha256'] === hash('sha256', $first . $tail), '完整内容摘要');
    $manifest = hash('sha256', $first) . hash('sha256', $tail);
    check($digest['fingerprint'] === hash('sha256', $manifest), '按序拼接分片小写十六进制摘要');
    rejects('integrity', fn() => Uploads::digest($stream, $length - 1));
    rejects('integrity', fn() => Uploads::digest($stream, $length + 1));
} finally {
    fclose($stream);
}

if (!mkdir($sandbox, 0700)) {
    throw new \RuntimeException('无法创建隔离目录');
}
try {
    $private = $sandbox . '/public-private';
    $options[Core::OPTION]['storage'] = $private;
    $roots = [ABSPATH, WP_CONTENT_DIR, $_SERVER['DOCUMENT_ROOT']];
    foreach (array_merge($roots, [$private]) as $directory) {
        check(mkdir($directory, 0700), '创建隔离子目录');
    }
    foreach ($roots as $directory) {
        rejects('storage_unsafe', fn() => Storage::root($directory));
    }
    rejects('storage_unsafe', fn() => Storage::root($sandbox));
    rejects('storage_unsafe', fn() => Storage::root('relative-path'));
    rejects('storage_unsafe', fn() => Storage::root("$private/../public"));
    rejects('storage_missing', fn() => Storage::root("$sandbox/missing"));
    if (DIRECTORY_SEPARATOR === '/') {
        check(mkdir("$sandbox/readonly", 0500), '创建只读目录');
        rejects('storage_unwritable', fn() => Storage::root("$sandbox/readonly"));
        check(symlink($_SERVER['DOCUMENT_ROOT'], "$sandbox/link"), '创建目录链接');
        rejects('storage_unsafe', fn() => Storage::root("$sandbox/link"));
    }
    check(Storage::root() === realpath($private), '允许前缀相似但不重叠的私有目录');
    $_SERVER['DOCUMENT_ROOT'] = '';
    rejects('storage_web_root', fn() => Storage::root());
    define('XTR_DRIVE_WEB_ROOT', $sandbox . '/public');
    check(Http::dispatch(['op' => 'boot'])['storageReady'], '显式 Web 根目录可供 CLI 使用');
    require __DIR__ . '/transfer-flow.php';
    rejects('storage', fn() => Storage::path('../invalid'));
    $upload = bin2hex(random_bytes(32));
    Storage::createPart($upload);
    rejects('storage', fn() => Storage::createPart($upload));
    $stream = Storage::open($upload, 0, true);
    try {
        check(fwrite($stream, 'abc') === 3, '写入分片');
        rejects('busy', fn() => Storage::open($upload, 0, true));
    } finally {
        fclose($stream);
    }
    rejects('conflict', fn() => Storage::publish($upload, fn() => throw new DriveError('conflict')));
    check(is_file(Storage::path($upload, true)), '入树失败时保留原分片');
    [$key] = Storage::publish($upload, fn(string $key) => [$key]);
    rejects('storage', fn() => Storage::open($key, 2));
    $stream = Storage::open($key, 3);
    try {
        check(stream_get_contents($stream) === 'abc', '发布后的对象内容');
    } finally {
        fclose($stream);
    }
    $folder = ['path' => '中文/空目录', 'type' => 'folder', 'updated_at' => time()];
    $file = [
        'id' => 7, 'path' => '中文/测试.bin', 'type' => 'file', 'updated_at' => time(),
        'storage_key' => $key, 'size_bytes' => 3,
    ];
    rejects('conflict', fn() => new ZipStream([$folder, $folder]));
    rejects('bad_name', fn() => new ZipStream([['path' => '../bad'] + $file]));
    $zip = new ZipStream([$folder, $file]);
    check($zip->ids() === [7], 'ZIP 计数仅含文件');
    $path = "$sandbox/check.zip";
    $output = fopen($path, 'xb');
    try {
        $zip->stream(static function (string $bytes) use ($output): void {
            check(fwrite($output, $bytes) === strlen($bytes), '写入 ZIP 块');
        });
    } finally {
        fclose($output);
    }
    check(filesize($path) === $zip->size(), 'ZIP 预计算长度与实际相符');
    $archive = new \ZipArchive();
    $open = $archive->open($path, \ZipArchive::CHECKCONS | \ZipArchive::RDONLY);
    check($open === true, "ZipArchive 一致性检查失败，错误码：$open");
    try {
        check($archive->numFiles === 2 && $archive->locateName('中文/空目录/') !== false, 'ZIP 保留 UTF-8 空目录');
        check($archive->getFromName('中文/测试.bin') === 'abc', 'ZIP 保留文件内容');
    } finally {
        $archive->close();
    }
    if (in_array('--sparse-zip64', $argv, true)) {
        $largeUpload = bin2hex(random_bytes(32));
        Storage::createPart($largeUpload);
        $stream = Storage::open($largeUpload, 0, true);
        try {
            check(ftruncate($stream, Uploads::MAX_SIZE), '创建 4 GiB 稀疏输入');
        } finally {
            fclose($stream);
        }
        [$largeKey] = Storage::publish($largeUpload, fn(string $object) => [$object]);
        $largeFile = [
            'id' => 8, 'path' => 'large.bin', 'storage_key' => $largeKey, 'size_bytes' => Uploads::MAX_SIZE,
        ] + $file;
        $zip64 = new ZipStream([$largeFile, $file]);
        $zeros = str_repeat("\0", Uploads::CHUNK_SIZE);
        $largePath = "$sandbox/zip64.zip";
        $output = fopen($largePath, 'xb');
        try {
            $zip64->stream(static function (string $bytes) use ($output, $zeros): void {
                if ($bytes === $zeros) {
                    if (fseek($output, strlen($bytes), SEEK_CUR) !== 0) {
                        throw new \RuntimeException('无法生成稀疏 ZIP64 数据区');
                    }
                } else {
                    check(fwrite($output, $bytes) === strlen($bytes), '写入 ZIP64 元数据与尾文件');
                }
            });
        } finally {
            fclose($output);
        }
        check(filesize($largePath) === $zip64->size(), 'ZIP64 预计算长度');
        $open = $archive->open($largePath, \ZipArchive::CHECKCONS | \ZipArchive::RDONLY);
        check($open === true, "ZIP64 一致性检查失败，错误码：$open");
        try {
            check($archive->statIndex(0)['size'] === Uploads::MAX_SIZE, 'ZIP64 记录完整 4 GiB 大小');
            check($archive->getFromName('中文/测试.bin') === 'abc', '超过 32 位偏移的后续条目可解压');
        } finally {
            $archive->close();
        }
        Storage::remove($largeKey);
    }
    Storage::remove($key);
    Storage::remove($key);
    check(!file_exists(Storage::path($key)), '重复删除幂等');
} finally {
    $children = new \RecursiveDirectoryIterator($sandbox, \FilesystemIterator::SKIP_DOTS);
    foreach (new \RecursiveIteratorIterator($children, \RecursiveIteratorIterator::CHILD_FIRST) as $child) {
        if ($child->isLink() || !$child->isDir()) {
            unlink($child->getPathname());
        } else {
            rmdir($child->getPathname());
        }
    }
    rmdir($sandbox);
}

echo "PHP 离线检查通过：$checks 项。" . PHP_EOL;
