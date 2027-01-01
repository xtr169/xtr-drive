<?php

namespace XTRDrive;

if (PHP_SAPI !== 'cli' || !defined('ABSPATH') || !isset($sandbox, $request, $fetch)) {
    exit(1);
}

// Use a real, small PNG as the uploaded object for the preview and Range tests.
$image = CaptchaImage::render('AB23');
$png = base64_decode(substr($image, strlen('data:image/png;base64,')), true);
check(str_starts_with($image, 'data:image/png;base64,') && getimagesizefromstring($png)[2] === IMAGETYPE_PNG,
    '验证码为本地 PNG 图片');
check(!str_contains($png, 'AB23') && $image !== CaptchaImage::render('AB23'), '图片无明文答案且带随机干扰');
if (function_exists('imagecreatefromstring')) {
    check(imagecreatefromstring($png) !== false, '独立 PNG 解码器可读取验证码');
}
$answer = CaptchaImage::answer();
check((bool) preg_match('/^(?=.*[A-Z])(?=.*[0-9])[A-Z0-9]{4}$/D', $answer), '验证码为四位字母数字组合');
check(file_put_contents(Storage::path($wpdb->node['storage_key']), $png) === strlen($png), '写入预览样本');
$wpdb->node = ['name' => 'preview.png', 'mime_type' => 'image/png', 'size_bytes' => strlen($png),
    'sha256' => hash('sha256', $png)] + $wpdb->node;
$admin = false;
$userId = 8;
check($fetch('GET') === $png, '普通登录用户免验证码下载');
$userId = 0;
$options[Core::OPTION]['captcha'] = '0';
check($fetch('GET') === $png, '显式关闭验证后游客免验下载');
$options[Core::OPTION]['captcha'] = '1';
$counts = static fn() => count(preg_grep('/SET download_count/', $wpdb->queries));
$before = $counts();
$target = ['ids' => (string) $node['id']];
$issue = static function (string $scope, string $previous = '') use ($wpdb, $request, $target): string {
    $result = Http::dispatch($request + $target + ['op' => 'captcha', 'scope' => $scope, 'previous' => $previous]);
    $challenge = $result['challenge'];
    check(count($result) === 2 && str_starts_with($result['image'], 'data:image/png;base64,')
        && preg_match('/^[a-f0-9]{64}$/D', $challenge), '仅返回随机挑战标识与图片');
    // Replace only the isolated in-memory row's answer. The real generator has no test mode.
    $key = hash('sha256', $challenge);
    check(isset($wpdb->captcha[$key]) && $wpdb->captcha[$key]['answer_hash'] !== '', '挑战仅以摘要索引');
    $wpdb->captcha[$key]['answer_hash'] = (new \ReflectionMethod(Captcha::class, 'answerHash'))
        ->invoke(null, $challenge, 'AB23');
    return $challenge;
};
$verify = static fn(string $scope, string $challenge, string $answer = 'aB23'): string =>
    Http::dispatch($request + $target + ['op' => 'captcha_verify'] + compact('scope', 'challenge', 'answer'))['ticket'];
$archive = static function (string $ticket = '') use ($node): string {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    ob_start();
    try {
        Transfer::zip([$node['id']], $ticket);
        return ob_get_contents();
    } finally {
        ob_end_clean();
    }
};

foreach (['GET', 'HEAD'] as $method) {
    foreach ([true, false] as $preview) {
        rejects('captcha_required', fn() => $fetch($method, '', '', $preview));
        rejects('captcha_required', fn() => $fetch($method, 'bytes=9-', str_repeat('f', 64), $preview));
    }
}
rejects('captcha_required', fn() => $archive());
$limited = $issue('download');
$wpdb->attempts = 31;
rejects('rate_limited', fn() => $issue('preview'));
rejects('rate_limited', fn() => $verify('download', $limited));
$wpdb->attempts = 1;
$old = $issue('download');
$fresh = $issue('download', $old);
rejects('captcha_invalid', fn() => $verify('download', $old));
rejects('captcha_invalid', fn() => $verify('download', $fresh, 'AB24'));
rejects('captcha_invalid', fn() => $verify('download', $fresh));
$expired = $issue('download');
$wpdb->captcha[hash('sha256', $expired)]['expires_at'] = 1;
rejects('captcha_invalid', fn() => $verify('download', $expired));
rejects('captcha_invalid', fn() => $verify('preview', $issue('download')));
$challenge = $issue('download');
$visitor = $_COOKIE;
$_COOKIE = [];
rejects('captcha_cookie', fn() => $verify('download', $challenge));
$issue('download');
$otherVisitor = $_COOKIE;
rejects('captcha_invalid', fn() => $verify('download', $challenge));
$_COOKIE = $visitor;
$challenge = $issue('download');
$download = $verify('download', $challenge);
rejects('captcha_invalid', fn() => $verify('download', $challenge));
$_COOKIE = [];
rejects('captcha_required', fn() => $fetch('GET', '', $download));
$_COOKIE = $otherVisitor;
rejects('captcha_required', fn() => $fetch('GET', '', $download));
$_COOKIE = $visitor;
$wpdb->last_error = 'fixture database failure';
rejects('captcha_unavailable', fn() => $fetch('GET', '', $download));
$wpdb->last_error = '';
rejects('captcha_required', fn() => $fetch('GET', '', $download, true));
rejects('captcha_required', fn() => $archive($download));
check($fetch('HEAD', '', $download) === '', '已授权 HEAD 不输出内容且不启动下载');
rejects('captcha_required', fn() => $fetch('GET', 'bytes=5-', $download));
rejects('range', fn() => $fetch('GET', 'bytes=8-2', $download));
check($fetch('GET', 'bytes=0-4', $download) === substr($png, 0, 5), '已授权从零开始的 Range 启动下载');
check($fetch('HEAD', 'bytes=5-', $download) === '', '中途中断后仍支持 HEAD 检查');
$_SERVER['HTTP_IF_RANGE'] = '"outdated"';
rejects('captcha_required', fn() => $fetch('GET', 'bytes=5-', $download));
unset($_SERVER['HTTP_IF_RANGE']);
check($fetch('GET', 'bytes=5-', $download) === substr($png, 5), '下载后可续传指定偏移');
foreach (['', 'bytes=0-', 'bytes=-5'] as $range) {
    rejects('captcha_required', fn() => $fetch('GET', $range, $download));
}
$wpdb->captcha[hash('sha256', $download)]['expires_at'] = 1;
rejects('captcha_required', fn() => $fetch('GET', 'bytes=7-', $download));
$complete = $verify('download', $issue('download'));
check($fetch('GET', '', $complete) === $png, '新一次验证可启动完整下载');
rejects('captcha_required', fn() => $fetch('GET', '', $complete));
$preview = $verify('preview', $issue('preview'));
rejects('captcha_required', fn() => $fetch('GET', '', $preview));
check($fetch('GET', '', $preview, true) === $png && $fetch('GET', '', $preview, true) === $png
    && $fetch('GET', 'bytes=9-13', $preview, true) === substr($png, 9, 5), '预览可重载及拖动');
$wpdb->captcha[hash('sha256', $preview)]['expires_at'] = 1;
rejects('captcha_required', fn() => $fetch('HEAD', '', $preview, true));

// A one-page PDF with a real cross-reference table, read in the order a viewer can request it.
$pdf = "%PDF-1.4\n";
$xref = "xref\n0 4\n0000000000 65535 f \n";
foreach ([
    1 => '/Type /Catalog /Pages 2 0 R',
    2 => '/Type /Pages /Kids [3 0 R] /Count 1',
    3 => '/Type /Page /Parent 2 0 R /Resources << >> /MediaBox [0 0 200 200]',
] as $index => $object) {
    $xref .= sprintf("%010d 00000 n \n", strlen($pdf));
    $pdf .= "$index 0 obj\n<< $object >>\nendobj\n";
}
$pdf .= $xref . "trailer\n<< /Size 4 /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
check(file_put_contents(Storage::path($wpdb->node['storage_key']), $pdf) === strlen($pdf), '写入 PDF 样本');
$wpdb->node = ['name' => 'page.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($pdf),
    'sha256' => hash('sha256', $pdf)] + $wpdb->node;
$pdfTicket = $verify('preview', $issue('preview'));
check($fetch('HEAD', '', $pdfTicket, true) === '' && $fetch('GET', 'bytes=-64', $pdfTicket, true) === substr($pdf, -64)
    && $fetch('GET', 'bytes=0-7', $pdfTicket, true) === '%PDF-1.4'
    && $fetch('GET', '', $pdfTicket, true) === $pdf, 'PDF 支持 HEAD、先读尾部、回读文件头和整页重载');
rejects('captcha_required', fn() => $fetch('GET', '', $pdfTicket));
check($counts() === $before + 2, '预览、HEAD、续传与拒绝请求不增加下载次数');
$zipTicket = $verify('zip', $issue('zip'));
check(str_starts_with($archive($zipTicket), "PK\x03\x04"), '一次授权输出真实 ZIP');
rejects('captcha_required', fn() => $archive($zipTicket));
check($counts() === $before + 3, '重复 ZIP 不增加下载次数');
$admin = true;
