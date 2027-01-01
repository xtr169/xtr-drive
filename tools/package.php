<?php

declare(strict_types=1);

const RELEASE_VERSION = '1.1.0';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

function releaseFiles(string $root): array
{
    $manifest = [
        'xtr-drive.php',
        'includes/core.php',
        'includes/install.php',
        'includes/settings.php',
        'includes/http.php',
        'includes/tree.php',
        'includes/tree-access.php',
        'includes/tree-management.php',
        'includes/captcha.php',
        'includes/captcha-image.php',
        'includes/storage.php',
        'includes/storage-uploads.php',
        'includes/storage-transfer.php',
        'includes/storage-zip.php',
        'assets/drive.css',
        'assets/drive.js',
        'README.md',
        'LICENSE',
        'docs/architecture.md',
    ];
    $files = [];
    foreach ($manifest as $relative) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (realpath($path) !== $path || !is_file($path) || !is_readable($path)) {
            throw new RuntimeException("缺失、链接或不可读：$relative");
        }
        $body = file_get_contents($path);
        if ($body === false || $body === '') {
            throw new RuntimeException("空文件或读取失败：$relative");
        }
        $files['xtr-drive/' . $relative] = $body;
    }
    $plugin = $files['xtr-drive/xtr-drive.php'];
    $headers = [
        'Plugin Name' => 'XTR Drive',
        'Version' => RELEASE_VERSION,
        'Author' => 'xtr169',
        'License' => 'GPL-2.0-or-later',
    ];
    foreach ($headers as $label => $expected) {
        if (!preg_match('~^[ \t/*#]*' . $label . ':[ \t]*(.+)$~mi', $plugin, $matches)
            || trim($matches[1]) !== $expected) {
            throw new RuntimeException("插件头应为 $label: $expected");
        }
    }
    if (!str_contains($plugin, "define('XTR_DRIVE_VERSION', '" . RELEASE_VERSION . "');")) {
        throw new RuntimeException('插件运行版本与发布版本不一致。');
    }
    return $files;
}

function verifyRelease(string $path, array $files): void
{
    $archive = new ZipArchive();
    if ($archive->open($path, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('无法重新打开 ZIP。');
    }
    try {
        if ($archive->numFiles !== count($files)) {
            throw new RuntimeException('ZIP 条目数不符。');
        }
        foreach (array_keys($files) as $index => $name) {
            if ($archive->getNameIndex($index) !== $name || $archive->getFromIndex($index) !== $files[$name]) {
                throw new RuntimeException("ZIP 路径或内容不符：$name");
            }
        }
    } finally {
        $archive->close();
    }
}

function packageRelease(bool $build): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('打包需要 PHP zip 扩展。');
    }
    $root = dirname(__DIR__);
    $files = releaseFiles($root);
    $directory = $build ? $root . DIRECTORY_SEPARATOR . 'dist' : __DIR__;
    if (is_link($directory) || (!is_dir($directory) && !mkdir($directory, 0755))) {
        throw new RuntimeException('发布目录不可用。');
    }
    $output = $directory . DIRECTORY_SEPARATOR . 'xtr-drive-' . RELEASE_VERSION . '.zip';
    $temporary = $directory . DIRECTORY_SEPARATOR . '.xtr-drive-' . bin2hex(random_bytes(12)) . '.zip';
    $archive = new ZipArchive();
    if ($archive->open($temporary, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
        throw new RuntimeException('无法创建临时 ZIP。');
    }
    try {
        foreach ($files as $name => $body) {
            if (!$archive->addFromString($name, $body)
                || !$archive->setMtimeName($name, 946728000)
                || !$archive->setExternalAttributesName($name, ZipArchive::OPSYS_UNIX, 0100644 << 16)) {
                throw new RuntimeException("无法写入：$name");
            }
        }
        if (!$archive->close()) {
            throw new RuntimeException('保存 ZIP 失败。');
        }
        verifyRelease($temporary, $files);
        if ($build && (file_exists($output) || is_link($output) || !rename($temporary, $output))) {
            throw new RuntimeException('无法写入发布包，不覆盖已有文件。');
        }
        echo '已校验 ' . count($files) . ' 个文件。' . ($build ? "输出：$output" : '未保留产物。') . PHP_EOL;
    } finally {
        unset($archive);
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

try {
    $mode = $argv[1] ?? '--check';
    if ($argc > 2 || !in_array($mode, ['--check', '--build'], true)) {
        throw new InvalidArgumentException('用法：php tools/package.php [--check|--build]');
    }
    packageRelease($mode === '--build');
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
