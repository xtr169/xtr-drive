# 本地测试与打包

在源码根目录运行。需要 64 位 PHP 8.1+ CLI、fileinfo、zip 和 Node.js 18+；不需要 npm、SQLite、WordPress 或网络。zip 扩展用于独立校验与发布打包，不是插件流式下载所需依赖。

```sh
for file in xtr-drive.php includes/*.php tests/*.php tools/*.php; do php -l "$file" || exit 1; done
php -d error_reporting=-1 tests/offline.php
node --check assets/drive.js
node --test tests/frontend.cjs
php tools/package.php --check
```

- PHP 入口使用站点函数、单上传会话数据库和 multipart 来源桩；检查授权、nonce、存储边界、事务、续传、混拼拒绝、Range、下载计数和 UTF-8 ZIP。文件仅在 `tests/` 随机隔离目录生成，结束自动清理。不会真正传输 4 GiB；检查的是数值边界、初始化和区间计算。
- Node 测试验证链接、容量单位以及有无 Web Crypto 时的分片指纹，不启动浏览器。
- 可选：在确认支持稀疏文件的 64 位文件系统运行 `php tests/offline.php --sparse-zip64`。会读取 4 GiB 的稀疏零字节文件，实际执行 CRC 和 ZIP64 流式打包，校验归档结构及跨 4 GiB 偏移的下一个条目。若不支持稀疏文件，可能需要超过 8 GiB 空间，请勿运行此项。它不模拟 HTTP 传输。
- `--check` 临时构建并逐项比对 ZIP 后清理。显式执行 `php tools/package.php --build` 生成 `dist/xtr-drive-1.0.0.zip`，不覆盖已有包。仅固定白名单文件进入 `xtr-drive/`，拒绝符号链接；新增运行时文件需同步清单。

## 真实 WordPress 集成

**只在可销毁的本地单站测试站点执行**。站点需设置 `WP_ENVIRONMENT_TYPE` 为 `local`、已激活本版本插件、具备 MySQL/MariaDB 的 `CREATE TEMPORARY TABLES` 权限。使用测试管理员，关闭其他会提前输出的插件。将命令中的路径、管理员 ID 替换为本地值：

```sh
wp --path=/path/to/disposable-wordpress --user=1 eval-file /path/to/xtr-drive/tests/wp-integration.php xtr-drive-disposable-site
```

缺少显式确认参数会拒绝执行。脚本只复制五张表的结构，在当前连接使用随机前缀的临时表，结束时恢复前缀和当前用户并释放临时表。文件节点仅含模拟元数据，只对空目录执行彻底删除，不需真实存储。覆盖实际 SQL、短代码、角色和 nonce、祖先解锁、分享、搜索、打包授权、改密、移动、回收恢复、过期与限速。脚本不包含在发布包，需保留源码。

## 仍需浏览器验收

在专用测试站中分别检查普通和美化固定链接，使用 Argon 动态导航、明暗主题、键盘与窄屏。管理员验证拖放、整目录、刷新重选、不同内容不续传以及定时清理；普通用户和隐私窗口验证不可管理、逐层解锁和授权失效。核对真实 HTTP 的私有缓存头、Cookie、附件、预览、HEAD/206/416 与计数。另用足够磁盘空间验证 4096 MiB 文件、超限拒绝和 ZIP64 解包完整性。
