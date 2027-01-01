# XTR Drive 1.1.0 本地测试与打包

在源码根目录运行。需要 64 位 PHP 8.1+ CLI、fileinfo、zip 和 Node.js 18+；不需要 npm、SQLite、WordPress 或网络。zip 扩展用于独立校验与发布打包，不是插件流式下载所需依赖。

```sh
for file in xtr-drive.php includes/*.php tests/*.php tools/*.php; do php -l "$file" || exit 1; done
php tests/offline.php
node --check assets/drive.js
node --test tests/frontend.cjs
php tools/package.php --check
git diff --check
```

- PHP 入口使用站点函数、内存数据库和 multipart 来源桩；检查旧设置兼容、标题转义、管理员开关、登录状态、nonce、存储边界、事务、上传续传、混拼拒绝、Range、下载计数和 UTF-8 ZIP。文件仅在 `tests/` 随机隔离目录生成，结束自动清理。默认不传输 4 GiB，只检查数值边界、初始化和区间计算。
- `tests/captcha-flow.php` 由离线入口加载。实际生成 PNG、签发挑战，再用反射计算受控答案的摘要，**只替换测试数据库内该挑战的摘要**。校验错答、换图、过期、限速、不同浏览器、不同操作、HEAD、从头重放、非零偏移续传、图片重载、PDF 回读及一次性 ZIP。无需识图、联网或任何生产测试口令。GD 如可用会额外解码 PNG。
- Node 测试覆盖双语标题与回退、分享地址去敏、完整选择集、验证码换图、并发提交、取消后迟到的响应、失败后手工重试、容量单位以及有无 Web Crypto 时的分片指纹，不启动浏览器。
- 可选：在确认支持稀疏文件的 64 位文件系统运行 `php tests/offline.php --sparse-zip64`。会读取 4 GiB 的稀疏零字节文件，实际执行 CRC 和 ZIP64 流式打包，校验归档结构及跨 4 GiB 偏移的下一个条目。若不支持稀疏文件，可能需要超过 8 GiB 空间，请勿运行此项。它不模拟 HTTP 传输。
- `--check` 仅在 `tools/` 临时构建并逐项比对 ZIP，结束清理。正式打包使用 `php tools/package.php --build` 生成 `dist/xtr-drive-1.1.0.zip`，不覆盖已有包。仅固定白名单文件进入 `xtr-drive/`，拒绝符号链接；新增运行时文件需同步清单。

## 真实 WordPress 集成

**只在可销毁的本地单站测试站点执行**。站点需设置 `WP_ENVIRONMENT_TYPE` 为 `local`、已激活本版本插件、具备 MySQL/MariaDB 的 `CREATE TEMPORARY TABLES` 权限。使用测试管理员，关闭其他会提前输出的插件。将命令中的路径、管理员 ID 替换为本地值：

```sh
wp --path=/path/to/disposable-wordpress --user=1 eval-file /path/to/xtr-drive/tests/wp-integration.php xtr-drive-disposable-site
```

缺少显式确认参数会拒绝执行。脚本只复制六张表的结构，在当前连接使用随机前缀的临时表，以临时过滤器提供插件设置。结束时移除过滤器、恢复前缀和当前用户并释放临时表。文件节点只有模拟元数据，实际打包和彻底删除只操作空目录。挑战的受控摘要只写入临时表。覆盖真实 SQL、短代码和插件行内设置链接、角色和 nonce、先解锁再验证、分享、搜索、完整 ZIP 选择集、挑战及票据重放、改密、移动后重新鉴权、回收恢复、过期清理与限速。脚本不在发布包中，需保留源码。

## 仍需浏览器验收

只使用可销毁的测试站及自制文件，避免记录原始请求正文、Cookie 和带票据的 URL。

1. 分别新装和从有数据的 1.0.0 原位覆盖，管理员打开后台后核对六张表、文件、路径、常量、分享 ID、口令和回收站。由「插件 → 已安装的插件 → XTR Drive → 设置」进入唯一设置页，确认保存提示、路径校验、默认开启、仅管理员可以关闭，普通账号不能直接进入或提交修改。
2. 两种固定链接下检查初次加载、刷新、个人语言偏好、单边留空、长英文、中文和标点、无障碍名称。用 Argon 反复 PJAX 进出，测试明暗主题、键盘和窄屏，确认主题标题和导航不受影响。
3. 独立访客窗口验证浏览、搜索、复制分享地址不弹验证码；按祖先逐层解锁后，再分别从列表、分享页、预览框下载，选择文件夹或混选 ZIP，每个新操作仅验一张。换图、错答、过期、禁用 Cookie、请求失败、Enter 连按、Esc 取消和换页时不应意外下载；取消预览中的下载应回到原预览。普通登录账号免验但仍受口令和只读限制。
4. 检查同源 HttpOnly Cookie、私有 no-store 和附件/内联头。无票据、另一浏览器、错误目标或操作、改选 ZIP、只加 HEAD 或 Range 均不能传输。并发提交同一挑战只成功一次；重放完整附件、从 0 开始的 Range 或 ZIP 均失败。实际中断再续传，检查原 URL 和 Cookie、ETag、If-Range、206/416 及下载计数。
5. 用真实图片、音视频和多页 PDF 验证加载、跳播、翻页及重开预览；用足够磁盘空间验证 4096 MiB 上传下载、超限拒绝和 ZIP64 解包。管理员复测拖放、整目录、刷新重选、不同内容不续传和 WP-Cron 清理。
