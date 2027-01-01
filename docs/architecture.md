# XTR Drive 1.1.0 · 模块契约

PHP 8.1+ 64 位，WordPress 6.3+，单站点，MySQL/MariaDB InnoDB；命名空间 `XTRDrive`。无构建依赖。所有 PHP 文件阻止直接访问。以下均为静态方法。返回数组或指定类型，失败抛 `new DriveError(string $code, int $status = 400)`，不要把异常原文、SQL、路径、口令或内部对象返回给用户。

## 模块与一致性

- 入口 `xtr-drive.php`、`includes/{core,install,settings,http}.php`：注册设置、短代码、资源、AJAX、每小时清理；`XTR_DRIVE_VERSION`、`XTR_DRIVE_FILE` 为全局常量。提供 `Core::table(string $suffix): string`（站点前缀+xtr_drive_+后缀），`Core::admin(): bool`、`Core::requireAdmin(): void`，`Core::locked(callable $fn): mixed`（可重入、站点级 MySQL 咨询锁，非事务），`Core::transaction(callable $fn): mixed`（非嵌套，回滚异常），`Core::storagePath(): string`（常量 XTR_DRIVE_STORAGE 优先，否则选项 xtr_drive_settings 的 storage 字段，空串即未配置），`DriveError::$error` / `$status`。数据库时间均 Unix 秒整数。
- 目录：`includes/tree.php`、`tree-access.php`、`tree-management.php`。所有树写入用 Core::locked 与事务串行，读使用一致快照，异常、孤儿、循环均拒绝。彻底删除在事务中先登记垃圾对象再删节点，提交后尝试 `Storage::remove(string $key): void`，失败保留待重试；`Tree::cleanup(): void` 负责过期限速、凭证与垃圾重试。
- 传输：`includes/storage.php`、`storage-*.php` 提供 Storage、Uploads、Transfer、ZipStream。`Storage::root(?string $candidate = null): string` 验证已存在可写绝对目录，与 DOCUMENT_ROOT、ABSPATH、WP_CONTENT_DIR 互不包含，缺 DOCUMENT_ROOT 时要求 XTR_DRIVE_WEB_ROOT。`Storage::remove` 可重复调用。`Uploads::cleanup(): void` 清理过期残片。与树变更交接用同一 Core::locked，长时间校验与流式输出不持有站点锁。ZIP 先检查完整授权，不跳过无权子树或泄露其信息。
- 设置：`plugin_action_links_{plugin_basename}` 行内动作链接进入 `add_plugins_page` 注册的 `plugins.php?page=xtr-drive`，仅 `manage_options`。沿用 Settings API、`options.php` 和 `settings_fields('xtr_drive')` 的 nonce；`xtr_drive_settings` 中保留 storage、language，增加纯文本 title_zh、title_en 和 captcha。仅管理员保存的字符串 `'0'` 关闭验证码。未配置时两个标题分别回退 XTR Drive，验证码开启。升级时在管理员非 AJAX 的 `admin_init` 执行 dbDelta 并检查表结构与引擎，成功后写入 `xtr_drive_schema`；不重置原设置或节点。
- 界面：`assets/drive.js`、`assets/drive.css` 在前台加载，短代码只输出带 data-xtr-drive、data-ajax、data-language、data-title-zh、data-title-en 的挂载点和 noscript。标题经过属性转义，按语言用文本节点和 aria-label 显示。动态发现挂载点和导航变化，保持主题页面；分享链接只向当前短代码页 URL 添加 `xtr_share`，剔除口令、挑战、票据和 nonce 等字段。所有操作在本页，口令和验证码答案仅本次 POST。
- 验收：`tests/`、`tools/` 包括离线测试、临时 WP 站点测试脚本和白名单打包工具。发布包括入口、includes/、assets/、README.md、LICENSE、docs/architecture.md，不含开发文件。

## 存储

主入口建表。节点编号、时间、字节数、计数使用 BIGINT UNSIGNED，上传 ID、分享 ID 和对象键为随机十六进制字符串。全局虚拟根 id=0，不入表。

- `nodes`：id 自增主键，parent_id，type varchar(8) = folder/file，name varchar(255)，share_id char(32) 随机 hex 唯一，password_hash varchar(255)，auth_version 默认 1，trash_at，trash_root_id，created_at，updated_at，storage_key char(64)，size_bytes，mime_type varchar(127)，sha256 char(64)，download_count。索引 (parent_id,trash_root_id)、trash_root_id。在锁内检查活动同名冲突。PBKDF2-SHA256 使用站点 auth 密钥派生的盐和 600000 次迭代，同密比较只在已授权的当前祖先链内生效，不向兄弟分支发放凭证。
- `grants`：token_hash char(64)，node_id，scope_hash char(64)，expires_at，主键 (token_hash,node_id)；`limits`：bucket char(64) 主键、attempts、expires_at；`garbage`：storage_key char(64) 主键、created_at。凭证短时 HttpOnly SameSite，绑定授权范围和版本，变化后重新判断。
- `captcha`：token_hash char(64) 主键（随机挑战 ID 或传输票据的 SHA-256），scope_hash char(64) 绑定用途、浏览器和目标，answer_hash char(64) 存挑战的带密钥摘要，传输票据该列为空；started_at、expires_at（后者有索引）。限速使用 `limits` 中与口令隔离的桶。过期即拒绝，无需等待 WP-Cron 每小时清理。
- `uploads`：id char(64) 主键、user_id、parent_id、name varchar(255)、size_bytes、fingerprint char(64)、chunk_size、received、created_at、expires_at，索引 (user_id,parent_id,fingerprint) 和 expires_at。分片保存在私有目录内的随机名 .part 文件，完整校验后重命名为新随机名 .blob，再挂入树。

## PHP 协作

- `Tree::handle(string $op, array $data): array`、`Uploads::handle(string $op, array $data, array $files): array`，与下述 HTTP 操作同名。管理操作由入口鉴权+nonce，模块内部也调用 requireAdmin。入口不会转发任意方法名。
- `Tree::folder(int $id): void` 校验管理员上传父目录（可为 0）；`Tree::createFile(int $parent, string $name, string $key, int $size, string $mime, string $sha256): array` 创建并返回公开 DTO；`Tree::name(string $value): string` 校验单段名（禁止路径、控制符、点段等），上传初始化时用。`Tree::file(int $id): array` 校验完整授权返回原始 nodes 关联行；`Tree::archive(array $ids): array` 整包鉴权，返回去重的原始行列表，每行加 path（相对路径含自身，无首尾 /，含空目录），锁定抛 locked，不泄露子项。`Tree::countDownloads(array $ids): void` 原子递增去重文件。
- `Transfer::preview(string $mime, ?string $name = null): string` 返回 image/audio/video/pdf 或空串，生成 DTO 时传入名称；`Transfer::file(int $id, bool $preview, string $ticket = ''): void`、`Transfer::zip(array $ids, string $ticket = ''): void` 在流入口执行授权，流式输出，入口随后 exit。以真实类型和扩展名白名单决定预览，附件强制下载，nosniff。入口先发私有 no-store 响应头。

## 浏览器协议

`admin-ajax.php`，同源带 cookie。POST FormData / URLSearchParams：`action=xtr_drive`、`op=…`、其余扁平字段，PHP 收到 wp_unslash 之后的字符串。返回 `{success:true,data:{...}}` 或 `{success:false,data:{code:"..."}}` + HTTP 状态。除 boot 外 POST 都带 `nonce`（wp_create_nonce('xtr_drive')）。GET/HEAD 仅文件流。boot 和所有数据/流禁止缓存；管理能力只信服务端 manage_options。

- `boot` → {nonce,admin,captchaRequired,storageReady,storageError,chunkSize,maxSize}，存储错误码仅管理员可见；chunkSize=1048576，maxSize=4294967296。短代码 HTML 不嵌入用户状态、数据或 nonce。captchaRequired 只决定前端流程，传输端依据当前 `is_user_logged_in()` 和 `Core::captchaEnabled()` 独立判断，只有管理员跳过树口令。
- `browse`：id（默认 0）或 share（32 hex，优先），q（当前目录递归搜索，可空），sort=name|size|updated|downloads，order=asc|desc，page 从 1；`trash`：管理员回收站，同样排序分页，展示可还原根项。成功均返回 {current:Node|null,crumbs:[{id,name}],items:Node[],total,page,pageSize,challenge:Node|null}。根 current=null，crumbs 不含虚拟根、含已授权当前目录。文件直达 current 为文件，items=[该文件]，crumbs 至父目录。遇锁只返回首个可见锁项 challenge，current=null、items=[]、total=0，crumbs 至其父目录；解锁后重试原请求。普通列表/搜索中可显示锁项本身，严禁隐藏后代参与计数/排序。
- Node: {id,parentId,type,name,share,locked,protected,ownPassword,size,updated,downloads,preview}，数值为 JSON 数字，状态布尔。protected 表示含继承保护，ownPassword 表示本级设置；锁定时 size/updated/downloads 为 0、preview 为空，不暴露内部路径等。管理员跳过锁。
- `unlock`：id,password → {}。管理员 `mkdir`：parent,name,password（可空）,reuse=1（同名目录直接返回，用于递归上传；普通新建不传）→ {node:Node}；`rename`：id,name；`move`：id,parent；`password`：id,password（空串仅撤销本级）；`delete`、`restore`、`purge`：id；以上除 mkdir 成功返回 {} 或 {node:Node}。移动目标可通过 browse 分页选择。
- 管理员 `upload_init`：parent,name,size,fingerprint → {upload,received}，重选同内容再次 init 续传；fingerprint = SHA-256(依次连接各 1 MiB 分片 SHA-256 小写 hex 的 ASCII 字符串)，空文件即 SHA-256('')；分片读取不把整文件载入内存，保证 HTTP 本地环境可用。`upload_chunk`：upload,offset,sha256,chunk（二进制 multipart）→ {received}；`upload_status`：upload → {received}；`upload_complete`：upload → {node:Node}，服务端重算校验后入树；`upload_cancel`：upload → {}。upload 为 64 hex。目录通过 mkdir + reuse 逐级创建。
- 单文件 GET/HEAD `?action=xtr_drive_file&id=整数&preview=1`（省略 preview 即附件）；批量 POST 表单 `action=xtr_drive_zip`，nonce，ids（逗号分隔的正整数，最多 200 项）。需验证码时另带本次 `ticket`，单文件放在查询串、ZIP 放在表单。文件/ZIP 成功直接流，失败仅安全错误码。ZIP 支持目录、ZIP64 和 UTF-8。预览、HEAD 和非零偏移续传不计下载。
- 稳定错误码：bad_request, bad_name, not_found, forbidden, nonce, locked, wrong_password, captcha_invalid, captcha_cookie, captcha_required, captcha_unavailable, rate_limited, conflict, cycle, busy, database, storage, too_large, upload_expired, offset, integrity, unsupported, range, internal。不识别时给通用提示。管理设置需能区分 storage_unset、storage_missing、storage_unsafe、storage_unwritable、storage_web_root。

## 游客挑战与传输票据

1. 浏览、搜索、分享链接和口令解锁没有验证码。每次新操作先捕获 `scope=download|preview|zip` 和 `ids`（单文件一个十进制正整数，ZIP 为全部选中 ID 的 CSV）。传输前 POST `op=captcha`、scope、ids，换图可带 previous 使原绑定的旧图失效。返回 `{challenge,image}`，后者为 PNG data URI。服务端先检查文件或整棵打包树的读取权，未解锁不发图。
2. `includes/captcha-image.php` 用本地 5×7 字模、随机位置和倾斜、干扰线和噪点生成索引 PNG，直接编码单块 DEFLATE，无 GD、zlib 或字体依赖。四位同时包含大写字母和数字，排除易混淆字符。随机挑战 ID 和票据各为 32 随机字节的 64 位小写十六进制串。答案仅以含挑战 ID、站点密钥的 HMAC 保存，大小写不敏感，不输出答案字段。
3. POST `op=captcha_verify`、scope、ids、challenge、answer → `{ticket}`。独立的随机会话 Cookie 使用 HttpOnly、SameSite=Strict、路径 /，HTTPS 加 Secure 与 __Host- 前缀。挑战与票据分别绑定浏览器、用途、操作和整数去重排序后的完整选择集。命中后在站点锁内原子删除挑战再判断答案，错误也消费，失败不得自动重试传输。重新检查树权限后才签发新票据。每张图和待启动票据各 120 秒；出图和验证分别按 5 分钟每个浏览器 30 次、来源地址 90 次限制，IPv6 按 /64。
4. `includes/captcha.php` 的 `Captcha::ticket()` 在流入口检查绑定和有效期；每次仍执行 `Tree::file()` 或 `Tree::archive()`。在同一站点锁内检查对象、类型和范围，再调用 `begin()`，成功后计数，释放锁才输出。HEAD 校验授权但不消费、不延时、不计数；附件第一次 GET 从 0 开始（可带显式 0 起始 Range），以条件更新标记已启动。之后 24 小时内只允许非零起始的单段 Range，拒绝后缀范围、从头重放和不匹配的 If-Range。ZIP 启动时删除票据，不能重放。
5. 预览票据首次 GET 后 2 小时内允许同文件内联 GET、HEAD 和任意合法单段 Range，包括 PDF 阅读器重新获取整个文档。新开预览、在预览中点击下载均另行验证。页面只给原生媒体或 iframe 设置 URL，ZIP 用隐藏表单，JS 不缓冲文件。已送出的字节可被保存，服务器也无法得知客户端实际落盘进度。票据不进入分享链接或本地存储，部署时应对文件查询串、Cookie、POST 正文关闭日志采集。

验证码错答或失效为 `captcha_invalid`（403，换图重试），提交时缺少浏览器 Cookie 为 `captcha_cookie`（403），缺失、过期或越权的传输票据为 `captcha_required`（403），生成或状态存储失败时拒绝操作并提示错误，超出限额为 `rate_limited`（429）。管理员关闭或用户已登录时沿用原传输流程，仍校验当前口令和操作权限。
