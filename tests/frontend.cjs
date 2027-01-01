'use strict';

const assert = require('node:assert/strict');
const { test } = require('node:test');
const { createHash } = require('node:crypto');
const { readFileSync } = require('node:fs');
const { runInNewContext } = require('node:vm');
const drive = require('../assets/drive.js');

function hash(bytes) {
    return createHash('sha256').update(bytes).digest('hex');
}

test('普通及美化固定链接保留页面与语言参数，分享参数仅出现一次', () => {
    const share = '17'.repeat(16);
    for (const base of ['https://site.invalid/?page_id=23&lang=zh', 'https://site.invalid/drive/?lang=en']) {
        const url = new URL(drive.shareUrl(base + '&xtr_share=old#inside', share));
        assert.deepEqual(url.searchParams.getAll('xtr_share'), [share]);
        assert.equal(url.hash, '');
        assert.equal(drive.shareUrl(url.href, null), base);
    }
});

test('预览与下载地址只带动作、ID 和可选预览开关', () => {
    const endpoint = 'https://site.invalid/wp-admin/admin-ajax.php';
    const download = new URL(drive.fileUrl(endpoint, 42));
    assert.deepEqual(Object.fromEntries(download.searchParams), { action: 'xtr_drive_file', id: '42' });
    assert.equal(drive.fileUrl(endpoint, 42, true), download.href + '&preview=1');
});

test('分享地址不带页面凭证或口令字段', () => {
    const url = new URL('https://site.invalid/?page_id=32');
    for (const key of ['_wpnonce', '_wp_http_referer', 'preview_nonce', 'password', 'post_password']) {
        url.searchParams.append(key, 'discard');
    }
    const share = 'ab'.repeat(16);
    assert.equal(drive.shareUrl(url, share), 'https://site.invalid/?page_id=32&xtr_share=' + share);
});

test('容量单位与 4096 MiB 边界', () => {
    assert.equal(drive.formatBytes(0), '0 B');
    assert.equal(drive.formatBytes(1536), '1.5 KiB');
    assert.equal(drive.formatBytes(4294967296), '4 GiB');
    assert.equal(drive.chunkSize, 1048576);
});

const context = { module: { exports: {} }, TextEncoder, Uint8Array };
runInNewContext(readFileSync(require.resolve('../assets/drive.js'), 'utf8'), context);
for (const [label, helpers] of [['默认', drive], ['无 Web Crypto', context.module.exports]]) {
    test(label + '：空文件、整片、尾片和上传进度与服务端协议一致', async () => {
        const first = Buffer.alloc(1048576, 'a');
        const tail = Buffer.from('tail');
        const progress = [];
        const digests = [];
        assert.equal(await helpers.fingerprint(new Blob([])), hash(''));
        assert.equal(await helpers.fingerprint(new Blob([first])), hash(hash(first)));
        const file = new Blob([first, tail]);
        const digest = await helpers.fingerprint(file, (done, size) => progress.push([done, size]), digests);
        assert.deepEqual(digests, [hash(first), hash(tail)]);
        assert.equal(digest, hash(hash(first) + hash(tail)));
        assert.deepEqual(progress, [[1048576, file.size], [file.size, file.size]]);
        assert.notEqual(await helpers.fingerprint(new Blob([first, 'TAIL'])), digest);
    });
}
