(() => {
    'use strict';

    const chunkSize = 1024 * 1024;

    function formatBytes(bytes) {
        const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        let amount = Number(bytes);
        let unit = 0;
        while (amount >= 1024 && unit < units.length - 1) {
            amount /= 1024;
            unit++;
        }
        return Number(amount.toFixed(2)) + ' ' + units[unit];
    }

    function driveTitle(dataset, locale) {
        return (locale === 'zh' ? dataset.titleZh : dataset.titleEn)?.trim() || 'XTR Drive';
    }

    function shareUrl(url, share) {
        const direct = new URL(url);
        direct.hash = '';
        for (const key of ['_wpnonce', '_wp_http_referer', 'preview_nonce', 'password', 'post_password',
            'nonce', 'ticket', 'challenge', 'previous', 'answer']) {
            direct.searchParams.delete(key);
        }
        if (share) direct.searchParams.set('xtr_share', share);
        else direct.searchParams.delete('xtr_share');
        return direct.href;
    }

    function fileUrl(endpoint, id, preview = false, ticket = '') {
        const stream = new URL(endpoint);
        stream.searchParams.set('action', 'xtr_drive_file');
        stream.searchParams.set('id', id);
        if (preview) stream.searchParams.set('preview', '1');
        else stream.searchParams.delete('preview');
        if (ticket) stream.searchParams.set('ticket', ticket);
        else stream.searchParams.delete('ticket');
        return stream.href;
    }

    function transferTarget(scope, ids) {
        return { scope, ids: [...new Set(ids)].sort((a, b) => a - b).join(',') };
    }

    // Each click owns one gate; a response can only start that particular transfer once.
    function transferGate(required, target, request, start) {
        if (required === false) {
            start('');
            return null;
        }
        let active = true;
        let pending = false;
        let challenge = '';
        return {
            cancel() {
                active = false;
                challenge = '';
            },
            async refresh() {
                if (!active || pending) return;
                pending = true;
                const fields = { ...target };
                if (challenge) fields.previous = challenge;
                challenge = '';
                try {
                    const result = await request('captcha', fields);
                    if (!active) return;
                    if (typeof result?.challenge !== 'string' || !result.challenge ||
                        typeof result.image !== 'string' || !result.image.startsWith('data:image/png;base64,')) {
                        throw new Error('captcha_unavailable');
                    }
                    challenge = result.challenge;
                    return result.image;
                } finally {
                    pending = false;
                }
            },
            async verify(answer) {
                if (!active || pending || !challenge) return;
                pending = true;
                const fields = { ...target, challenge, answer };
                challenge = '';
                try {
                    const result = await request('captcha_verify', fields);
                    if (!active) return;
                    if (typeof result?.ticket !== 'string' || !result.ticket) throw new Error('captcha_unavailable');
                    active = false;
                    start(result.ticket);
                } finally {
                    pending = false;
                }
            }
        };
    }

    function hex(bytes) {
        return Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
    }

    function localSha256(bytes) {
        const constants = [
            0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
            0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
            0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
            0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
            0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
            0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
            0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
            0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2
        ];
        const hash = new Uint32Array([
            0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
            0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19
        ]);
        const padded = new Uint8Array(Math.ceil((bytes.length + 9) / 64) * 64);
        padded.set(bytes);
        padded[bytes.length] = 128;
        const view = new DataView(padded.buffer);
        view.setUint32(padded.length - 4, bytes.length * 8);
        const words = new Uint32Array(64);
        const rotate = (value, count) => (value >>> count) | (value << (32 - count));
        for (let start = 0; start < padded.length; start += 64) {
            for (let index = 0; index < 16; index++) {
                words[index] = view.getUint32(start + index * 4);
            }
            for (let index = 16; index < 64; index++) {
                const early = words[index - 15];
                const late = words[index - 2];
                const low = rotate(early, 7) ^ rotate(early, 18) ^ (early >>> 3);
                const high = rotate(late, 17) ^ rotate(late, 19) ^ (late >>> 10);
                words[index] = words[index - 16] + low + words[index - 7] + high;
            }
            let [first, second, third, fourth, fifth, sixth, seventh, eighth] = hash;
            for (let index = 0; index < 64; index++) {
                const choice = (fifth & sixth) ^ (~fifth & seventh);
                const sigma1 = rotate(fifth, 6) ^ rotate(fifth, 11) ^ rotate(fifth, 25);
                const temp1 = eighth + sigma1 + choice + constants[index] + words[index];
                const majority = (first & second) ^ (first & third) ^ (second & third);
                const sigma0 = rotate(first, 2) ^ rotate(first, 13) ^ rotate(first, 22);
                eighth = seventh;
                seventh = sixth;
                sixth = fifth;
                fifth = (fourth + temp1) >>> 0;
                fourth = third;
                third = second;
                second = first;
                first = (temp1 + sigma0 + majority) >>> 0;
            }
            const state = [first, second, third, fourth, fifth, sixth, seventh, eighth];
            for (let index = 0; index < 8; index++) hash[index] += state[index];
        }
        return Array.from(hash, value => value.toString(16).padStart(8, '0')).join('');
    }

    async function sha256(buffer) {
        const bytes = buffer instanceof Uint8Array ? buffer : new Uint8Array(buffer);
        if (!globalThis.crypto?.subtle) return localSha256(bytes);
        return hex(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)));
    }

    async function fingerprint(file, progress = () => {}, digests = []) {
        for (let offset = digests.length * chunkSize; offset < file.size; offset += chunkSize) {
            const end = Math.min(offset + chunkSize, file.size);
            const data = await file.slice(offset, end).arrayBuffer();
            digests.push(await sha256(data));
            progress(end, file.size);
        }
        return sha256(new TextEncoder().encode(digests.join('')));
    }

    if (typeof module !== 'undefined' && module.exports) {
        module.exports = { fingerprint, shareUrl, formatBytes, fileUrl, sha256, chunkSize,
            driveTitle, transferTarget, transferGate };
    }
    if (typeof document === 'undefined') return;

    const labels = {
        root: ['全部文件', 'All files'],
        language: ['Switch to English', '切换到中文'],
        refresh: ['刷新', 'Refresh'],
        trash: ['回收站', 'Trash'],
        upload: ['上传文件', 'Upload files'],
        folders: ['上传文件夹', 'Upload folder'],
        mkdir: ['新建文件夹', 'New folder'],
        create: ['创建', 'Create'],
        search: ['搜索当前目录及子目录', 'Search this folder and subfolders'],
        clearSearch: ['清除搜索', 'Clear search'],
        results: ['搜索结果', 'Results'],
        sort: ['排序方式', 'Sort by'],
        name: ['名称', 'Name'],
        size: ['大小', 'Size'],
        updated: ['更新时间', 'Modified'],
        downloads: ['下载次数', 'Downloads'],
        asc: ['升序', 'Ascending'],
        desc: ['降序', 'Descending'],
        selectAll: ['选择本页可下载项', 'Select downloadable items on this page'],
        select: ['选择', 'Select'],
        selection: ['已选', 'Selected'],
        clear: ['取消选择', 'Clear selection'],
        zip: ['打包下载', 'Download ZIP'],
        zipLimit: ['一次最多选择 200 项。', 'Select up to 200 items at once.'],
        items: ['项目', 'Items'],
        previous: ['上一页', 'Previous page'],
        next: ['下一页', 'Next page'],
        empty: ['这个文件夹还是空的', 'This folder is empty'],
        noResults: ['没有找到匹配的项目', 'No matches found'],
        emptyTrash: ['回收站是空的', 'Trash is empty'],
        drag: ['可将文件或整个文件夹拖放到这里', 'Drop files or entire folders here'],
        resumeHint: ['续传时请回到原目录，重新选择相同文件。', 'To resume, select the same files in the original folder.'],
        loading: ['正在加载…', 'Loading…'],
        retry: ['重试', 'Retry'],
        close: ['关闭', 'Close'],
        cancel: ['取消', 'Cancel'],
        save: ['保存', 'Save'],
        done: ['操作已完成', 'Done'],
        folder: ['文件夹', 'Folder'],
        file: ['文件', 'File'],
        open: ['打开文件夹', 'Open folder'],
        lockedItem: ['已锁定', 'Locked'],
        protected: ['受密码保护', 'Password protected'],
        inherited: ['继承上级密码', 'Protected by a parent folder'],
        unlock: ['解锁', 'Unlock'],
        password: ['访问密码', 'Access password'],
        optional: ['访问密码（选填）', 'Access password (optional)'],
        unlockHint: ['请输入此项目的访问密码以继续。', 'Enter the password for this item to continue.'],
        setPassword: ['设置密码', 'Set password'],
        changePassword: ['修改密码', 'Change password'],
        removePassword: ['取消本级密码', 'Remove local password'],
        passwordHint: ['上级目录的密码始终有效。本级密码是额外保护。', 'Parent passwords always apply. A local password adds protection.'],
        removeHint: ['只移除此项的密码，上级目录的保护不变。', 'Remove only this password. Parent protection remains.'],
        share: ['复制分享链接', 'Copy share link'],
        copied: ['已复制分享链接', 'Link copied'],
        copyHint: ['请选择并手动复制以下链接。', 'Select and copy this link manually.'],
        captcha: ['图片验证', 'Image verification'],
        captchaImage: ['验证码图片', 'Verification image'],
        captchaRefresh: ['换一张', 'New image'],
        captchaCode: ['验证码', 'Verification code'],
        captchaHint: ['请输入图中的 4 位字母和数字，不区分大小写。', 'Enter the 4 characters in the image. Uppercase or lowercase is fine.'],
        captcha_required: ['此操作需要重新验证，请再次点击。', 'Verification required. Please start this action again.'],
        captcha_invalid: ['验证码错误或已过期，请输入新图中的字符。', 'Incorrect or expired code. Enter the code from the new image.'],
        captcha_cookie: ['请允许本站使用 Cookie，然后换一张验证码重试。', 'Allow cookies for this site, then request a new image.'],
        captcha_unavailable: ['验证码不可用，请换一张或稍后重试。', 'Verification unavailable. Request a new image or try again later.'],
        download: ['下载', 'Download'],
        requested: ['已请求下载，请留意浏览器下载提示。', 'Download requested. Check your browser’s downloads.'],
        preview: ['预览', 'Preview'],
        previewError: ['预览不可用，请刷新或下载查看。', 'Preview unavailable. Refresh or download the file.'],
        manage: ['管理', 'Manage'],
        rename: ['重命名', 'Rename'],
        move: ['移动', 'Move'],
        moveHere: ['移动到这里', 'Move here'],
        noFolders: ['本页没有其他可选文件夹', 'No other folders on this page'],
        delete: ['移至回收站', 'Move to trash'],
        deleteHint: ['此项及其内容可在回收站中恢复。', 'This item and its contents can be restored from trash.'],
        restore: ['恢复', 'Restore'],
        restoreHint: ['将此项恢复到原目录。', 'Restore this item to its original folder.'],
        purge: ['彻底删除', 'Delete forever'],
        purgeHint: ['将永久删除此项及其所有内容，无法撤销。', 'Permanently delete this item and its contents? This cannot be undone.'],
        queue: ['上传队列', 'Uploads'],
        reading: ['正在读取目录…', 'Reading folders…'],
        waiting: ['等待上传', 'Queued'],
        hashing: ['校验文件', 'Checking file'],
        sending: ['上传中', 'Uploading'],
        finishing: ['服务端校验中…', 'Verifying on server…'],
        completed: ['已完成', 'Completed'],
        paused: ['已暂停', 'Paused'],
        pause: ['暂停', 'Pause'],
        resume: ['继续', 'Resume'],
        removeDone: ['清除已完成', 'Clear completed'],
        cancelling: ['正在取消…', 'Cancelling…'],
        cancellingFailed: ['取消失败，请重试。', 'Could not cancel. Try again.'],
        bad_request: ['请求无效，请刷新后重试。', 'Invalid request. Refresh and try again.'],
        bad_name: ['名称无效，请修改后重试。', 'Please choose another name.'],
        not_found: ['项目不存在或已被移除。', 'Item not found or removed.'],
        forbidden: ['访问受限，请刷新后重试。', 'Access denied. Refresh and try again.'],
        nonce: ['会话已失效，请刷新后重试。', 'Session expired. Refresh and try again.'],
        locked: ['请先解锁所有相关项目。', 'Unlock all protected items first.'],
        wrong_password: ['密码不正确，请重试。', 'Incorrect password. Try again.'],
        rate_limited: ['尝试过于频繁，请稍后再试。', 'Too many attempts. Please wait and try again.'],
        conflict: ['已有同名项目，请更名后重试。', 'That name is already in use. Choose another name.'],
        cycle: ['不能移入自身或下级目录。', 'Cannot move into itself or a subfolder.'],
        busy: ['服务器繁忙，请稍后再试。', 'Server busy. Try again later.'],
        database: ['数据库暂不可用。', 'Database unavailable.'],
        storage: ['存储暂不可用，请联系管理员。', 'Storage unavailable. Contact the site administrator.'],
        storage_unset: ['请先在后台设置私有存储目录。', 'Configure a private storage folder in Settings.'],
        storage_missing: ['配置的存储目录不存在。', 'The configured storage folder does not exist.'],
        storage_unsafe: ['存储路径不安全，请检查设置。', 'Unsafe storage path. Check your settings.'],
        storage_unwritable: ['存储目录不可写，请检查权限。', 'Storage is not writable. Check permissions.'],
        storage_web_root: ['请配置 XTR_DRIVE_WEB_ROOT。', 'Configure XTR_DRIVE_WEB_ROOT.'],
        too_large: ['超出允许的大小限制。', 'Size limit exceeded.'],
        upload_expired: ['上传会话已过期，请重试。', 'Upload expired. Please retry.'],
        offset: ['上传进度不一致，请重试。', 'Upload offset mismatch. Please retry.'],
        integrity: ['文件校验失败，请重新选择原文件。', 'Verification failed. Select the original file again.'],
        unsupported: ['浏览器或服务器不支持此操作。', 'Unsupported browser or server operation.'],
        range: ['请求的文件范围无效。', 'Invalid file range.'],
        network: ['连接失败，请检查网络后重试。', 'Connection failed. Check your network and retry.'],
        internal: ['操作失败，请稍后重试。', 'Something went wrong. Please try again.']
    };

    const paths = {
        drive: 'M7 19a5 5 0 0 1-1-9.9 6.5 6.5 0 0 1 12.6 1.3A4.4 4.4 0 0 1 18 19H7Zm5-4V9m-3 3 3-3 3 3',
        refresh: 'M20 4v5h-5M4 20v-5h5M5 9a8 8 0 0 1 14-2l1 2M4 15l1 2a8 8 0 0 0 14-2',
        trash: 'M3 6h18M9 6V3h6v3M5 6l1 14h12l1-14M10 10v6m4-6v6',
        root: 'm3 11 9-8 9 8M5 10v11h5v-7h4v7h5V10',
        folder: 'M3 6a2 2 0 0 1 2-2h5l3 3h6a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2ZM3 10h18',
        file: 'M5 3h9l5 5v13H5ZM14 3v6h5M9 13h6m-6 4h4',
        image: 'M3 4h18v16H3ZM3 17l6-6 4 4 3-3 5 5M16 8h.1',
        audio: 'M9 18V6l11-3v12M9 18a3 3 0 1 1-6 0 3 3 0 0 1 6 0m11-3a3 3 0 1 1-6 0 3 3 0 0 1 6 0',
        video: 'M3 5h12v14H3ZM15 10l6-3v10l-6-3',
        pdf: 'M5 3h9l5 5v13H5ZM14 3v6h5M8 17q5-8 6 0l-6-3',
        upload: 'M12 15V3M7 8l5-5 5 5M4 14v6h16v-6',
        folders: 'M3 20V5h7l3 3h8v12h-5m-8 0H3m9 1v-9m-3 3 3-3 3 3',
        mkdir: 'M3 5h7l3 3h8v12H3Zm9 6v6m-3-3h6',
        close: 'M6 6l12 12M6 18 18 6',
        next: 'm9 6 6 6-6 6',
        previous: 'm15 6-6 6 6 6',
        search: 'M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0m-2 5 6 6',
        asc: 'M5 19V5M2 8l3-3 3 3m3-2h3m-3 6h6m-6 6h10',
        desc: 'M5 5v14m-3-3 3 3 3-3m3-10h10m-10 6h6m-6 6h3',
        locked: 'M5 10h14v11H5ZM8 10V7a4 4 0 0 1 8 0v3m-4 5v2',
        unlocked: 'M5 10h14v11H5ZM8 10V7a4 4 0 0 1 8 0m-4 8v2',
        share: 'M10 13a4 4 0 0 1 0-6l3-3a4.5 4.5 0 0 1 7 6l-3 3M14 11a4 4 0 0 1 0 6l-3 3a4.5 4.5 0 0 1-7-6l3-3',
        download: 'M12 3v12M7 10l5 5 5-5M4 15v5h16v-5',
        more: 'M5 12h.1M12 12h.1M19 12h.1',
        rename: 'm4 15 12-12 5 5-12 12-6 1Zm9-9 5 5',
        move: 'M3 6h7l3 3h8v11H3v-3m-1-4h11m-3-3 3 3-3 3',
        restore: 'M4 5v6h6M4 11a8 8 0 1 1 2 7M12 8v5l3 2',
        warning: 'M12 3 2 20h20ZM12 10v4m0 3v.1',
        pause: 'M8 5v14m8-14v14',
        resume: 'm7 5 11 7-11 7Z',
        done: 'm4 12 5 5L20 6'
    };

    function element(tag, style, ...children) {
        const node = document.createElement(tag);
        if (style) node.className = style;
        node.append(...children.filter(child => child != null && child !== false));
        return node;
    }

    function icon(key) {
        const namespace = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(namespace, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'xd-icon xd-icon-' + key);
        const path = document.createElementNS(namespace, 'path');
        path.setAttribute('d', paths[key]);
        svg.append(path);
        return svg;
    }

    function accessible(node, label) {
        node.setAttribute('aria-label', label);
        node.title = label;
        return node;
    }

    function button(action, label, glyph, handler, style = '', compact = false) {
        const node = element('button', 'xd-btn ' + style, glyph && icon(glyph), !compact && label);
        node.type = 'button';
        node.dataset.xtrAction = action;
        if (compact) accessible(node, label);
        if (handler) node.addEventListener('click', handler);
        return node;
    }

    function input(type, name, label) {
        const node = accessible(element('input', 'xd-field'), label);
        node.type = type;
        node.name = name;
        node.autocomplete = 'off';
        node.dataset.xtrField = name;
        return node;
    }

    function loader(text) {
        return element('div', 'xd-message', element('span', 'xd-spinner'), text);
    }

    function language(defaultLanguage) {
        let preferred;
        try { preferred = localStorage.getItem('xtr-drive.language'); } catch {}
        if (['zh', 'en'].includes(preferred)) return preferred;
        if (['zh', 'en'].includes(defaultLanguage)) return defaultLanguage;
        return /^zh/i.test(navigator.language) ? 'zh' : 'en';
    }

    class Drive {
        constructor(root) {
            this.root = root;
            this.endpoint = new URL(root.dataset.ajax, location.href);
            this.locale = language(root.dataset.language);
            this.controller = new AbortController();
            this.selected = new Set();
            this.jobs = [];
            this.sequence = 0;
            this.session = null;
            this.view = null;
            this.location = location.pathname + location.search;
            this.route = {
                id: 0, share: new URL(location.href).searchParams.get('xtr_share') || '',
                q: '', sort: 'name', order: 'asc', page: 1, trash: false
            };
            this.header = element('div', 'xd-header');
            this.banner = element('div');
            this.queue = element('div', 'xd-queue');
            this.notice = element('div', 'xd-notice');
            this.notice.setAttribute('role', 'status');
            this.body = element('div', 'xd-body');
            this.body.tabIndex = -1;
            this.modal = element('dialog', 'xd-dialog');
            this.modal.addEventListener('close', () => {
                if (!this.modal.open) this.modal.replaceChildren();
            });
            this.modal.addEventListener('cancel', event => {
                if (this.saving) event.preventDefault();
            });
            this.shell = element('section', 'xd-shell', this.header, this.banner, this.queue,
                this.notice, this.body, this.modal);
            root.replaceChildren(this.shell);
            this.bindDrop();
            this.start();
        }

        text(key) {
            const value = Object.hasOwn(labels, key) ? labels[key] : labels.internal;
            return value[this.locale === 'zh' ? 0 : 1];
        }

        notify(message, error = false) {
            clearTimeout(this.timer);
            this.notice.classList.toggle('xd-error', error);
            this.notice.textContent = message;
            this.timer = setTimeout(() => this.notice.replaceChildren(), 7000);
        }

        async request(operation, payload = {}) {
            if (this.endpoint.origin !== location.origin) throw new Error('forbidden');
            const fields = new FormData();
            fields.set('action', 'xtr_drive');
            fields.set('op', operation);
            if (operation !== 'boot') fields.set('nonce', this.session.nonce);
            for (const [name, value] of Object.entries(payload)) fields.set(name, value);
            let response;
            let result;
            try {
                response = await fetch(this.endpoint, {
                    method: 'POST', body: fields, credentials: 'same-origin', redirect: 'error',
                    cache: 'no-store', referrerPolicy: 'no-referrer', signal: this.controller.signal
                });
                result = await response.json();
            } catch {
                throw new Error(response?.status === 413 ? 'too_large' : 'network');
            }
            if (!response.ok || !result?.success) {
                const code = result?.data?.code || 'internal';
                if (code === 'nonce' || code === 'forbidden') this.expire(code);
                throw new Error(code);
            }
            return result.data;
        }

        stop() {
            this.controller.abort();
            clearTimeout(this.timer);
            this.sequence++;
            this.captchaDialog?.close();
            if (this.modal.open) this.modal.close();
            this.root.replaceChildren();
            this.jobs = [];
            this.view = null;
        }

        expire(code) {
            this.stop();
            this.shell.replaceChildren(element('div', 'xd-message', this.text(code),
                button('refresh', this.text('refresh'), 'refresh', () => location.reload())));
            this.root.replaceChildren(this.shell);
        }

        async start() {
            this.renderHeader();
            this.body.replaceChildren(loader(this.text('loading')));
            try {
                this.session = await this.request('boot');
                this.renderHeader();
                await this.browse();
            } catch (error) {
                this.failure(error, () => this.start());
            }
        }

        renderHeader() {
            const title = driveTitle(this.root.dataset, this.locale);
            this.shell.lang = this.locale === 'zh' ? 'zh-CN' : 'en';
            this.shell.setAttribute('aria-label', title);
            const languageButton = button('language', this.locale === 'zh' ? 'EN' : '中文', null, () => {
                this.locale = this.locale === 'zh' ? 'en' : 'zh';
                try { localStorage.setItem('xtr-drive.language', this.locale); } catch {}
                this.renderHeader();
                this.renderJobs();
                if (this.view) this.renderView();
                else if (this.session) this.browse();
                else this.start();
                this.header.querySelector('[data-xtr-action="language"]').focus();
            }, 'xd-language');
            accessible(languageButton, this.text('language'));
            const refresh = button('refresh', this.text('refresh'), 'refresh',
                () => this.session ? this.browse() : this.start(), '', true);
            const trash = this.route.trash;
            const switcher = button(trash ? 'root' : 'trash', this.text(trash ? 'root' : 'trash'),
                trash ? 'root' : 'trash', () => this.open(0, !trash), 'xd-switch');
            this.header.replaceChildren(
                element('div', 'xd-brand', element('span', 'xd-logo', icon('drive')), element('bdi', '', title)),
                element('div', 'xd-tools', this.session?.admin && switcher, refresh, languageButton)
            );
            if (this.session && !this.session.storageReady) {
                const reason = this.session.admin && this.session.storageError || 'storage';
                this.banner.replaceChildren(element('div', 'xd-warning', icon('warning'), this.text(reason)));
            }
        }

        failure(error, retry) {
            if (this.controller.signal.aborted) return;
            this.body.replaceChildren(element('div', 'xd-empty', icon('warning'), this.text(error.message),
                element('div', 'xd-tools', button('retry', this.text('retry'), 'refresh', retry, 'xd-primary'),
                    this.session && button('root', this.text('root'), 'root', () => this.open(0)))));
        }

        open(id, trash = false) {
            this.selected.clear();
            this.browse({ id, share: '', trash, q: '', page: 1 }, true);
        }

        async browse(changes = {}, updateAddress = false) {
            const token = ++this.sequence;
            const restoreFocus = this.body.contains(document.activeElement);
            const route = { ...this.route, ...changes };
            this.route = route;
            this.view = null;
            this.body.setAttribute('aria-busy', 'true');
            this.body.replaceChildren(loader(this.text('loading')));
            try {
                const { trash, ...query } = route;
                if (!query.share) delete query.share;
                const result = await this.request(trash ? 'trash' : 'browse', query);
                if (token !== this.sequence) return;
                if (!result.challenge && result.page > 1 && result.items.length === 0) {
                    return this.browse({ page: result.page - 1 }, updateAddress);
                }
                this.view = result;
                route.page = result.page;
                if (result.challenge) this.selected.clear();
                for (const item of result.items) {
                    if (item.locked) this.selected.delete(item.id);
                }
                if (updateAddress && document.querySelectorAll('[data-xtr-drive]').length === 1) {
                    const share = (result.current || result.challenge)?.share;
                    try {
                        history.replaceState(history.state, '', shareUrl(location.href, share));
                        this.location = location.pathname + location.search;
                    } catch {}
                }
                this.renderHeader();
                this.renderView();
                if (restoreFocus) {
                    const field = this.body.querySelector('[data-xtr-field="password"]');
                    (field || this.body).focus({ preventScroll: true });
                }
            } catch (error) {
                if (token === this.sequence) this.failure(error, () => this.browse({}, updateAddress));
            } finally {
                if (token === this.sequence) this.body.removeAttribute('aria-busy');
            }
        }

        crumbs(entries, open) {
            const nav = element('nav', 'xd-crumbs');
            nav.setAttribute('aria-label', this.text('root'));
            const home = button('root', this.text('root'), 'root', () => open(0));
            nav.append(home);
            if (this.route.trash) {
                nav.append(icon('next'), element('span', 'xd-current', this.text('trash')));
            } else {
                for (const entry of entries) {
                    const link = button('breadcrumb', entry.name, null, () => open(entry.id));
                    link.title = entry.name;
                    nav.append(icon('next'), link);
                }
            }
            return nav;
        }

        renderView() {
            const { challenge, current, crumbs, items } = this.view;
            const locationRow = element('div', 'xd-location', this.crumbs(crumbs, id => this.open(id)));
            if (challenge) {
                this.body.replaceChildren(locationRow, this.challenge(challenge));
                return;
            }
            const folder = !this.route.trash && current?.type !== 'file';
            const writable = folder && this.session.admin;
            this.body.replaceChildren(locationRow);
            if (current?.type === 'folder') {
                locationRow.append(this.actions(current));
            }
            if (writable) this.body.append(this.uploadControls());
            if (current?.type !== 'file') this.body.append(this.filters(folder));
            if (items.length) {
                const list = element('div', 'xd-list');
                list.dataset.xtrList = '';
                list.setAttribute('role', 'list');
                const selectable = !this.route.trash && this.session.storageReady;
                this.selectionBar = element('div', 'xd-selection');
                for (const item of items) list.append(this.row(item, selectable));
                this.body.append(this.selectionBar, list, this.pager(this.view, page => this.browse({ page })));
                if (selectable) this.renderSelection();
            } else {
                const empty = this.route.trash ? 'emptyTrash' : this.route.q ? 'noResults' : 'empty';
                this.body.append(element('div', 'xd-empty',
                    element('span', 'xd-empty-icon', icon(this.route.trash ? 'trash' : this.route.q ? 'search' : 'folder')),
                    this.text(empty)));
            }
            if (writable && this.session.storageReady) {
                this.body.append(element('div', 'xd-drop-hint', icon('upload'), this.text('drag')));
            }
        }

        filters(folder) {
            const row = element('div', 'xd-filters');
            if (folder) {
                const search = input('search', 'q', this.text('search'));
                search.placeholder = this.text('search');
                search.value = this.route.q;
                const run = query => {
                    this.selected.clear();
                    this.browse({ q: query, page: 1 });
                };
                const submit = button('search', this.text('search'), 'search', null, '', true);
                submit.type = 'submit';
                const form = element('form', 'xd-search', search,
                    this.route.q && button('clear-search', this.text('clearSearch'), 'close', () => run(''), '', true),
                    submit);
                form.setAttribute('role', 'search');
                form.addEventListener('submit', event => {
                    event.preventDefault();
                    run(search.value.trim());
                });
                row.append(form);
            }
            const sort = accessible(element('select', 'xd-field'), this.text('sort'));
            sort.dataset.xtrField = 'sort';
            for (const field of ['name', 'size', 'updated', 'downloads']) {
                const option = element('option', '', this.text(field));
                option.value = field;
                sort.append(option);
            }
            sort.value = this.route.sort;
            sort.addEventListener('change', () => this.browse({ sort: sort.value, page: 1 }));
            const order = this.route.order;
            row.append(element('div', 'xd-tools', sort, button('order', this.text(order), order,
                () => this.browse({ order: order === 'asc' ? 'desc' : 'asc', page: 1 }), '', true)));
            return row;
        }

        pager(view, navigate) {
            const pages = Math.ceil(view.total / view.pageSize);
            if (pages <= 1) return element('div');
            const previous = button('previous', this.text('previous'), 'previous',
                () => navigate(view.page - 1), '', true);
            const next = button('next', this.text('next'), 'next',
                () => navigate(view.page + 1), '', true);
            previous.disabled = view.page <= 1;
            next.disabled = view.page >= pages;
            return element('div', 'xd-pager', previous, view.page + ' / ' + pages, next);
        }

        challenge(item) {
            const password = input('password', 'password', this.text('password'));
            password.required = true;
            password.placeholder = this.text('password');
            const submit = button('unlock', this.text('unlock'), 'unlocked', null, 'xd-primary');
            submit.type = 'submit';
            const errorMessage = element('div', 'xd-error');
            errorMessage.setAttribute('role', 'alert');
            const form = element('form', 'xd-challenge',
                element('span', 'xd-empty-icon', icon('locked')),
                element('strong', 'xd-name', item.name), this.text('unlockHint'),
                element('div', 'xd-unlock', password, submit), errorMessage);
            form.dataset.xtrChallenge = item.id;
            form.method = 'post';
            form.autocomplete = 'off';
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (submit.disabled) return;
                submit.disabled = true;
                const request = this.request('unlock', { id: item.id, password: password.value });
                password.value = '';
                try {
                    await request;
                    if (form.isConnected) this.browse();
                } catch (error) {
                    errorMessage.textContent = this.text(error.message);
                    password.focus();
                } finally {
                    submit.disabled = false;
                }
            });
            return form;
        }

        row(item, selectable) {
            const row = element('div', 'xd-row');
            row.setAttribute('role', 'listitem');
            row.dataset.xtrId = item.id;
            row.dataset.xtrType = item.type;
            if (selectable) {
                if (!item.locked) {
                    const check = input('checkbox', 'select', this.text('select') + ': ' + item.name);
                    check.checked = this.selected.has(item.id);
                    check.addEventListener('change', () => this.choose([item.id], check.checked));
                    row.append(check);
                } else row.append(element('span', 'xd-spacer'));
            }
            const folder = item.type === 'folder';
            const kind = item.preview || item.type;
            const tile = element('span', 'xd-tile xd-' + kind, icon(kind));
            const name = element('bdi', 'xd-name', item.name);
            const description = element('span', 'xd-details');
            const nameRow = element('span', 'xd-line', name);
            if (item.protected || item.locked) {
                const state = item.locked ? 'lockedItem' : item.ownPassword ? 'protected' : 'inherited';
                nameRow.append(accessible(element('span', 'xd-badge', icon(item.locked ? 'locked' : 'unlocked')),
                    this.text(state)));
            }
            description.append(nameRow);
            const meta = element('span', 'xd-meta');
            if (item.locked) {
                meta.append(this.text('lockedItem'));
            } else {
                meta.append(folder ? this.text('folder') : formatBytes(item.size));
                if (item.updated) {
                    const date = new Date(item.updated * 1000);
                    const time = element('time', '', date.toLocaleDateString(this.locale));
                    time.dateTime = date.toISOString();
                    time.title = date.toLocaleString(this.locale);
                    meta.append(time);
                }
                if (!folder) {
                    meta.append(accessible(element('span', '', icon('download'), String(item.downloads)),
                        this.text('downloads') + ': ' + item.downloads));
                }
            }
            description.append(meta);
            if (this.route.trash) {
                row.append(element('span', 'xd-main', tile, description));
            } else {
                const operation = item.locked ? 'unlock' : folder ? 'open' : item.preview ? 'preview' : 'download';
                const open = button('open', '', null, () => {
                    if (folder || item.locked) this.open(item.id);
                    else if (item.preview) this.preview(item);
                    else this.download(item);
                }, 'xd-main');
                open.disabled = !this.session.storageReady && !folder && !item.locked;
                open.append(tile, description);
                open.title = this.text(operation) + ': ' + item.name;
                row.append(open);
            }
            row.append(this.actions(item));
            return row;
        }

        actions(item) {
            const tools = element('div', 'xd-tools xd-actions');
            const action = (key, label, glyph, handler, style = '') => {
                const control = button(key, this.text(label) + ': ' + item.name, glyph, handler, style, true);
                tools.append(control);
                return control;
            };
            if (this.route.trash) {
                action('restore', 'restore', 'restore', () => this.edit('restore', item));
                action('purge', 'purge', 'trash', () => this.edit('purge', item), 'xd-danger');
                return tools;
            }
            action('share', 'share', 'share', () => this.share(item));
            if (!item.locked) {
                action('download', item.type === 'folder' ? 'zip' : 'download', 'download',
                    () => this.download(item)).disabled = !this.session.storageReady;
            }
            if (this.session.admin) action('manage', 'manage', 'more', () => this.manage(item));
            return tools;
        }

        choose(ids, checked) {
            const next = new Set(this.selected);
            for (const id of ids) {
                if (checked) next.add(id);
                else next.delete(id);
            }
            if (next.size > 200) this.notify(this.text('zipLimit'), true);
            else this.selected = next;
            for (const check of this.body.querySelectorAll('[data-xtr-field="select"]')) {
                check.checked = this.selected.has(Number(check.closest('[data-xtr-id]').dataset.xtrId));
            }
            this.renderSelection();
        }

        renderSelection() {
            const ids = this.view.items.filter(item => !item.locked).map(item => item.id);
            const check = input('checkbox', 'selectAll', this.text('selectAll'));
            check.disabled = !ids.length;
            check.checked = ids.length > 0 && ids.every(id => this.selected.has(id));
            check.indeterminate = !check.checked && ids.some(id => this.selected.has(id));
            check.addEventListener('change', () => this.choose(ids, check.checked));
            const selected = this.selected.size;
            const label = selected ? this.text('selection') + ' · ' + selected :
                this.text(this.route.q ? 'results' : 'items') + ' · ' + this.view.total;
            const controls = element('div', 'xd-tools');
            if (selected) {
                controls.append(
                    button('zip', this.text('zip'), 'download', () => this.archive([...this.selected]), 'xd-primary'),
                    button('clear-selection', this.text('clear'), 'close',
                        () => this.choose([...this.selected], false), '', true)
                );
            }
            const restoreFocus = this.selectionBar.contains(document.activeElement);
            this.selectionBar.replaceChildren(element('label', '', check, label), controls);
            if (restoreFocus) check.focus();
        }

        show(title, content, wide = false) {
            const dismiss = button('close', this.text('close'), 'close', () => this.modal.close(), '', true);
            this.modal.setAttribute('aria-label', title);
            this.modal.classList.toggle('xd-wide', wide);
            this.modal.replaceChildren(element('div', 'xd-dialog-header',
                element('strong', 'xd-name', title), dismiss), content);
            if (!this.modal.open) this.modal.showModal();
            const focus = content.querySelector('input:not([type="hidden"]),button:not(:disabled)');
            (focus || dismiss).focus({ preventScroll: true });
        }

        async share(item) {
            const link = shareUrl(location.href, item.share);
            try {
                await navigator.clipboard.writeText(link);
                this.notify(this.text('copied'));
            } catch {
                if (this.controller.signal.aborted) return;
                const field = input('url', 'share', this.text('share'));
                field.value = link;
                field.readOnly = true;
                this.show(this.text('share'), element('div', 'xd-stack', this.text('copyHint'), field));
                field.select();
            }
        }

        transferAccess(scope, ids, start) {
            if (this.captchaDialog?.open || this.controller.signal.aborted) return;
            // Keep the original preview mounted while a separate download is verified.
            const dialog = element('dialog', 'xd-dialog xd-captcha');
            const current = () => dialog.open && dialog.isConnected && !this.controller.signal.aborted;
            const target = transferTarget(scope, ids);
            const gate = transferGate(this.session.captchaRequired, target, this.request.bind(this), ticket => {
                if (ticket) {
                    if (!current()) return;
                    dialog.close();
                }
                start(ticket, target);
            });
            if (!gate) return;

            const dismiss = () => dialog.close();
            const code = input('text', 'answer', this.text('captchaCode'));
            code.required = true;
            code.maxLength = 4;
            code.pattern = '[a-zA-Z0-9]{4}';
            code.autocapitalize = 'characters';
            code.spellcheck = false;
            const picture = element('span', 'xd-captcha-picture');
            const refresh = button('captcha-refresh', this.text('captchaRefresh'), 'refresh',
                event => {
                    event.stopPropagation();
                    load();
                }, 'xd-captcha-refresh');
            refresh.prepend(picture);
            const submit = button('captcha-verify', this.text(scope), scope === 'preview' ? null : 'download',
                null, 'xd-primary');
            submit.type = 'submit';
            const error = element('div', 'xd-error');
            error.setAttribute('role', 'alert');
            const form = element('form', 'xd-stack', refresh,
                element('label', 'xd-label', this.text('captchaHint'), code), error,
                element('div', 'xd-form-actions', button('cancel', this.text('cancel'), null, dismiss), submit));
            form.method = 'post';
            form.autocomplete = 'off';
            form.dataset.xtrCaptcha = scope;
            const busy = () => {
                code.value = '';
                code.disabled = submit.disabled = refresh.disabled = true;
                picture.replaceChildren(element('span', 'xd-spinner'));
                form.setAttribute('aria-busy', 'true');
            };
            const failed = reason => {
                if (!current()) return;
                form.removeAttribute('aria-busy');
                error.textContent = this.text(reason);
                picture.replaceChildren(icon('warning'));
                refresh.disabled = false;
                refresh.focus();
            };
            const load = async (message = '') => {
                busy();
                error.textContent = message;
                try {
                    const source = await gate.refresh();
                    if (!current() || !source) return;
                    const image = element('img');
                    image.alt = this.text('captchaImage');
                    image.draggable = false;
                    image.src = source;
                    await image.decode();
                    if (!current()) return;
                    picture.replaceChildren(image);
                    form.removeAttribute('aria-busy');
                    code.disabled = submit.disabled = refresh.disabled = false;
                    code.focus();
                } catch (failure) {
                    failed(failure.name === 'EncodingError' ? 'captcha_unavailable' : failure.message);
                }
            };
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (submit.disabled || !current()) return;
                const request = gate.verify(code.value);
                busy();
                error.replaceChildren();
                try {
                    await request;
                } catch (failure) {
                    if (!current()) return;
                    if (failure.message === 'captcha_invalid') load(this.text('captcha_invalid'));
                    else failed(failure.message);
                }
            });
            dialog.addEventListener('close', () => {
                gate.cancel();
                dialog.remove();
                if (this.captchaDialog === dialog) this.captchaDialog = null;
            }, { once: true });
            dialog.setAttribute('aria-label', this.text('captcha'));
            dialog.append(element('div', 'xd-dialog-header', element('strong', '', this.text('captcha')),
                button('close', this.text('close'), 'close', dismiss, '', true)), form);
            this.captchaDialog = dialog;
            this.shell.append(dialog);
            dialog.showModal();
            load();
        }

        preview(item) {
            const types = { image: 'img', audio: 'audio', video: 'video', pdf: 'iframe' };
            if (!Object.hasOwn(types, item.preview)) return;
            this.transferAccess('preview', [item.id], ticket => this.showPreview(item, types[item.preview], ticket));
        }

        showPreview(item, tag, ticket) {
            const media = element(tag, 'xd-media');
            const error = element('div', 'xd-error');
            media.title = item.name;
            media.referrerPolicy = 'no-referrer';
            if (item.preview === 'image') media.alt = item.name;
            if (['audio', 'video'].includes(item.preview)) {
                media.controls = true;
                media.preload = 'metadata';
            }
            media.addEventListener('error', () => { error.textContent = this.text('previewError'); });
            media.src = fileUrl(this.endpoint, item.id, true, ticket);
            this.show(item.name, element('div', 'xd-stack', media, error,
                button('download', this.text('download'), 'download', () => this.download(item), 'xd-primary')), true);
        }

        downloadTarget() {
            if (this.frame) return this.frame;
            const frame = element('iframe');
            frame.hidden = true;
            frame.name = 'xtr-download-' + (++frameSequence);
            frame.title = this.text('download');
            frame.setAttribute('sandbox', 'allow-downloads allow-same-origin');
            frame.addEventListener('load', () => {
                const code = frame.contentDocument?.body?.textContent?.trim();
                if (!code) return;
                if (code === 'forbidden' || code === 'nonce') this.expire(code);
                else {
                    if (this.modal.open) this.modal.close();
                    this.notify(this.text(code), true);
                }
            });
            this.shell.append(frame);
            this.frame = frame;
            return frame;
        }

        download(item) {
            if (item.type === 'folder') return this.archive([item.id]);
            this.transferAccess('download', [item.id], ticket => {
                this.downloadTarget().src = fileUrl(this.endpoint, item.id, false, ticket);
                this.notify(this.text('requested'));
            });
        }

        archive(ids) {
            this.transferAccess('zip', ids, (ticket, target) => this.downloadZip(target.ids, ticket));
        }

        downloadZip(ids, ticket) {
            const form = element('form');
            form.hidden = true;
            form.method = 'post';
            form.target = this.downloadTarget().name;
            form.action = this.endpoint.href;
            const fields = { action: 'xtr_drive_zip', nonce: this.session.nonce, ids };
            if (ticket) fields.ticket = ticket;
            for (const [name, value] of Object.entries(fields)) {
                const hidden = element('input');
                hidden.type = 'hidden';
                hidden.name = name;
                hidden.value = value;
                form.append(hidden);
            }
            this.shell.append(form);
            form.submit();
            form.remove();
            this.notify(this.text('requested'));
        }

        manage(item) {
            const menu = element('div', 'xd-menu');
            const add = (op, label, glyph, style = '') => {
                menu.append(button(op, this.text(label), glyph, () => this.edit(op, item), style));
            };
            add('rename', 'rename', 'rename');
            add('move', 'move', 'move');
            add('password', item.ownPassword ? 'changePassword' : 'setPassword', 'locked');
            if (item.ownPassword) add('remove-password', 'removePassword', 'unlocked');
            add('delete', 'delete', 'trash', 'xd-danger');
            this.show(item.name, menu);
        }

        edit(operation, item = null) {
            const title = operation === 'password' ? (item.ownPassword ? 'changePassword' : 'setPassword')
                : operation === 'remove-password' ? 'removePassword' : operation;
            const form = element('form', 'xd-stack');
            form.method = 'post';
            form.autocomplete = 'off';
            form.dataset.xtrEdit = operation;
            const submit = button('submit', this.text(operation === 'mkdir' ? 'create' :
                operation === 'move' ? 'moveHere' : ['rename', 'password'].includes(operation) ? 'save' : title),
                null, null, ['delete', 'purge'].includes(operation) ? 'xd-destructive' : 'xd-primary');
            submit.type = 'submit';
            const payload = item ? { id: item.id } : { parent: this.view.current?.id || 0 };
            if (item) form.append(element('bdi', 'xd-subject', item.name));
            const field = (name, type, label, value, required) => {
                const control = input(type, name, this.text(label));
                control.value = value;
                control.required = required;
                form.append(element('label', 'xd-label', this.text(label), control));
                return control;
            };
            let name;
            let password;
            if (['mkdir', 'rename'].includes(operation)) {
                name = field('name', 'text', 'name', item?.name || '', true);
            }
            if (['mkdir', 'password'].includes(operation)) {
                password = field('password', 'password', operation === 'mkdir' ? 'optional' : 'password',
                    '', operation === 'password');
                form.append(element('span', 'xd-hint', this.text('passwordHint')));
            } else if (operation === 'remove-password') {
                payload.password = '';
                form.append(this.text('removeHint'));
            } else if (['delete', 'restore', 'purge'].includes(operation)) {
                form.append(this.text(operation + 'Hint'));
            }
            const errorMessage = element('div', 'xd-error');
            errorMessage.setAttribute('role', 'alert');
            if (operation === 'move') {
                const picker = element('div', 'xd-picker');
                form.append(picker);
                this.movePicker(picker, item, payload, submit);
            }
            const cancel = button('cancel', this.text('cancel'), null, () => this.modal.close());
            form.append(errorMessage, element('div', 'xd-form-actions', cancel, submit));
            form.addEventListener('submit', async event => {
                event.preventDefault();
                if (submit.disabled || this.saving) return;
                this.saving = true;
                const controls = Array.from(this.modal.querySelectorAll('button:enabled,input:enabled'));
                controls.forEach(control => { control.disabled = true; });
                const data = { ...payload };
                if (name) data.name = name.value;
                if (password) data.password = password.value;
                const request = this.request(operation === 'remove-password' ? 'password' : operation, data);
                if (password) {
                    delete data.password;
                    password.value = '';
                }
                try {
                    await request;
                    this.modal.close();
                    this.notify(this.text('done'));
                    this.selected.clear();
                    if (operation === 'delete' && item.id === this.view?.current?.id) this.open(item.parentId);
                    else this.browse(operation === 'mkdir' ? { q: '', page: 1 } : {});
                } catch (error) {
                    errorMessage.textContent = this.text(error.message);
                } finally {
                    this.saving = false;
                    controls.forEach(control => { control.disabled = false; });
                }
            });
            this.show(this.text(title), form);
            if (name) name.select();
        }

        movePicker(picker, item, payload, submit) {
            const go = async (id, page = 1) => {
                submit.disabled = true;
                picker.replaceChildren(loader(this.text('loading')));
                try {
                    const response = await this.request('browse', { id, page, sort: 'name', order: 'asc' });
                    if (!picker.isConnected) return;
                    if (response.challenge) throw new Error('locked');
                    payload.parent = id;
                    const folders = response.items.filter(child => child.type === 'folder' && child.id !== item.id);
                    picker.replaceChildren(this.crumbs(response.crumbs, go));
                    const options = element('div', 'xd-options');
                    for (const folder of folders) {
                        options.append(button('destination', folder.name, 'folder', () => go(folder.id)));
                    }
                    if (!folders.length) options.append(element('div', 'xd-hint', this.text('noFolders')));
                    picker.append(options, this.pager(response, next => go(id, next)));
                    submit.disabled = id === item.parentId;
                } catch (error) {
                    picker.replaceChildren(element('div', 'xd-error', this.text(error.message)),
                        button('retry', this.text('retry'), 'refresh', () => go(id, page)));
                }
            };
            go(0);
        }

        uploadControls() {
            const bar = element('div', 'xd-upload');
            const picker = (key, directory) => {
                const files = input('file', key, this.text(key));
                files.multiple = true;
                files.hidden = true;
                const supported = !directory || 'webkitdirectory' in files;
                if (directory) files.setAttribute('webkitdirectory', '');
                const trigger = button(key, this.text(key), key, () => files.click(),
                    directory ? 'xd-secondary' : 'xd-primary');
                trigger.disabled = !this.session.storageReady || !supported;
                if (!supported) trigger.title = this.text('unsupported');
                const target = this.view.current;
                files.addEventListener('change', () => {
                    const entries = Array.from(files.files, file => ({
                        file, path: (file.webkitRelativePath || file.name).split('/').slice(0, -1)
                    }));
                    files.value = '';
                    this.enqueue(entries, target);
                });
                bar.append(trigger, files);
            };
            picker('upload', false);
            picker('folders', true);
            bar.append(button('mkdir', this.text('mkdir'), 'mkdir', () => this.edit('mkdir')));
            return bar;
        }

        bindDrop() {
            const canUpload = () => this.session?.admin && this.session.storageReady && this.view &&
                !this.route.trash && this.view.current?.type !== 'file' && !this.modal.open;
            const clear = () => this.shell.classList.remove('xd-dragging');
            this.shell.addEventListener('dragover', event => {
                if (!Array.from(event.dataTransfer.types).includes('Files')) return;
                event.preventDefault();
                event.dataTransfer.dropEffect = canUpload() ? 'copy' : 'none';
                if (canUpload()) this.shell.classList.add('xd-dragging');
            });
            this.shell.addEventListener('dragleave', event => {
                if (!this.shell.contains(event.relatedTarget)) clear();
            });
            this.shell.addEventListener('drop', async event => {
                clear();
                if (!Array.from(event.dataTransfer.types).includes('Files')) return;
                event.preventDefault();
                if (!canUpload()) return;
                const target = this.view.current;
                const entries = Array.from(event.dataTransfer.items || [])
                    .filter(item => item.kind === 'file')
                    .map(item => item.webkitGetAsEntry?.() || item.getAsFile());
                const batch = [];
                if (!entries.length) entries.push(...event.dataTransfer.files);
                this.notify(this.text('reading'));
                try {
                    for (const entry of entries) await collectEntries(entry, [], batch);
                    if (!this.controller.signal.aborted) this.enqueue(batch, target);
                } catch {
                    this.notify(this.text('unsupported'), true);
                }
            });
        }

        enqueue(entries, current) {
            if (!entries.length || this.controller.signal.aborted) return;
            this.notice.replaceChildren();
            const target = { id: current?.id || 0, name: current?.name, folders: new Map() };
            for (const { file, path } of entries) {
                const name = file ? [...path, file.name].join('/') : path.join('/') + '/';
                this.jobs.push({
                    file, path, target, name, size: file?.size || 0, digests: [],
                    state: 'waiting', percent: 0
                });
            }
            this.renderJobs();
            this.runJobs();
        }

        renderJobs() {
            if (!this.jobs.length) {
                this.queue.replaceChildren();
                return;
            }
            const progress = element('span', 'xd-counter');
            this.jobCount = progress;
            const clear = button('clear-completed', this.text('removeDone'), 'done', () => {
                this.jobs = this.jobs.filter(job => job.state !== 'completed');
                this.renderJobs();
            });
            this.jobList = element('div', 'xd-job-list');
            this.queue.replaceChildren(element('div', 'xd-job-header',
                element('strong', '', this.text('queue'), ' ', progress), clear),
                element('div', 'xd-hint', this.text('resumeHint')), this.jobList);
            for (const job of this.jobs) {
                job.row = element('div', 'xd-job');
                this.jobList.append(job.row);
                this.renderJob(job);
            }
            this.updateCount();
        }

        updateCount() {
            const completed = this.jobs.filter(job => job.state === 'completed').length;
            this.jobCount.textContent = completed + ' / ' + this.jobs.length;
        }

        renderJob(job) {
            const tools = element('div', 'xd-tools');
            const add = (action, glyph, handler) => {
                tools.append(button(action, this.text(action) + ': ' + job.name, glyph, handler, '', true));
            };
            const retry = () => {
                job.error = '';
                job.target.folders.clear();
                this.transition(job, 'waiting');
                this.runJobs();
            };
            if (job.state === 'completed') tools.append(icon('done'));
            else if (!['finishing', 'cancelling'].includes(job.state)) {
                if (job.state === 'paused') add('resume', 'resume', retry);
                else if (job.state === 'failed') add('retry', 'refresh', retry);
                else add('pause', 'pause', () => this.transition(job, 'paused'));
                add('cancel', 'close', () => {
                    this.transition(job, 'cancelling');
                    if (this.activeJob !== job) this.cancelJob(job);
                });
            }
            const active = ['sending', 'hashing'].includes(job.state);
            job.meter = accessible(element('progress', 'xd-progress'), job.name);
            job.percentText = element('span');
            this.setProgress(job, job.percent);
            const status = element('span', job.error ? 'xd-error' : '',
                this.text(job.error || job.state), ' ', active && job.percentText);
            const path = (job.target.name || this.text('root')) + ' / ' + job.name;
            const filename = element('bdi', 'xd-name', path);
            filename.title = path;
            job.row.dataset.xtrStatus = job.state;
            job.row.replaceChildren(element('div', 'xd-details', filename,
                element('div', 'xd-meta', status, job.file && formatBytes(job.size)),
                active && job.meter), tools);
        }

        transition(job, state, error) {
            job.state = state;
            job.error = error;
            this.renderJob(job);
        }

        setProgress(job, percent) {
            job.percent = percent;
            job.meter.value = percent / 100;
            job.percentText.textContent = percent + '%';
        }

        async cancelJob(job) {
            try {
                if (job.upload) await this.request('upload_cancel', { upload: job.upload });
            } catch (error) {
                if (error.message !== 'upload_expired') {
                    this.transition(job, 'failed', 'cancellingFailed');
                    return;
                }
            }
            const index = this.jobs.indexOf(job);
            if (index >= 0) this.jobs.splice(index, 1);
            job.row.remove();
            this.updateCount();
            if (!this.jobs.length) this.renderJobs();
        }

        async runJobs() {
            if (this.activeJob) return;
            let refresh = false;
            while (!this.controller.signal.aborted) {
                const job = this.jobs.find(entry => entry.state === 'waiting');
                if (!job) break;
                this.activeJob = job;
                try {
                    await this.transfer(job);
                    job.file = null;
                    job.digests = [];
                    this.transition(job, 'completed');
                    refresh = true;
                } catch (error) {
                    if (job.state === 'cancelling') await this.cancelJob(job);
                    else if (!['paused', 'waiting'].includes(job.state)) {
                        this.transition(job, 'failed', error.message || 'internal');
                    }
                } finally {
                    this.activeJob = null;
                    this.updateCount();
                }
            }
            if (refresh && this.view && !this.modal.open && !this.body.querySelector('input[type="search"]:focus')) {
                this.browse();
            }
        }

        async transfer(job) {
            const checkpoint = () => {
                if (this.controller.signal.aborted || ['paused', 'waiting', 'cancelling'].includes(job.state)) {
                    throw new Error('paused');
                }
            };
            this.transition(job, 'hashing');
            const { file, size, path, target } = job;
            if (size > this.session.maxSize) throw new Error('too_large');
            if (this.session.chunkSize !== chunkSize) throw new Error('unsupported');
            let parent = target.id;
            for (const name of path) {
                const key = parent + ':' + name;
                if (!target.folders.has(key)) {
                    const result = await this.request('mkdir', { parent, name, reuse: 1 });
                    target.folders.set(key, result.node.id);
                    checkpoint();
                }
                parent = target.folders.get(key);
            }
            if (!file) return;
            const identity = await fingerprint(file, done => {
                checkpoint();
                const percent = Math.floor(100 * done / size);
                if (percent !== job.percent) this.setProgress(job, percent);
            }, job.digests);
            checkpoint();
            const init = await this.request('upload_init', { parent, name: file.name, size, fingerprint: identity });
            job.upload = init.upload;
            checkpoint();
            this.transition(job, 'sending');
            let offset = init.received;
            let retries = 0;
            while (offset < size) {
                checkpoint();
                if (offset < 0 || offset % chunkSize !== 0) throw new Error('offset');
                this.setProgress(job, Math.floor(100 * offset / size));
                const end = Math.min(offset + chunkSize, size);
                try {
                    const response = await this.request('upload_chunk', {
                        upload: job.upload, offset, sha256: job.digests[offset / chunkSize],
                        chunk: file.slice(offset, end)
                    });
                    if (response.received !== end) throw new Error('offset');
                    offset = response.received;
                    retries = 0;
                } catch (error) {
                    checkpoint();
                    if (!['network', 'offset', 'busy'].includes(error.message) || retries >= 2) throw error;
                    retries++;
                    await new Promise(resolve => setTimeout(resolve, retries * 800));
                    checkpoint();
                    const status = await this.request('upload_status', { upload: job.upload });
                    offset = status.received;
                }
            }
            checkpoint();
            if (offset !== size) throw new Error('offset');
            this.transition(job, 'finishing');
            await this.request('upload_complete', { upload: job.upload });
        }
    }

    async function collectEntries(entry, path, batch) {
        if (!entry) throw new Error('unsupported');
        if (!entry.isDirectory) {
            const file = entry.isFile ? await new Promise((resolve, reject) => entry.file(resolve, reject)) : entry;
            batch.push({ file, path });
            return;
        }
        const folder = [...path, entry.name];
        const reader = entry.createReader();
        let empty = true;
        while (true) {
            const children = await new Promise((resolve, reject) => reader.readEntries(resolve, reject));
            if (!children.length) break;
            empty = false;
            for (const child of children) await collectEntries(child, folder, batch);
        }
        if (empty) batch.push({ file: null, path: folder });
    }

    const selector = '[data-xtr-drive][data-ajax]';
    const instances = new Map();
    let frameSequence = 0;
    let suspended = false;

    function scan() {
        if (suspended) return;
        for (const [root, drive] of instances) {
            if (!root.isConnected || !root.matches(selector) || !root.contains(drive.shell) ||
                drive.location !== location.pathname + location.search) {
                drive.stop();
                instances.delete(root);
            }
        }
        for (const root of document.querySelectorAll(selector)) {
            if (!instances.has(root)) instances.set(root, new Drive(root));
        }
    }

    function suspend() {
        suspended = true;
        for (const drive of instances.values()) drive.stop();
        instances.clear();
    }

    const singleton = Symbol.for('xtr-drive.mount');
    if (window[singleton]) {
        window[singleton]();
        return;
    }
    window[singleton] = scan;
    const changedRoot = node => node.nodeType === 1 && (node.matches(selector) || node.querySelector(selector));
    const observer = new MutationObserver(records => {
        for (const record of records) {
            if (instances.has(record.target) || Array.from(record.addedNodes).some(changedRoot) ||
                Array.from(record.removedNodes).some(changedRoot)) {
                scan();
                return;
            }
        }
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
    window.addEventListener('pagehide', suspend);
    window.addEventListener('pageshow', event => {
        if (event.persisted) suspend();
        suspended = false;
        scan();
    });
    window.addEventListener('popstate', scan);
    document.addEventListener('pjax:complete', scan);
    if (window.jQuery) window.jQuery(document).on('pjax:complete.xtrDrive', scan);
    scan();
})();
