# ADR D-034 · 小程序流量主广告位配置（2026-12-18）

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **关联契约**：`contracts/admin.yaml` `1.7.0-stage3 → 1.8.0-stage3`（新增 1 path / 2 op，均 `planned`）；`openapi.yaml` `1.11.0-stage3 → 1.12.0-stage3`（新增 1 path / 1 op，均 `planned`）
> **DDL**：`contracts/db/core-12.sql` 第 20 节（`:553` 起）新增 `ad_event`；迁移 `server/database/migrations/20261218_0027_create_ad_event.sql`；广告位配置复用既有 `setting` 表（`key=ad_slots`，`type=json`），**不新建配置表**
> **边界**：只改 `docs/`、`contracts/`、`server/database/migrations/` 纯 DDL；不改 `server/app`、`admin/`、`ZWXC-Star/`、`web/`，不写业务代码，不跑构建，不 push。

## 1. 背景与目标

微信小程序流量主广告是本项目主要变现手段之一（路线图 §5，`待决事项.md`§29 `RM-01`~`RM-03`）。用户已确认设计口径：

- 后台可配置，**默认关闭**；`ad_unit_id` 由配置注入、由用户提供，未配置时广告位不渲染、流程直接放行。
- 广告形态：激励视频（下载/获取网盘链接前）、Banner、插屏、原生模板；每个位置独立开关、频次、每日上限。
- 会员免广告：作为会员权益判断，会员不展示广告、直接放行；非会员按配置观看。
- 频控与降级：按用户/设备每日上限、同一资源重复进入不重复计、无填充或加载失败直接放行不卡流程。
- 归因：广告曝光带 `visit_id` 与渠道，进现有归因体系（D-032）；收益以微信后台为准，本系统不记账。
- 合规：不诱导点击、不遮挡关闭、已付费内容不强制观看。

**现状证据（历史基线）**

- **后台设置页**：`admin/src/views/system/` 仅有 `AdminsView.vue`/`RolesView.vue`/`AuditLogsView.vue`；`admin/src/views/modules/SystemView.vue:10-15` 仅三个页签（管理员/角色权限/审计日志），**无通用设置页、无广告配置页**。既有设置页按业务域分散：`admin/src/views/membership/MembershipSettingsView.vue:12`（`setting.manage`）、`admin/src/views/links/LinkWhitelistView.vue`（`link.manage`）。
- **server/config**：`server/config/` 有 `wechat.php`、`payment.php`、`attribution.php`、`seo.php` 等，**无广告配置**；`ad_unit_id` 需运营后台运行时配置，不适合放环境变量。
- **现有 settings 接口**：`server/app/admin/controller/Setting.php:13-60`；`server/app/service/SettingService.php:23-27`（`LINK_DOMAIN_WHITELIST`/会员三键常量）、`:39`（`getMembershipSettings`）、`:103`（`updateMembershipSettings`）、`:331`/`:357`（外链白名单读写）；路由 `server/route/app.php:158-173`；契约 `contracts/admin.yaml` `/settings/membership`（`implemented`）、`/settings/link-domain-whitelist`。
- **配置表**：`contracts/db/core-12.sql:187-195` `setting`（`key`/`value`/`type`/`version`/`created_at`/`updated_at`），已承载 `membership_*` 多键与 `link_domain_whitelist`JSON 单键，变更流程为 `confirm=true`+ `expected_version` 乐观锁 + `version+1`+ `setting.update` 审计（`object_type=setting`、`object_id=<配置组>`）。
- **会员与权益**：`contracts/db/core-12.sql:167-186`（`entitlement`，唯一键 `(user_id,resource_id,source_type,source_id)`，`status=active` 且未过期有效）；`openapi.yaml:577`（`GET /auth/me`）与 `:2604`（`MembershipSummary`，`is_member` 由有效 `source_type=membership` 权益推导，不按等级现算）。
- **归因基线（D-032）**：`contracts/db/core-12.sql:476` 起（`attribution_visit`/`attribution_touchpoint`/`attribution_order`）；`openapi.yaml:1686`（`POST /attribution/visits`）、`:3802`（`AttributionChannel`：`pc/h5/mp/app/web`）；`visit_id`16–32 位 `[A-Za-z0-9_-]`。
- **下载/外链端点**：`openapi.yaml:458`（`GET /resources/{resource_id}/download-url`）、`:1059`（`GET /resources/{resource_id}/link-url`）；权限判定仍为「免费 → 有效权益 → 拒绝」（`openapi.yaml:468`、`:1071`）。
- **约束**：`AGENTS.md` 四（外链 `link_only` 不进微信小程序）、三（4C/4G 单机、不引入重型组件）、六（C 端平台差异只放 `platform/` 与 `common/`，`pages/` 禁止端判断）。

**结论**：广告位配置**复用 `setting` 表**单键 `ad_slots`（`type=json`），复用 `setting.manage` 权限与 `setting.update` 审计，不新增配置表/权限码/审计动作/错误码；仅为「每日频控 + 曝光归因」新增事件账本表 `ad_event`（纯 DDL）。

## 2. 方案选项与取舍

| 决策点 | 选项 | 结论 |
|---|---|---|
| 配置存储 | A. 复用 `setting.key=ad_slots`（`type=json`）；B. 新建 `ad_slot` 配置表；C. 放 `server/config` 环境变量 | **A**：已有 `version`/审计/二次确认/乐观锁机制，免新表与新 CRUD；`ad_unit_id` 需后台运行时配置，C 无法满足「后台可配置」；B 重复造配置体系与审计 |
| 后台接口与权限 | A. `GET/PATCH /settings/ad-slots`，权限沿用 `setting.manage`、审计沿用 `setting.update`（`object_id=ad_slots`）；B. 新增 `ad.manage` 权限码与 `ad.update` 审计动作 | **A**（用户明确「权限码按现有设置类权限，不新增」）：与 `/settings/membership`、`/settings/link-domain-whitelist` 同构，免 RBAC 种子迁移；B 需种子/菜单权限迁移 |
| 配置更新形态 | A. 单 JSON 键 + `PATCH` 局部合并（`slots` 按 `slot` 合并，未传位置不变）；B. 每个位置独立端点；C. 通用 key-value 设置接口 | **A**：一次请求原子更新、单版本号乐观锁；B 端点膨胀；C 放开任意键写入，风险高。全量 6 位置由 `GET` 返回默认值，便于后台渲染 |
| C 端配置接口 | A. `GET /api/ads/config` 公开、无需登录、只读；未配置/关闭返回 `{enabled:false, slots:[]}`；B. 要求登录后按会员态下发；C. 混入资源/会员接口 | **A**（用户明确「公开、无需登录」）：配置非敏感、可短缓存；会员免广告由客户端按 `/auth/me` 会员态判断、服务端以有效会员权益为准，不把身份耦合进公开配置接口 |
| 会员免广告 | A. 复用有效会员权益判定（`entitlement.source_type=membership` 且 `status=active` 未过期）；B. 新建会员等级/免广告开关；C. 按会员计划配置 | **A**（用户明确「作为会员权益判断」）：与 `/auth/me` 的 `membership.is_member` 同源，到期/退款随权益状态自然恢复，不新造等级/表；不追溯已购单篇 |
| 激励视频作用范围 | A. 仅非会员且无有效权益时，对「可访问（免费）内容」的下载/网盘链接前展示；付费内容仍走既有「免费→权益→拒绝」，广告不绕过付费；B. 看广告解锁付费内容；C. 对所有非会员（含已购）强制观看 | **A**：满足「已付费内容不强制观看」与「广告和付费两条腿」；B 破坏付费模型；C 违反合规与用户体验。广告解锁不写 `entitlement`，仅当日放行 |
| 频控与事件存储 | A. 新增 `ad_event` 事件账本（`dedup_key` 唯一键 + 按日聚合查询）；B. 事件表 + 每日计数表双表；C. 仅客户端本地存储 | **A**：一张表同时承载频控、幂等与归因；`dedup_key` 保证同一用户/设备同一资源同一位置当日激励只计 1 次；4C/4G 单机事件量可控；B 多一张表与一致性维护；C 不可审计、不可归因、易被清缓存绕过 |
| 降级策略 | A. fail-open：未配置/无填充/加载失败/超时/达到上限直接放行并记事件；B. fail-closed 阻断下载/链接流程；C. 失败重试直到成功 | **A**（用户明确「直接放行不卡流程」）：广告不是权限门，不能影响核心下载/获取链接；B/C 损害核心体验且可能被恶意利用 |
| 归因与收益 | A. `ad_event` 记 `visit_id`+ `channel`（关联 `attribution_visit`），**不记金额**；B. 在本系统记录广告收益/分成并对账；C. 复用 `attribution_visit` 存广告字段 | **A**（用户明确「收益以微信后台为准，本系统不记账」）：只做曝光/观看/放弃/降级与渠道来源关联；B 引入对账与口径负担；C 访问表是一访问一行，无法承载多次事件与频控 |
| 广告事件上报契约 | A. 本轮按任务书只出配置读写端点，事件上报端点（建议 `POST /api/ads/events`）随 C 端广告组件实现批次按契约增量补充；B. 本轮同时新增事件上报端点 | **A**：遵守本轮产出范围（配置端点 + ADR/DDL），避免未经确认扩大 C 端写接口；`ad_event`DDL 先行，事件上报字段草案见 §3.7，下一批先改契约再实现 |

## 3. 口径细则

### 3.1 广告位位置、形态与默认值

固定 6 个位置（枚举 `AdSlotPosition`；位置命名与展示位待 `AD-02` 确认，`ad_unit_id` 取值与格式待 `AD-01`）：

| `slot` | `ad_type` | 使用场景 | 默认 `daily_limit_per_user` | 默认 `min_interval_seconds` | 说明 |
|---|---|---|---|---|---|
| `reward_download` | `reward_video` | 资源下载前 | 5 | 0 | 仅非会员且无有效权益、访问免费/可访问内容时；完整观看后当日放行 |
| `reward_netdisk` | `reward_video` | 获取网盘链接前 | 5 | 0 | 同上；**注意**：按 D-016 `link_only` 不进微信小程序，若小程序端无网盘链接入口，该位置暂不触发，需在 `AD-02`/`AD-04` 确认（不改 D-016） |
| `banner_resource_list` | `banner` | 资源列表页 | 0（不限制） | 0 | 不遮挡主操作与关闭按钮；未配置不渲染 |
| `banner_resource_detail` | `banner` | 资源详情页 | 0（不限制） | 0 | 同上 |
| `interstitial_transition` | `interstitial` | 自然跳转节点（如完成下载/返回） | 2 | 300 | 可关闭、不得遮挡关闭按钮、遵守间隔与每日上限 |
| `native_resource_list` | `native` | 资源列表信息流 | 0（不限制） | 0 | 样式由平台模板控制，不诱导点击 |

- **默认关闭**：全局 `enabled=false`、各位置 `enabled=false`、`ad_unit_id=""`；`daily_limit_per_user=0` 表示不限制；所有数值均可配置（`AD-03` 确认最终默认值）。
- **生效条件**：全局 `enabled=true`**且**该位置 `enabled=true`**且** `ad_unit_id` 非空；任一不满足即视为未配置：C 端不返回该位置、客户端不渲染、流程直接放行。保存时允许 `enabled=true` 且 `ad_unit_id=""`（按未配置处理，便于先建配置后注入 ID）。
- `ad_type` 由 `slot` 固定映射推导，后台请求不可修改；管理端 `GET` 始终按枚举顺序返回 6 个位置（未配置位置填默认值），C 端仅返回生效位置。

### 3.2 后台配置与存储

- **存储**：`setting.key=ad_slots`，`type=json`，`value` 为 `{"enabled":false,"slots":[{"slot":"...","ad_type":"...","enabled":false,"ad_unit_id":"","daily_limit_per_user":0,"min_interval_seconds":0}, ...]}`；`version` 取 `setting.version`；`updated_at` 取 `setting.updated_at`。未配置行时返回默认对象（`version=1`、`updated_at=null`）。
- **接口**：`GET /adminapi/settings/ad-slots`（`getAdSlotSetting`）、`PATCH /adminapi/settings/ad-slots`（`updateAdSlotSetting`），均 `x-status: planned`、`x-permission: setting.manage`，不新增权限码。
- **更新语义**：`PATCH` 支持 `enabled`（全局总开关）与 `slots[]`（1..6 项，按 `slot` 合并，未出现位置保持不变；同请求 `slot` 不得重复；每项必须提供 `slot`/`enabled`/`ad_unit_id`/`daily_limit_per_user`/`min_interval_seconds`）。`confirm=true` 必填（否则 `422/40001` 字段 `confirm`）；`expected_version` 与当前 `setting.version` 不一致返回 `409/40902`；成功写 `setting` 并 `version+1`，写 `audit_log`（`action=setting.update`、`object_type=setting`、`object_id=ad_slots`，`before_value`/`after_value` 记录 `enabled` 与 `slots` 摘要，不记请求头/密钥）。
- **校验**：`slot` 非法 `422/40002`；`ad_unit_id` 长度 ≤64 且匹配 `^[A-Za-z0-9_-]*$`（空串允许）；`daily_limit_per_user`0..1000；`min_interval_seconds`0..86400；请求既无 `enabled` 又无 `slots` 返回 `422/40001`；字段错误统一 `data.fields`。`ad_unit_id` 是客户端渲染所需的公开标识（非密钥），管理端与 C 端均明文返回，不做掩码/只写不读（路线图 §5.7 的「敏感配置只写不读」不适用于非密钥的 `ad_unit_id`；支付/证书类密钥仍走既有 Vault/只写不读规则）。
- **后台页面（后续实现）**：本轮不改 `admin/`；后续在既有设置类页面（`setting.manage`）新增广告位配置页，展示 6 个位置、全局开关、`ad_unit_id`、每日上限、最小间隔与二次确认，菜单归属待 `AD-05` 一并确认。

### 3.3 C 端只读广告配置

- **接口**：`GET /api/ads/config`（`getAdConfig`），`security: []`、`x-auth: public`、`x-status: planned`，无需登录；只读。
- **响应**：`data = {enabled: bool, slots: AdSlot[]}`；仅返回「全局 `enabled=true` 且位置 `enabled=true` 且 `ad_unit_id` 非空」的位置，字段 `slot`/`ad_type`/`ad_unit_id`/`daily_limit_per_user`/`min_interval_seconds`。未配置、全局关闭或全部位置未生效时返回 `{"enabled":false,"slots":[]}`（空配置）。不返回后台版本号、审计信息、未启用位置或任何用户身份。
- **客户端行为**：拉取配置后本地短时缓存（建议 ≤60 秒，不持久化敏感信息）；`slots` 为空时不初始化任何广告组件；`ad_unit_id` 仅用于平台广告组件渲染，不写日志/不落库到业务表。会员态由客户端读取 `/auth/me` 的 `membership.is_member`（或已登录后的本地会员态），服务端以有效会员权益为准。

### 3.4 会员免广告与付费边界

- **会员免广告（固定权益，不做配置开关）**：登录用户存在有效会员权益（`entitlement.source_type=membership`、`status=active` 且未过期，与 `MembershipSummary` 同源判定）时，**不展示任何广告**（Banner/插屏/原生模板不渲染），激励视频位置直接放行；不新增会员等级/权益表/权益字段。会员到期、退款撤销权益后按非会员规则恢复；不追溯已购单篇。
- **已付费内容不强制观看**：用户对目标资源已有有效 `entitlement`（`source_type=order` 单篇、`membership`、`admin` 补发等）时，激励视频位置直接放行，不展示广告。
- **付费未购不被广告绕过**：无有效权益的付费资源（`access_mode=membership/single_purchase/both`）仍走既有访问判定（未登录 `401/40101`、无权益 `422/42201`/购买引导），**广告不发放内容访问权、不写 `entitlement`**；看广告不能解锁付费内容。
- **免费/可访问内容**：访问判定为免费（或已有权益）时，非会员在激励视频位置按配置观看；广告只作为客户端前置体验门，不是授权判定；服务端下载/外链接口的权限判定不变（`openapi.yaml:468`、`:1071`）。即使客户端被篡改跳过广告，也只能访问本就可访问的内容，不会越权获取付费内容。
- **广告解锁不写权益**：激励解锁是**当日**放行（以 `ad_event` 中当日 `reward_complete`+ `dedup_key` 为准），不写 `entitlement`、不影响订单/退款/会员口径；次日重新按配置与频控执行。

### 3.5 频控

- **自然日**：按 `Asia/Shanghai` 自然日（`00:00:00`–`23:59:59`）统计；跨日重置。
- **主体**：登录用户按 `user_id` 统计（若同时上报匿名 `device_id`，同时受 `device_id` 上限约束，取更严格者）；匿名按 `device_id` 统计。`device_id` 为客户端生成的 16–32 位 `[A-Za-z0-9_-]` 随机串、本地持久化，不采集硬件指纹/IP/UA。
- **激励视频**：
  - `daily_limit_per_user`：该位置每用户/设备每日 `reward_complete` 次数上限（0 不限制）；默认 5。
  - **同一资源重复进入不重复计**：同一用户/设备 + 同一 `slot`+ 同一 `resource_id`+ 同一自然日，最多 1 次 `reward_complete`；服务端写入 `dedup_key=reward_complete:<slot>:<resource_id>:<actor>:<yyyymmdd>`（唯一键 `uk_ad_event_dedup`）。重复进入/重复上报命中已有记录时：直接放行、不再展示广告、不新增计数（幂等忽略）。
  - 中途退出（`reward_abandon`，`onClose(isEnded=false)`）：不发奖、不计入 `reward_complete`，用户可重新观看；不属于加载失败，不触发降级放行。
  - 达到每日上限：不再展示广告，**直接放行**并记 `fallback`（`reason=frequency_limit`），不阻断下载/获取链接。
- **展示类（Banner/插屏/原生模板）**：按 `exposure` 次数受 `daily_limit_per_user` 约束；同一主体同一位置两次展示间隔不小于 `min_interval_seconds`（默认插屏 300s）；超过上限/间隔时不渲染该广告位（可选记 `fallback`/`frequency_limit`），不影响页面主流程。展示类不参与「同一资源重复进入不重复计」的解锁计数（该规则针对激励解锁）。
- **执行分工**：客户端用配置值 + 本地计数做预判与降级；服务端事件上报实现后以 `ad_event` 查询结果为准（`COUNT` 当日 `reward_complete`/`exposure`；唯一键保证幂等）；服务端对超限的 `reward_complete` 可拒绝计次/不发放当日放行，但仍不阻断核心流程。当前事件上报端点待下一批契约补充（见 §3.7）。

### 3.6 降级与体验

- **fail-open 直接放行**（不卡流程、不阻断下载/外链/下单/支付）：
  1. 全局关闭、位置未启用或 `ad_unit_id` 为空（未配置）；
  2. 当前端不支持广告组件（如非微信小程序端或平台无广告能力）；
  3. 广告加载失败/无填充/超时（客户端加载超时建议 3–5 秒）；
  4. 达到每日上限或最小间隔限制；
  5. 目标内容不可用（未发布/已下线/合规拦截/链接失效/版权下架）。
- **降级动作**：直接继续原流程，并异步上报 `load_fail` 或 `fallback` 事件（`reason`：`not_configured`/`no_fill`/`load_fail`/`timeout`/`frequency_limit`/`already_unlocked` 等，脱敏），用于运营观察；不做无限重试、不弹阻断式提示、不要求用户等待。
- **激励视频发奖**：仅 `onClose(isEnded=true)` 视为完整观看并上报 `reward_complete` 后放行；`isEnded=false` 不发奖（用户主动放弃，可重试或退出）；加载失败/无填充按 fail-open 放行。
- **关闭与遮挡**：Banner/插屏/原生模板始终可关闭，关闭按钮可见且不被遮挡；不自动弹出遮挡主操作；不诱导点击（无伪装按钮/箭头/虚假文案）。

### 3.7 归因与事件

- **事件表 `ad_event`**（`contracts/db/core-12.sql:553` 起、迁移 `20261218_0027_create_ad_event.sql`）：
  - 字段：`event_id`、`dedup_key`（可空唯一，幂等/去重）、`slot`、`ad_type`、`event_type`（`exposure`/`reward_complete`/`reward_abandon`/`load_fail`/`fallback`）、`visit_id`（D-032 16–32 位 `[A-Za-z0-9_-]`，逻辑关联 `attribution_visit.visit_id`，不建外键）、`channel`（`pc/h5/mp/app/web`，同 `AttributionChannel`）、`user_id`（可空）、`device_id`（匿名随机串）、`resource_id`（0 表示不绑定资源）、`reason`、`occurred_at`、`created_at`。
  - 索引覆盖 `(slot,event_type,occurred_at)`、`(user_id,occurred_at)`、`(device_id,occurred_at)`、`(resource_id,slot,occurred_at)`、`visit_id`、`(channel,occurred_at)`。
  - **不记收益**：无金额/分成/结算字段，收益与对账以微信后台为准；本系统只提供曝光/观看/放弃/降级事件与渠道来源关联。
  - **隐私**：不存 IP、UA、设备指纹、手机号、openid/unionid、地理位置；`device_id` 为客户端随机标识；`visit_id` 复用 D-032 匿名访问标识；日志不打印原始请求体。
- **归因口径**：事件携带 `visit_id` 与 `channel`；报表/分析按 `ad_event.visit_id = attribution_visit.visit_id` 关联 `channel`/`source_type`/`source`/UTM 等来源快照，形成「渠道 × 来源 × 广告位 × 事件类型」的曝光/观看/降级视图；`visit_id` 缺失或非法时事件仍可记录（`visit_id=""`），归入未归因单列，不伪造来源。复用 D-032 渠道与来源口径，不新建第二套渠道编码。
- **事件上报端点（后续契约增量）**：本轮按任务书仅新增配置读写端点；C 端广告组件实现批次先递增 `openapi.yaml` 再新增 `POST /api/ads/events`（草案：公开/可选 JWT，请求含 `visit_id`、`channel`、`slot`、`event_type`、`resource_id?`、`device_id?`、`reason?`；服务端校验枚举/格式、生成 `dedup_key`、写 `ad_event`，`429/42901` 限流；错误码按需复用 `40001`/`40002`/`42215` 或新增），并在下载/外链流程接入客户端广告组件与降级逻辑。后台广告事件报表后续在既有报表菜单下复用 `report.view` 增加（不新增权限码，具体口径待 `AD-05`）。

### 3.8 合规红线

- 不诱导点击（无伪装按钮、误导文案、箭头、自动跳转）；广告由微信流量主平台控制，客户端只按平台组件规范渲染。
- 不遮挡关闭按钮；Banner/插屏/原生模板可关闭；插屏仅在自然跳转节点展示。
- 已付费内容不强制观看；会员不展示广告；激励视频仅对非会员的可访问免费内容、且由用户主动触发。
- 违规/下架/合规拦截/链接失效内容不展示广告：发布状态非 `published`、D-027 合规拦截/下架、D-030 网盘失效待处理、版权投诉下架等场景直接不渲染广告位。
- 外链资源按 D-016 不进入微信小程序（`storage_kind=link_only` 被接口过滤）；`reward_netdisk` 在小程序端的触发前提需与 `AD-02`/`AD-04` 对齐，不修改 D-016 口径。

### 3.9 明确不做

- 不记录广告收益、不做广告分成/结算/对账（以微信后台为准）。
- 不新增会员等级/免广告独立权益表，不修改 `entitlement`/`order`/`resource`/`user` 核心表结构。
- 不新建广告位配置表、不新增权限码/审计动作/错误码。
- 不引入第三方广告 SDK、不在应用机做广告素材审核/转码；广告内容由微信流量主平台控制。
- 不改 `server/app`、`admin/`、`ZWXC-Star/`、`web/`；本轮不实现后台页面、C 端组件与事件上报。

## 4. 落地与边界

**本次改动**

| 文件 | 改动 |
|---|---|
| `contracts/admin.yaml` | 版本 `1.7.0-stage3 → 1.8.0-stage3`；新增 `GET/PATCH /settings/ad-slots`（`:4639` 起，1 path / 2 op，均 `planned`，权限 `setting.manage`）；新增 `AdSlotPosition`/`AdSlotType`/`AdSlotConfig`/`AdSlotConfigUpdate`/`AdSlotSetting`/`AdSlotSettingUpdateRequest`/`AdSlotSettingResponse`（`:13909` 起）；`Setting`tag 描述补充；计数 **116 path / 151 op（132 implemented / 19 planned）** |
| `openapi.yaml` | 版本 `1.11.0-stage3 → 1.12.0-stage3`；新增 `GET /ads/config`（`:1768` 起，1 path / 1 op，`planned`，公开只读）；新增 `AdSlotPosition`/`AdSlotType`/`AdSlot`/`AdConfigData`/`AdConfigResponse`（`:3996` 起）与 `Ad`tag；计数 **35 path / 37 op（34 implemented / 3 planned）** |
| `contracts/db/core-12.sql` | 第 20 节（`:553` 起）新增 `ad_event` 表；头部变更说明补 D-034；不改既有表 |
| `server/database/migrations/20261218_0027_create_ad_event.sql` | 纯 DDL 幂等迁移（`CREATE TABLE IF NOT EXISTS`+ `INSERT IGNORE schema_migrations`），无 `DROP/TRUNCATE/DELETE`、无 `app_id/tenant_id`、无 DML 种子 |
| `contracts/README.md` | 契约版本/计数/变更说明同步 |
| `docs/02-进度&过程管理文档/决策台账.md` | 续号 D-034 行与详情 |
| `docs/02-进度&过程管理文档/待决事项.md` | 新增 §31 `AD-01`~`AD-05` |
| `docs/02-进度&过程管理文档/ADR-D-034-小程序流量主广告位配置.md` | 本 ADR |

**未包含 / 后续实现批次**

1. 后端：`SettingService` 增 `getAdSlotSetting`/`updateAdSlotSetting`（单键 `ad_slots`、默认值、乐观锁、审计），`Setting` 控制器与 `server/route/app.php` 路由；可选 `server/config/ads.php` 仅放位置目录/默认数值（不放 `ad_unit_id`）；`GET /api/ads/config` 控制器与服务；`ad_event` 事件上报端点与写库（下一批契约先改）。
2. 后台 `admin/`：广告位配置页（6 个位置、全局开关、二次确认、`expected_version`、`setting.manage`），菜单归属待 `AD-05`。
3. C 端 `ZWXC-Star/`：`platform/` 与 `common/` 封装广告组件（激励视频/Banner/插屏/原生模板）、配置拉取与缓存、会员免广告判断、本地频控预判、fail-open 降级、事件上报与 `visit_id`/`channel` 透传；`pages/` 不写端判断。
4. 报表：后续在既有报表菜单下复用 `report.view` 增广告曝光/观看/降级与渠道关联视图，不记收益。
5. 测试与构建本轮未跑；未执行 DB 迁移；`server/database/migrations/README.md` 0027 条目待补。

**回退**：`git revert` 本分支提交；`ad_event` 为新增表，保留不影响旧代码；契约版本退回 `1.7.0-stage3`/ `1.11.0-stage3`；未改业务代码。

**验证（本轮实际执行）**：PyYAML 解析 `contracts/admin.yaml` 与 `openapi.yaml` 通过、`$ref` 无悬空、operation/path 计数核对为 116/151（132 implemented / 19 planned）与 35/37（34 implemented / 3 planned）、`core-12.sql` 第 20 节与迁移 0027 字段/索引一致、迁移无 `DROP/TRUNCATE/DELETE`；未跑 DB 迁移、lint CLI、构建与运行态测试。

**待决**：`AD-01`~`AD-05` 见 `docs/02-进度&过程管理文档/待决事项.md`§31。

---

## 契约补充（2026-12-18）

> 仅追加增量记录，不改写上文 §1~§4 与既有决策；本轮只改 `contracts/admin.yaml`、`openapi.yaml`、`contracts/README.md`、`待决事项.md`、`决策台账.md` 与本 ADR，不写实现代码、不改 DDL/迁移/`server/`/`admin/`/`ZWXC-Star/`。
> 版本：`contracts/admin.yaml` `1.9.0-stage3 → 1.10.0-stage3`（新增 3 path / 3 op，均 `planned`）；`openapi.yaml` `1.13.0-stage3 → 1.14.0-stage3`（新增 1 path / 1 op，`planned`）。计数：管理端 **127 path / 164 op（132 implemented / 32 planned）**，C 端 **45 path / 52 op（34 implemented / 18 planned）**。

### 补充一：C 端 `POST /api/ads/events`（`openapi.yaml:1820` 起）

- **缺口与定位**：D-034 原按范围只出配置端点，事件上报留待后续；本轮按已验证的 `ad_event` 表补齐契约（不写实现），字段与 `GET /ads/config` 同源、与 `ad_event` 列对齐。
- **请求字段**（`AdEventReportRequest`，`openapi.yaml:4664` 起）：必填 `slot`（复用 `AdSlotPosition`，6 个固定位置）、`event_type`（`AdEventType`：`exposure` 曝光、`click` 点击、`reward_complete` 激励完整观看、`reward_abandon` 激励放弃、`load_fail` 加载失败/无填充、`fallback` 降级放行）、`channel`（复用 `AttributionChannel`：`pc/h5/mp/app/web`）；可选 `visit_id`（D-032 匿名访问标识，缺失/非法归一化为空串、不报 `42215`，沿用 §3.7 fail-open 不丢频控事件）、`device_id`（匿名 16–32 位 `[A-Za-z0-9_-]`；未登录必填）、`resource_id`（默认 `0`，列表 Banner/原生模板不绑定资源）、`reason`（`AdEventReason`，仅 `load_fail`/`fallback` 生效）、`client_event_id`（16–32 位 `[A-Za-z0-9_-]`，可选幂等键）。`ad_type` 由 `slot` 固定映射推导，请求不传；`occurred_at` 取服务端接收时间（`Asia/Shanghai`）。
- **与 `GET /ads/config` 的字段对应**：
  - `slot`↔ `slots[].slot`（同 `AdSlotPosition` 枚举）；`ad_type`↔ `slots[].ad_type`（服务端由 `slot` 推导，响应返回）；`enabled`/`ad_unit_id` 仅用于客户端渲染，不进事件请求也不落 `ad_event`。
  - `daily_limit_per_user`↔ 服务端按 `(actor, slot, 计数事件, 自然日 Asia/Shanghai)` 统计 `ad_event` 条数：激励类位置（`reward_video`）计 `reward_complete`，展示类位置（`banner`/`interstitial`/`native`）计 `exposure`；`0` 表示不限制。
  - `min_interval_seconds`↔ 展示类位置同一主体+位置最近一条 `exposure.occurred_at`（客户端预判，服务端按此口径校验）。
  - 计数主体：登录用户 `user_id`；匿名 `device_id`；登录用户同时上报 `device_id` 时两者均落库并取更严格上限（同受日上限约束）。
- **事件类型与位置兼容**：`exposure`/`click`/`load_fail`/`fallback` 全部位置可用；`reward_complete`/`reward_abandon` 仅激励类位置（`reward_download`/`reward_netdisk`）；`click` 仅展示类位置（`banner_*`/`interstitial_*`/`native_*`）；不兼容 `422/40002`（字段 `event_type`）。`click` 复用既有 `ad_event.event_type VARCHAR(24)` 列，不改 DDL（DDL 注释同步列入 AD-06，后续迁移批次处理，本轮不动 `contracts/db/core-12.sql` 与迁移 0027）。
- **幂等策略**（写入 `uk_ad_event_dedup`）：
  - `reward_complete`：服务端生成确定性 `dedup_key=reward_complete:<slot>:<resource_id>:<actor>:<yyyymmdd>`（`actor`：登录 `u<user_id>`、匿名 `d<device_id>`；日期按 `Asia/Shanghai` 自然日）；同一主体+位置+资源+自然日最多计 1 次，重复上报返回 `200`、`deduplicated=true`、`counted=false` 与既有 `event_id`，不新增行、不新增计数。
  - 其他事件：客户端可传 `client_event_id`，服务端生成 `dedup_key=client:<event_type>:<actor>:<client_event_id>` 去重；重复返回既有 `event_id`+ `deduplicated=true`；未传则 `dedup_key=NULL`（至少一次语义，建议曝光/点击/降级事件始终携带）。
- **频控判定与响应**（`AdEventReportData`，`openapi.yaml:4702` 起）：计数事件（激励类 `reward_complete`、展示类 `exposure`）达到 `daily_limit_per_user` 时不写本次事件行，返回 `200`、`event_id=0`、`counted=false`、`limit_exceeded=true` 与当前 `daily_count`，客户端 fail-open 直接放行（可另报 `fallback`/`reason=frequency_limit`）；其余事件仅记录（`counted=false`/`limit_exceeded=false`）。上报失败/限流不阻断下载/外链/下单流程。
- **限流口径**：登录 `user_id` 或匿名 `device_id` 每 60 秒最多 60 次；无主体标识按来源 IP 每 60 秒最多 120 次（仅内存/Redis 计数、不落库、不做硬件指纹）；超限 `429/42901`（可附 `Retry-After`）。阈值/窗口记 AD-06 待确认。
- **错误码（不新增）**：`400/40001`（JSON/必填缺失）、`401/40101`/`401/40102`（可选 JWT 无效/过期，不落库）、`422/40001`（字段值域/格式，`data.fields`）、`422/40002`（`slot`/`event_type`/`channel`/`reason` 非法或事件与位置不兼容）、`429/42901`（限流）、`500/50000`（内部错误）。`visit_id` 非法不报 `42215`（按 §3.7 归一化空串）。
- **隐私与归因**：不存 IP/UA/设备指纹/手机号/openid/unionid/地理位置；不记收益金额；`visit_id`+`channel` 落 `ad_event`，归因报表按 `visit_id=attribution_visit.visit_id` 关联来源快照；日志不打印原始请求体。

### 补充二：管理端广告事件查询与报表（`contracts/admin.yaml:5222` 起）

- **新增端点（3 path / 3 op，均 `x-status: planned`；`Ad`tag `contracts/admin.yaml:321`；schema `contracts/admin.yaml:17185` 起）**：
  1. `GET /reports/ads/summary`（`adReportSummary`，`contracts/admin.yaml:5222`）：广告事件报表汇总；
  2. `GET /reports/ads/events`（`adEventList`，`contracts/admin.yaml:5333`）：广告事件明细分页查询；
  3. `GET /reports/ads/events/export`（`adEventExport`，`contracts/admin.yaml:5446`）：广告事件 CSV 导出（`x-protocol: csv`，非 Envelope 例外）。
- **权限与审计**：统一 `x-permission: report.view`（沿用既有报表权限，不新增权限码）；导出写既有审计动作 `report.export`（`object_type=report`、`object_id=ads_events`），不新增审计动作/对象类型；只读查询不写审计；不新增错误码（沿用 `40001`/`40002`/`40101`/`40301`/`42901`/`50000`）。不记广告收益金额（以微信后台为准）。
- **时间范围**：`date_from`/`date_to` 为 `YYYY-MM-DD`（`Asia/Shanghai` 自然日，含起止；按 `ad_event.occurred_at` 归属），默认最近 30 天、最大跨度 366 天；倒置或超限 `422/40001`；`trend` 按 `granularity`（`day/week/month`，默认 `day`）。
- **汇总聚合维度**（`AdReportSummary`，`contracts/admin.yaml:17308`）：`totals`（按 6 类事件计数 + `visit_count` 非空 `visit_id` 去重 + `unattributed_count` 未归因数）、`by_slot`（`slot × ad_type × event_type`）、`by_channel`（`channel × event_type`）、`by_source`（`source_type × source × event_type`，按 `visit_id` 关联 `attribution_visit`，仅已归因事件，不伪造来源）、`trend`（`period × event_type`）。筛选 `date_from`/`date_to`、`slot`/`ad_type`/`event_type`/`channel`、`resource_id`/`user_id`、`source_type`/`source` 同时作用于汇总与各拆分；枚举非法 `422/40002`。
- **查询分页与脱敏**（`AdEventItem`，`contracts/admin.yaml:17364`）：`page`/`page_size`（默认 20，最大 100）；`sort` 白名单 `occurred_at`/`event_id`（默认 `occurred_at:desc, event_id:desc`），非法 `422/40001`；筛选含 `visit_id`、`source_type`/`source`；返回 `device_id_masked`（保留前 4 后 4，不返回完整 `device_id`）、`attributed` 与来源快照；不返回 `dedup_key`、IP/UA、原始请求体或用户敏感身份信息。
- **导出规则**：筛选与列表一致；固定按 `occurred_at:asc, event_id:asc` 排序、不分页；单次导出行数上限默认 50000（超出 `422/40001`）；响应为 UTF-8 CSV（`Content-Disposition: attachment; filename="ad_events_<date_from>_<date_to>.csv"`，错误仍为 Envelope JSON）；导出列固定 `occurred_at,event_id,slot,ad_type,event_type,channel,visit_id,resource_id,user_id,device_id_masked,reason,source_type,source`；只读查询，不写 `ad_event`。

### 待决与验证

- 新增待决 `AD-06`（事件上报：`click` 事件与 DDL 注释同步、`client_event_id` 幂等/至少一次策略、限流阈值 60 次/60 秒 与 120 次/60 秒、`visit_id` 非法归一化空串、匿名 `device_id` 格式与事件保留期建议 90 天）与 `AD-07`（管理端广告报表：权限沿用 `report.view`、时间范围默认 30 天/最大 366 天、聚合维度、`visit_count`/点击率派生口径、`device_id_masked` 掩码规则、导出上限 50000 与审计复用 `report.export`、事件保留期）见 `docs/02-进度&过程管理文档/待决事项.md`§33；`AD-05`（广告事件上报与后台观察口径）推荐值已按本节写入契约，待用户确认后关闭或调整。
- **验证**：YAML 解析通过、`$ref` 无悬空、operation/path 计数核对为 admin **127/164（132 implemented / 32 planned）** 与 openapi **45/52（34 implemented / 18 planned）**、新增 operationId 无重复；`ad_event`DDL 与迁移未改（`event_type=click` 复用既有 `VARCHAR(24)` 列）；未写业务代码、未跑 DB 迁移/lint CLI/构建。
- **回退**：`git revert` 本分支提交；契约版本退回 `1.9.0-stage3`/ `1.13.0-stage3`；未改实现与 DDL。
