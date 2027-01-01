# XTR Drive 1.0 · 模块契约

PHP 8.1+ 64 位，WordPress 6.3+，单站点，MySQL/MariaDB InnoDB；命名空间 `XTRDrive`。无构建依赖。所有 PHP 文件阻止直接访问。以下均为静态方法。返回数组或指定类型，失败抛 `new DriveError(string $code, int $status = 400)`，不要把异常原文、SQL、路径、口令或内部对象返回给用户。

## 模块与一致性

- 入口 `xtr-drive.php`、`includes/{core,install,settings,http}.php`：注册设置、短代码、资源、AJAX、每小时清理；`XTR_DRIVE_VERSION`、`XTR_DRIVE_FILE` 为全局常量。提供 `Core::table(string $suffix): string`（站点前缀+xtr_drive_+后缀），`Core::admin(): bool`、`Core::requireAdmin(): void`，`Core::locked(callable $fn): mixed`（可重入、站点级 MySQL 咨询锁，非事务），`Core::transaction(callable $fn): mixed`（非嵌套，回滚异常），`Core::storagePath(): string`（常量 XTR_DRIVE_STORAGE 优先，否则选项 xtr_drive_settings 的 storage 字段，空串即未配置），`DriveError::$error` / `$status`。数据库时间均 Unix 秒整数。
- A：`includes/tree.php` 定义 `Tree`，可自行 require 同目录 `tree-*.php`。负责所有树查询、授权、管理、回收、搜索、同密、限速。任何树写入由 A 用 Core::locked + 必要事务串行，读使用一致快照，异常/孤儿/循环拒绝。彻底删除在事务中先登记垃圾对象再删节点，提交后尝试 `Storage::remove(string $key): void`，失败保留待重试；`Tree::cleanup(): void` 负责过期限速/凭证与垃圾重试。
- B：`includes/storage.php` 定义 `Storage`、`Uploads`、`Transfer`，可自行 require 同目录 `storage-*.php`。提供 `Storage::root(?string $candidate = null): string`（默认 Core::storagePath；验证已存在可写绝对目录，在实际 DOCUMENT_ROOT、ABSPATH、WP_CONTENT_DIR 外，缺 DOCUMENT_ROOT 要求常量 XTR_DRIVE_WEB_ROOT 指明，防链接绕过、拒绝不安全配置）；`Storage::remove` 可重复调用。`Uploads::cleanup(): void` 清理过期残片。与树变更交接用同一 Core::locked，禁止锁住长时间流式输出。ZIP 先检查完整授权，不跳过无权子树或泄露其信息。
- C：`assets/drive.js`、`assets/drive.css`（如有拆分先通知主代理）。主入口在前台加载，短代码只输出 `<div class="xtr-drive" data-xtr-drive data-ajax="…admin-ajax.php" data-language="auto|zh|en"></div>` 和 noscript。动态发现挂载点和导航变化，保持主题页面；分享链接使用当前短代码页 URL 的 `xtr_share` 参数，保留其他 WP 参数。所有操作在本页，口令仅本次 POST。提供稳定 data 属性，和 D 约定可测 JS 函数。
- D：`tests/`、`tools/`，离线单元/集成测试、独立临时 WP 站点测试脚本和说明、发布 ZIP 白名单工具。发布包括入口、includes/、assets/、README.md、LICENSE、docs/architecture.md；不含开发文件。测试文件运行时仅在本仓库隔离新建且 finally 清理，绝不访问现有站点或启动服务。

## 存储

主入口建表。所有 id 和时间/字节/计数为 BIGINT UNSIGNED 非空默认 0，字符串非空默认空（name 除外）。全局虚拟根 id=0，不入表。

- `nodes`：id 自增主键，parent_id，type varchar(8) = folder/file，name varchar(255)，share_id char(32) 随机 hex 唯一，password_hash varchar(255)，auth_version 默认 1，trash_at，trash_root_id，created_at，updated_at，storage_key char(64)，size_bytes，mime_type varchar(127)，sha256 char(64)，download_count。索引 (parent_id,trash_root_id)、trash_root_id。A 在锁内检查活动同名冲突。仅存安全口令哈希；可按站点密钥加固的慢 KDF 判断同密，不另存明文或裸快哈希。
- `grants`：token_hash char(64)，node_id，scope_hash char(64)，expires_at，主键 (token_hash,node_id)；`limits`：bucket char(64) 主键、attempts、expires_at；`garbage`：storage_key char(64) 主键、created_at。凭证短时 HttpOnly SameSite，绑定授权范围和版本，变化后重新判断。
- `uploads`：id char(64) 主键、user_id、parent_id、name varchar(255)、size_bytes、fingerprint char(64)、chunk_size、received、created_at、expires_at，索引 (user_id,parent_id,fingerprint) 和 expires_at。B 可在私有目录内另存分片清单。需要其他列先通知主代理。

## PHP 协作

- `Tree::handle(string $op, array $data): array`、`Uploads::handle(string $op, array $data, array $files): array`，与下述 HTTP 操作同名。管理操作由入口鉴权+nonce，A/B 内部也要 requireAdmin。入口不会转发任意方法名。
- `Tree::folder(int $id): void` 校验管理员上传父目录（可为 0）；`Tree::createFile(int $parent, string $name, string $key, int $size, string $mime, string $sha256): array` 创建并返回公开 DTO；`Tree::name(string $value): string` 校验单段名（禁止路径、控制符、点段等），B 上传初始化时用。`Tree::file(int $id): array` 校验完整授权返回原始 nodes 关联行；`Tree::archive(array $ids): array` 整包鉴权，返回去重的原始行列表，每行加 path（相对路径含自身，无首尾 /，含空目录），锁定抛 locked，不泄露子项。`Tree::countDownloads(array $ids): void` 原子递增去重文件。
- `Transfer::preview(string $mime): string` 返回 image/audio/video/pdf 或空串，由 A 生成 DTO 时用；`Transfer::file(int $id, bool $preview): void`、`Transfer::zip(array $ids): void` 流式输出，入口随后 exit。B 以真实类型+安全白名单决定预览，附件强制下载，nosniff。入口先发私有 no-store 响应头。

## 浏览器协议

`admin-ajax.php`，同源带 cookie。POST FormData / URLSearchParams：`action=xtr_drive`、`op=…`、其余扁平字段，PHP 收到 wp_unslash 之后的字符串。返回 `{success:true,data:{...}}` 或 `{success:false,data:{code:"..."}}` + HTTP 状态。除 boot 外 POST 都带 `nonce`（wp_create_nonce('xtr_drive')）。GET/HEAD 仅文件流。boot 和所有数据/流禁止缓存；管理能力只信服务端 manage_options。

- `boot` → {nonce,admin,storageReady,storageError,chunkSize,maxSize}，错误码仅管理员可见；chunkSize=1048576，maxSize=4294967296。短代码 HTML 不嵌入状态、数据或 nonce。
- `browse`：id（默认 0）或 share（32 hex，优先），q（当前目录递归搜索，可空），sort=name|size|updated|downloads，order=asc|desc，page 从 1；`trash`：管理员回收站，同样排序分页，展示可还原根项。成功均返回 {current:Node|null,crumbs:[{id,name}],items:Node[],total,page,pageSize,challenge:Node|null}。根 current=null，crumbs 不含虚拟根、含已授权当前目录。文件直达 current 为文件，items=[该文件]，crumbs 至父目录。遇锁只返回首个可见锁项 challenge，current=null、items=[]、total=0，crumbs 至其父目录；解锁后重试原请求。普通列表/搜索中可显示锁项本身，严禁隐藏后代参与计数/排序。
- Node: {id,parentId,type,name,share,locked,protected,ownPassword,size,updated,downloads,preview}，数值为 JSON 数字，状态布尔。protected 表示含继承保护，ownPassword 表示本级设置；锁定时 size/updated/downloads 为 0、preview 为空，不暴露内部路径等。管理员跳过锁。
- `unlock`：id,password → {}。管理员 `mkdir`：parent,name,password（可空）,reuse=1（同名目录直接返回，用于递归上传；普通新建不传）→ {node:Node}；`rename`：id,name；`move`：id,parent；`password`：id,password（空串仅撤销本级）；`delete`、`restore`、`purge`：id；以上除 mkdir 成功返回 {} 或 {node:Node}。移动目标可通过 browse 分页选择。
- 管理员 `upload_init`：parent,name,size,fingerprint → {upload,received}，重选同内容再次 init 续传；fingerprint = SHA-256(依次连接各 1 MiB 分片 SHA-256 小写 hex 的 ASCII 字符串)，空文件即 SHA-256('')；分片读取不把整文件载入内存，保证 HTTP 本地环境可用。`upload_chunk`：upload,offset,sha256,chunk（二进制 multipart）→ {received}；`upload_status`：upload → {received}；`upload_complete`：upload → {node:Node}，服务端重算校验后入树；`upload_cancel`：upload → {}。upload 为 64 hex。目录通过 mkdir + reuse 逐级创建。
- 单文件 GET/HEAD `?action=xtr_drive_file&id=整数&preview=1`（省略 preview 即附件）；批量 POST 表单 `action=xtr_drive_zip`，nonce，ids（逗号分隔的正整数，最多 200 项）。文件/ZIP 成功直接流，失败仅安全错误码。ZIP 支持目录、ZIP64 和 UTF-8。预览、HEAD 和后续 Range 不计下载。
- 稳定错误码：bad_request, bad_name, not_found, forbidden, nonce, locked, wrong_password, rate_limited, conflict, cycle, busy, database, storage, too_large, upload_expired, offset, integrity, unsupported, range, internal。新增错误码请同步；不识别时给通用提示。管理设置需能区分 storage_unset、storage_missing、storage_unsafe、storage_unwritable、storage_web_root。
