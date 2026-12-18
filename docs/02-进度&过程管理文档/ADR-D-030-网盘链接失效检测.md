# ADR D-030 · 网盘公开分享链接失效检测（2026-12-18）

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.4.0-stage3 → 1.5.0-stage3`（6 个新 operation 均 `planned`）；`openapi.yaml` 不变（`1.10.0-stage3`）
> **DDL**：`contracts/db/core-12.sql` 第 18 节；迁移 `server/database/migrations/20261218_0025_create_netdisk_check_result.sql`
> **边界**：只改 `docs/`、`contracts/`、`server/database/migrations/` 纯 DDL；不改 `server/app`、`admin/`、`ZWXC-Star/`、`web/`，不实现业务代码，不跑构建，不 push。

## 1. 背景与目标

**用户定稿口径**
- 归属「合规巡检 → 网盘检测」，权限沿用 `link.manage`，不新增一级菜单（后台已有 `/netdisk-checks` 入口与占位页）。
- 支持百度网盘、阿里云盘、夸克、123 云盘、天翼云盘、迅雷云盘的**公开分享链接**；从资源外链表识别，**无法识别的域名不报错，跳过并计入统计**。
- 状态：`valid`/ `invalid`/ `password_required`/ `unknown`/ `rate_limited`；结果保留最近检测时间、HTTP/适配器错误摘要。
- 默认只标记、不自动下架；`invalid` 可在后台人工处理（下线或忽略），不做批量自动动作。
- 复用现有 `job`/`job_item`，新增 `job_type=netdisk_check`；检测结果落新表或扩展现有 `link_check`，二选一并说明理由。

**现状证据（历史基线）**
- **现有“外链巡检”没有独立 `link_check` 表**：`server/app/service/LinkCheckService.php:14-26`（`JOB_TYPE='link_check'`、状态枚举在 `resource.extra`）、`server/database/migrations/20261216_0006_create_job_tables.sql:11-53`（`job`/`job_item`）、`server/database/migrations/20261217_0012_extend_job_item_targets.sql:7-73`（`job_item` 目标键 `(job_id,target_type,target_key)`）、`contracts/db/stage2-tables.sql:6`（明确“不新建 link_check 表”）；巡检结果写 `resource.extra`（`link_status`/`last_checked_at`/`last_http_status`/`fail_count`/`last_error`），见 `server/app/service/LinkCheckService.php:308-386`。
- **资源外链字段**：`contracts/db/core-12.sql:44-82`（`resource.extra JSON`、`storage_kind`）；`contracts/admin.yaml:158-166`（「外链域名白名单与下载安全」）与 `Resource.extra` 约定 `link_url`/`link_code`/`link_expire_at`/`link_status`；白名单校验 `server/app/support/LinkWhitelist.php:57-105`。
- **现有异步任务范式**：合规重扫 `server/app/service/ComplianceService.php:20-41`（`JOB_TYPE='compliance_rescan'`、`rescanCreate` 建 `job`+`job_item` 后返回 `202`、worker `rescanRunPending` 逐条执行，见 `:940-1086`）；任务表通用列 `server/database/migrations/20261216_0006_create_job_tables.sql:11-46`。
- **契约与后台占位**：管理端外链巡检 `/link-checks` `contracts/admin.yaml:3859-4026`、`/settings/link-domain-whitelist` `:4363` 起；`JobType` 现有枚举 `contracts/admin.yaml:10408-10455`（无 `netdisk_check`）；后台占位页 `admin/src/views/links/NetdiskChecksView.vue:1-26`、路由 `admin/src/router/modules.ts:222-228` 与 `admin/src/router/index.ts:349-357`（权限已为 `link.manage`，标题/功能项已列 6 家网盘）。
- **HTTP 探测与脱敏基线**：`server/app/support/HttpLinkProbe.php:7-105`（仅 http/https、HEAD 回退 GET、5s 连接/10s 总超时、错误不含原始 URL）；`server/app/service/LinkCheckService.php:761-781`（错误摘要脱敏、截断 200 字）。

> 事实更正：任务描述中的“现有 `link_check` 表”在基线中不存在；现有实现是 `job_type=link_check`+ `job/job_item`+ `resource.extra`，本 ADR 按源码事实设计，不改写旧实现。

## 2. 方案选项与取舍

### 2.1 结果存储：新建 `netdisk_check_result` vs 扩展现有“link_check”（`resource.extra`）

| 方案 | 做法 | 利 | 弊 | 结论 |
|---|---|---|---|---|
| **A. 新建 `netdisk_check_result`** | 每资源外链最近一条结果；存 `platform`/`status`/`http_status`/`error_summary`/`adapter_version`/`last_checked_at`/`last_job_id`/`last_item_id` 与人工处理字段；任务/子项复用 `job`/`job_item` | 不污染 `resource.extra`；与 `link_check` 的 `link_status` 互不覆盖；可按状态/平台/处理态筛选与单条重检；支持人工处理留痕（处理人/时间/备注）；结构清晰可索引；可保留最近结果 | 多 1 张表；需与 `job_item` 关联（`result_id` 回填 `after_value`） | **选定** |
| B. 扩展现有 `resource.extra`（所谓 `link_check` 扩展） | 在 `extra` 增加 `netdisk_status`/`netdisk_checked_at` 等键 | 零新表 | `extra` 是自由 JSON，无法索引筛选/唯一约束；与 `link_status`/`last_checked_at` 语义冲突（同一资源的巡检结果会被覆盖）；无法表达多平台、人工处理状态与审计留痕；单条重检/结果列表需全表 JSON 扫描 | 否 |
| C. 新建独立“任务+结果”双表 | 不复用 `job`/`job_item` | 表结构贴合业务 | 与既有 `link_check`/`compliance_rescan` 管线重复，违反“复用、不另造管线” | 否 |

**唯一键与去重**：`uk_netdisk_check_result_link(resource_id, link_hash)`，`link_hash` 为规范化外链 URL（小写 scheme/host、去尾点、去 fragment）的 SHA-256；**不存原始 URL 与提取码**（原始链接仍在 `resource.extra.link_url`/`link_code`，结果接口不返回）。同一资源外链变更时生成新 `link_hash` 新行，旧行保留供追溯；单条重检按当前 `extra.link_url` 重新计算哈希，不匹配返回 `409/40902`。

### 2.2 任务管线：复用 `job`/`job_item`

| 决策点 | 结论 |
|---|---|
| 任务类型 | `job.job_type='netdisk_check'`；`params` 保存 `{scope,limit,reason[,resource_ids]}` |
| 子项粒度 | 每资源 1 条：`target_type='resource'`、`target_key='resource:<resource_id>'`、`resource_id=<id>`，唯一键 `(job_id,target_type,target_key)` 复用 0012 |
| 执行方式 | 异步：`POST /netdisk-checks` 建 `job(status=pending)`+ `job_item(status=pending)` 返回 `202`；单实例 worker 按 `status=pending` 领取、逐条执行、结束时汇总 `job` 状态/计数（同 `ComplianceService::rescanRunPending` 范式，`ComplianceService.php:1063-1086`） |
| 子项状态 | `success`：完成探测并写入 5 种检测状态之一；`skipped`：未识别域名/缺外链/URL 非法（不报错，计入 `skipped_count`）；`failed`：任务/资源/内部异常（不覆盖既有结果）；`pending`/`running` 用于异步流转；`job` 汇总 `total=success+failed+skipped` |
| 任务汇总计数 | `NetdiskCheckTask` 的 `valid_count`/`invalid_count`/`password_required_count`/`unknown_count`/`rate_limited_count` 由本任务 `job_item.after_value` 汇总（历史任务统计不随结果表更新漂移）；`skipped_count` 由 `job_item.status=skipped` 汇总；`success_count` 为完成探测条目数，`failed_count` 仅异常失败（`unknown`/`rate_limited` 属于已分类结果，计入 `success_count` 与对应状态计数） |
| 选择范围 | `scope=due`：已发布 `storage_kind=link_only` 且存在 `extra.link_url` 的资源，按“尚无结果优先 → `last_checked_at` 升序 → `resource_id` 升序”，`limit` 默认 200、最大 500（沿用 `LinkCheckService.php:23-29` 与 `selectDueResources` `:749-759` 口径）；`scope=resources`：显式 `resource_ids`1..200、去重、仅 `link_only`（否则 `422/40001`） |

### 2.3 适配器边界

- **严格分层**：`NetdiskAdapter` 只负责“给定规范化 URL/提取码 → 返回统一结果”，不写数据库、不写审计、不创建任务、不直接决定资源上下架；域名识别、任务调度、限流、结果落库、审计由服务层统一完成（后续实现时放 `server/app/service/Netdisk*` 与 `server/app/support/Netdisk*`，本轮不建文件）。
- **适配器注册表**：按 host 精确/后缀映射到 `NetdiskCheckPlatform`（`baidu`/`aliyun`/`quark`/`pan123`/`tianyi`/`xunlei`），域名清单一处维护并带 `adapter_version` 写入结果，便于灰度与结果溯源；未命中注册表的域名返回“不支持”信号，由服务层记为 `skipped`（`unsupported_domain`），**不是错误**。
- **输入输出契约**：适配器接收 `url`、可选 `link_code`、超时/UA 配置；返回 `{status, http_status, error_summary}`，`status` 只能是 5 种枚举之一；**适配器不得返回或记录原始 URL/提取码到结果与日志**；错误摘要统一经现有脱敏口径（去掉 URL/提取码、压缩空白、截断 ≤255 字符，参考 `LinkCheckService.php:761-781`）。
- **HTTP 客户端复用**：优先复用现有 `HttpLinkProbe` 的超时/UA/仅 http(s)/不跟随跨协议/错误不外泄约定（`HttpLinkProbe.php:66-105`）；因网盘分享页通常需 GET 页面特征而非 HEAD，实现时可在同支持层扩展受限 GET（限响应体大小、只读、不落地、不执行页面脚本），不引入浏览器自动化、不引入第三方 SDK。
- **判定保守原则**：仅当适配器拿到**确定性失效信号**（如分享不存在/已过期/已取消/已删除的标准页面或官方公开接口错误码）才返回 `invalid`；遇到验证码、登录墙、反爬页、页面结构变化、超时、5xx、解析异常一律返回 `unknown`（或限流信号 `rate_limited`），避免误判导致客户资源被误标失效。
- **提取码**：`password_required` 表示公开页要求提取码/当前提取码无效或缺失，属于正常业务状态；首版不尝试绕过提取码页面，不用账号池/登录态抓取；是否携带 `extra.link_code` 校验与判定信号写入待决 NC-01。

### 2.4 限流与重试

| 项 | 设计口径（默认值，待决 NC-01/NC-04 可调） |
|---|---|
| 调度 | 单实例 worker（沿用 4C/4G、无 Docker/K8s 口径）；同一时间只处理少量待执行任务；默认建议每日低峰（03:00–05:00 Asia/Shanghai）执行 `due`，可手动建任务 |
| 批大小 | 单任务最多 500（默认 200，同外链巡检上限） |
| 串行与并发 | 单任务内串行探测；对同一平台（host）全局并发 1，不并行打同一网盘站点 |
| 间隔 | 每次探测之间加固定间隔 + 随机抖动（建议 1–3s 起步，按平台调整）；不同平台可交替但不提升总并发 |
| 超时 | 连接 5s / 总 10s（沿用 `HttpLinkProbe.php:76-77`），适配器不得无限等待 |
| 单次重试 | 仅对瞬时错误（网络超时、5xx）在单次探测内重试 2 次（共 3 次尝试，沿用 `LinkCheckService::PROBE_ATTEMPTS=3`，`:31-32`），指数退避 + 抖动；`invalid`/`password_required` 不重试 |
| 限流处理 | 收到 HTTP 429 或平台限流信号 → 结果记 `rate_limited`（含 `http_status`/脱敏摘要），**不重试、不判 invalid**；记录平台冷却窗口（建议 1h），冷却期内跳过该平台或直接写 `rate_limited`；连续多次限流触发任务级熔断并暂停剩余子项（保持 `pending`/置 `skipped` 待下轮，具体待 NC-01） |
| 单条重检 | 与批量共用限流闸门；冷却期内返回 `429/42901`；建议单结果重检频率上限（如 1 次/分钟）待 NC-04 |
| 重试失败项 | 沿用通用任务重试上限 3（`job_item.retry_count`），首版不新增单独 retry-failed 端点（用户未要求；失败项可由下次任务或单条重检覆盖） |

### 2.5 反爬与合规风险

- **反爬现实**：网盘分享页普遍存在 JS 渲染、登录/验证码、WAF、动态签名与频控；无官方开放 API 的平台（如夸克）能力未核实（`docs/01-项目规划文档/星辰微库新项目规划.md:146`、`docs/02-进度&过程管理文档/项目进度与里程碑.md:188`）。因此适配器可能长期只能得到 `unknown`/`password_required`，**产品与验收必须接受 `unknown` 非错误**，不能为了“检出率”硬判 `invalid`。
- **红线**：只访问公开分享页/官方公开接口；不使用登录账号池、Cookie 池、验证码绕过、代理池、无头浏览器/自动化渲染（与 `AGENTS.md` 三“不在应用机做转码/杀毒/浏览器自动化”一致）；不抓取与检测无关的内容；不将网盘页面内容入库；不伪造 UA 冒充普通浏览器之外的欺骗行为（统一声明式 UA，如 `XingchenWeiku-NetdiskChecker/<version>`，具体 UA 与是否遵循 robots/服务条款见 NC-02）；不向第三方上传资源内容。
- **法律/条款风险**：批量探测可能触及平台服务条款与频率限制；默认低频、低峰、仅公开链接；如平台明确禁止自动探测，应由运营把该平台适配器下线或仅保留人工检测（待决 NC-02 由用户/法务确认）。
- **信息泄露**：结果列表/任务详情/日志/审计不返回原始分享 URL 与提取码；结果表只存 `link_host` 与哈希；错误摘要脱敏；管理端仍通过资源详情查看原链接（既有权限）。

### 2.6 为什么不自动下架

1. **误判代价高**：网络超时、平台限流、反爬页、页面改版、提取码校验策略变化都可能造成假 `invalid`；自动下架会直接把可售/已发布资源从 C 端隐藏，影响已购用户与收益。
2. **与现网口径一致**：外链巡检 P2-13 已定“连续失败仅标 `invalid`、不自动下架”（`待决事项.md` P2-13，`contracts/admin.yaml` 外链巡检描述），D-027 合规重扫同样“只刷新状态、不自动下架”（`ADR-D-027`§3.4）；网盘检测沿用同一治理原则。
3. **可追溯与责任**：下架属敏感操作，需人工确认、填写理由并写审计（对应 `AGENTS.md` 五“敏感操作二次确认并写审计”）；自动批量下架无法逐条复核。
4. **人工处理路径**：仅对 `status=invalid` 且 `handle_status=pending` 的结果，管理员可 `action=ignore`（标记忽略）或 `action=offline`（复用既有资源下架语义：置 `offline`、清渠道、写 `web_publish_event`、**不撤销既有权益**，另写 `resource.offline` 审计）；两者均需 `confirm=true` 与 `link.manage`，不做批量自动动作。
5. **不改动已处理结果**：重新检测只更新检测字段（`status`/`http_status`/`error_summary`/`adapter_version`/`last_checked_at`），不自动翻转 `handle_status`，也不自动恢复已下线资源；恢复由上架流程人工处理。

## 3. 契约、权限、审计与错误码

### 3.1 管理端契约 `contracts/admin.yaml` `1.4.0-stage3 → 1.5.0-stage3`（无破坏性）

新增 5 path / 6 operation（全部 `x-status: planned`，权限统一 `x-permission: link.manage`，不新增权限码与一级菜单）：

| Method & Path | operationId | 说明 |
|---|---|---|
| `GET /netdisk-checks` | `netdiskCheckTaskList` | 任务列表，筛选 `status`/`created_from`/`created_to`，排序白名单 `job_id`/`created_at`/`updated_at` |
| `POST /netdisk-checks` | `netdiskCheckTaskCreate` | 创建 `job_type=netdisk_check` 异步任务，返回 `202`+ `NetdiskCheckTask`；可选 `Idempotency-Key` |
| `GET /netdisk-checks/{job_id}` | `netdiskCheckTaskDetail` | 任务详情 + 最多 500 条子项（平台、检测状态、`result_id`、跳过原因、脱敏错误摘要） |
| `GET /netdisk-checks/results` | `netdiskCheckResultList` | 结果列表与筛选：`status`/`platform`/`handle_status`/`resource_id`/`keyword`(host)/`last_checked_from`/`last_checked_to`；排序白名单 `result_id`/`last_checked_at`/`updated_at` |
| `POST /netdisk-checks/results/{result_id}/recheck` | `netdiskCheckResultRecheck` | 单条同步重检（复用适配器/限流管线；外链变更/不支持 `409/40902`，冷却中 `429/42901`） |
| `POST /netdisk-checks/results/{result_id}/mark` | `netdiskCheckResultMark` | `invalid` 人工处理：`action=offline|ignore`+ `confirm=true`+ 可选 `reason` |

- **新增 schema**：`NetdiskCheckPlatform`、`NetdiskCheckStatus`、`NetdiskCheckHandleStatus`、`NetdiskCheckScope`、`NetdiskCheckSkipReason`、`NetdiskCheckTask*`、`NetdiskCheckResult*`、`NetdiskCheckTaskCreateRequest`、`NetdiskCheckResultMarkRequest`；新增参数 `NetdiskCheckResultId`。
- **枚举续段**：`JobType` 新增 `netdisk_check`；`AuditAction` 新增 `netdisk.check`/`netdisk.result_recheck`/`netdisk.result_mark`；`AuditObjectType` 新增 `netdisk_check_result`。
- **错误码**：不新增。复用 `40001`（字段/confirm/分页排序校验）、`40002`（枚举非法）、`40301`（无权限）、`40401`（任务/结果/资源不存在）、`40902`（状态不允许/外链变更/重复处理）、`42901`（平台限流冷却/请求频繁）、`50000`（内部错误）。
- **计数**：**109 path / 142 op（132 implemented / 10 planned）**。`openapi.yaml` 不变（`1.10.0-stage3`，32 path / 34 op）。
- **版本**：仅新增可选端点/表/枚举，无删除/改名/必填变化，次版本递增 `1.4.0-stage3 → 1.5.0-stage3`。

### 3.2 DDL（幂等纯 DDL）

- `contracts/db/core-12.sql` 第 18 节（`:443-470`）与迁移 `server/database/migrations/20261218_0025_create_netdisk_check_result.sql`：
  - `netdisk_check_result`：主键 `result_id`；`resource_id`、`link_hash CHAR(64)`、`link_host`、`platform`、`status`、`http_status`、`error_summary VARCHAR(255)`、`adapter_version`、`last_checked_at`、`last_job_id`/`last_item_id`、`handle_status`、`handled_by`、`handled_at`、`handle_reason`、`created_at`/`updated_at`；
  - 唯一键 `uk_netdisk_check_result_link(resource_id, link_hash)`；索引 `status+last_checked_at`、`platform+status`、`handle_status+status`、`last_job_id`、`last_checked_at`；
  - 不建 `resource_id` 外键（保留资源删除/合并后的历史结果，与 `job_item` 口径一致）；不含 `app_id`/`tenant_id`、无 DML 种子、无 `DROP/TRUNCATE/DELETE`；文末 `INSERT IGNORE INTO schema_migrations`。
- `server/database/migrations/README.md` 本轮未改（不属于 `docs/`/`contracts/` 且非纯 DDL 迁移文件），0021~0025 的 README 条目待后续文档任务补齐（同 D-028 处理）。

## 4. 风险、待决与回退

- **待决事项（写入 `待决事项.md`§26，NC-01~NC-04）**：
  - NC-01 适配器探测方式与信号（公开页/公开接口、提取码处理、各平台确定性失效标记、超时/重试次数、429 冷却与熔断阈值）；
  - NC-02 反爬与合规边界（UA 声明、是否遵循 robots/服务条款、明确禁止的绕过手段、无官方 API 平台的降级策略）；
  - NC-03 人工下线动作细节（是否额外要求 `resource.publish` 权限、是否检查/保留权益、`reason` 是否必填、被忽略结果是否参与后续任务选择）；
  - NC-04 结果保留与重检频率（`netdisk_check_result` 历史行/旧链接行是否清理归档、单条重检频率上限、worker 每日低峰时刻）。
- **代价**：新增 1 张结果表与 6 个 planned 端点；异步 worker 与平台限流使检测有延迟；首版适配器可能只能判定 `valid`/`password_required`/`unknown`，`invalid` 检出率取决于平台公开页面稳定性。
- **风险**：平台改版/反爬导致 `unknown` 偏高；`rate_limited` 需退避避免封禁；人工 `offline` 误操作由二次确认 + 审计 + 不撤权益兜底（仍待 NC-03 确认权限细节）。
- **回退**：`git revert` 本分支提交；DDL 新表保留不影响旧代码与既有 `link_check`；契约版本退回 `1.4.0-stage3`；未改任何业务代码与 `admin/`。
- **验证（本轮）**：PyYAML 解析 `contracts/admin.yaml`；`$ref` 无悬空；路径/operation 计数与 `1.4.0-stage3` 对比一致（+5 path / +6 op，全 planned）；`core-12.sql` 第 18 节与迁移 0025 字段一致；未跑 DB 迁移、lint CLI、三端编译与前后端构建（本轮只改 docs/contracts + 纯 DDL，无业务代码）。
