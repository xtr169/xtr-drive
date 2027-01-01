<?php

namespace XTRDrive;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !isset($sandbox, $request)) {
    exit(1);
}

$init = $request + [
    'op' => 'upload_init', 'parent' => '0', 'name' => 'fixture.bin',
    'size' => (string) $length, 'fingerprint' => $digest['fingerprint'],
];
$limit = Http::dispatch(['size' => '4294967296'] + $init);
check($limit['received'] === 0, '允许初始化 4096 MiB 上传');
Http::dispatch($request + ['op' => 'upload_cancel', 'upload' => $limit['upload']]);
check(!file_exists(Storage::path($limit['upload'], true)), '取消时删除残片');
$chunk = static function (string $id, int $offset, string $body) use ($sandbox, $request): array {
    $path = $sandbox . '/request.bin';
    check(file_put_contents($path, $body) === strlen($body), '写入模拟请求体');
    return Http::dispatch($request + [
        'op' => 'upload_chunk', 'offset' => (string) $offset, 'upload' => $id, 'sha256' => hash('sha256', $body),
    ], ['chunk' => ['tmp_name' => $path, 'size' => strlen($body), 'error' => UPLOAD_ERR_OK]]);
};
$session = Http::dispatch($init)['upload'];
$chunk($session, 0, $first);
rejects('offset', fn() => $chunk($session, 0, $first));
$resume = Http::dispatch($init);
check($resume['upload'] === $session && $resume['received'] === strlen($first), '同会话重选从已收字节继续');
$chunk($session, strlen($first), strtoupper($tail));
rejects('integrity', fn() => Http::dispatch($request + ['op' => 'upload_complete', 'upload' => $session]));
check(!$wpdb->upload && !$wpdb->node, '分片各自合法但整文件不一致时不入树');
$session = Http::dispatch($init)['upload'];
$chunk($session, 0, $first);
$chunk($session, strlen($first), $tail);
$node = Http::dispatch($request + ['op' => 'upload_complete', 'upload' => $session])['node'];
check($node['size'] === $length && $wpdb->node['sha256'] === $digest['sha256'], '合并后大小与校验值');
$fetch = static function (string $method, string $range = '', string $ticket = '', bool $preview = false) use ($node): string {
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['HTTP_RANGE'] = $range;
    ob_start();
    try {
        Transfer::file($node['id'], $preview, $ticket);
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
};
check($fetch('HEAD') === '', 'HEAD 不发送文件体');
check($fetch('GET', 'bytes=-4') === $tail && http_response_code() === 206, 'Range 实际响应');
check($fetch('GET') === $first . $tail, '完整下载内容');
check(count(preg_grep('/SET download_count/', $wpdb->queries)) === 1, 'HEAD 与后续范围请求不计下载');
require __DIR__ . '/captcha-flow.php';
Storage::remove($wpdb->node['storage_key']);
