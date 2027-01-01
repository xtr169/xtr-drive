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

test('网盘标题按当前语言独立选择，缺省及空白标题不借用另一种语言', () => {
    const titles = { titleZh: '  我的云盘  ', titleEn: 'Files & Photos' };
    assert.equal(drive.driveTitle(titles, 'zh'), '我的云盘');
    assert.equal(drive.driveTitle(titles, 'en'), 'Files & Photos');
    assert.equal(drive.driveTitle({ titleEn: 'Files' }, 'zh'), 'XTR Drive');
    assert.equal(drive.driveTitle({ titleZh: '文件', titleEn: '  ' }, 'en'), 'XTR Drive');
});

test('普通及美化固定链接保留页面与语言参数，分享参数仅出现一次', () => {
    const share = '17'.repeat(16);
    for (const base of ['https://site.invalid/?page_id=23&lang=zh', 'https://site.invalid/drive/?lang=en']) {
        const url = new URL(drive.shareUrl(base + '&xtr_share=old#inside', share));
        assert.deepEqual(url.searchParams.getAll('xtr_share'), [share]);
        assert.equal(url.hash, '');
        assert.equal(drive.shareUrl(url.href, null), base);
    }
});

test('预览与下载 URL 仅在有授权时携带本次票据', () => {
    const endpoint = 'https://site.invalid/wp-admin/admin-ajax.php';
    const download = new URL(drive.fileUrl(endpoint, 42));
    assert.deepEqual(Object.fromEntries(download.searchParams), { action: 'xtr_drive_file', id: '42' });
    assert.equal(drive.fileUrl(endpoint, 42, true), download.href + '&preview=1');
    const ticket = 'ab'.repeat(32);
    for (const preview of [true, false]) {
        const url = new URL(drive.fileUrl(endpoint, 42, preview, ticket));
        assert.deepEqual(Object.fromEntries(url.searchParams), {
            action: 'xtr_drive_file', id: '42', ...(preview ? { preview: '1' } : {}), ticket
        });
    }
});

test('分享地址不带凭证、口令、验证码或传输票据', () => {
    const url = new URL('https://site.invalid/?page_id=32');
    for (const key of ['_wpnonce', '_wp_http_referer', 'preview_nonce', 'password', 'post_password',
        'ticket', 'challenge', 'answer', 'nonce']) {
        url.searchParams.append(key, 'discard');
    }
    const share = 'ab'.repeat(16);
    assert.equal(drive.shareUrl(url, share), 'https://site.invalid/?page_id=32&xtr_share=' + share);
});

test('传输目标区分下载、预览与打包，打包使用点击时的完整去重选择', () => {
    for (const scope of ['download', 'preview', 'zip']) {
        assert.deepEqual(drive.transferTarget(scope, [42]), { scope, ids: '42' });
    }
    const selected = [19, 3, 3, 100];
    const target = drive.transferTarget('zip', selected);
    assert.deepEqual(selected, [19, 3, 3, 100]);
    selected.splice(0, selected.length, 8);
    assert.deepEqual(target, { scope: 'zip', ids: '3,19,100' });
});

const image = 'data:image/png;base64,iVBORw0KGgo=';
const target = drive.transferTarget('zip', [3, 8]);

test('仅服务器明确免验时直接开始；换图后仅最新挑战能启动一次传输', async () => {
    const calls = [];
    const starts = [];
    const start = ticket => starts.push(ticket);
    const request = async (op, fields) => {
        calls.push([op, fields]);
        return op === 'captcha' ? { image, challenge: 'code-' + calls.length } : { ticket: 'single' };
    };
    assert.equal(drive.transferGate(false, target, request, start), null);
    assert.deepEqual(starts, ['']);
    const gate = drive.transferGate(undefined, target, request, start);
    await gate.verify('AB23');
    assert.equal(await gate.refresh(), image);
    assert.equal(await gate.refresh(), image);
    await Promise.all([gate.verify('aB23'), gate.verify('aB23')]);
    await gate.verify('aB23');
    assert.deepEqual(calls, [
        ['captcha', target], ['captcha', { ...target, previous: 'code-1' }],
        ['captcha_verify', { ...target, challenge: 'code-2', answer: 'aB23' }]
    ]);
    assert.deepEqual(starts, ['', 'single']);
});

test('取消后忽略迟到的换图或验证结果', async () => {
    for (const delayed of ['captcha', 'captcha_verify']) {
        let finish;
        const gate = drive.transferGate(true, target, op => op === delayed
            ? new Promise(resolve => { finish = resolve; })
            : { image, challenge: 'first' }, () => assert.fail('取消后不能启动传输'));
        if (delayed === 'captcha_verify') await gate.refresh();
        const pending = delayed === 'captcha' ? gate.refresh() : gate.verify('AB23');
        gate.cancel();
        finish({ image, challenge: 'stale', ticket: 'stale' });
        assert.equal(await pending, undefined);
        await gate.verify('AB23');
    }
});

test('答错、网络故障及缺失票据均不自动重试，需换图并重新提交', async () => {
    for (const failure of ['captcha_invalid', 'network', 'empty']) {
        let attempts = 0;
        const started = [];
        const gate = drive.transferGate(true, target, op => {
            if (op === 'captcha') return { image, challenge: 'code-' + attempts };
            if (++attempts > 1) return { ticket: 'retried' };
            if (failure === 'empty') return {};
            throw new Error(failure);
        }, ticket => started.push(ticket));
        await gate.refresh();
        await assert.rejects(gate.verify('AB23'));
        await gate.verify('AB23');
        assert.equal(attempts, 1);
        assert.deepEqual(started, []);
        await gate.refresh();
        await gate.verify('AB23');
        assert.deepEqual(started, ['retried']);
    }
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
