# ADR D-032 · 流量来源归因（2026-12-18）

> **基线**：以 `git rev-parse origin/main` 为准（历史记录，原基线 SHA 与工作分支已清理）
> **编号说明**：基线台账最大编号为 D-030（未见 D-031）；按任务书「续号 D-031 之后的下一个可用编号」取 **D-032**，D-031 预留，合入前如并行任务占用/释放由运维统一校号。
> **关联契约**：`contracts/admin.yaml` `1.5.0-stage3 → 1.6.0-stage3`（3 个新 operation 均 `planned`）；`openapi.yaml` `1.10.0-stage3 → 1.11.0-stage3`（2 个新 operation 均 `planned`，`OrderCreateRequest` 增可选 `visit_id`，错误码新增 `42215`）
> **DDL**：`contracts/db/core-12.sql` 第 19 节（`:476` 起）；迁移 `server/database/migrations/20261218_0026_create_attribution_tables.sql`
> **边界**：只改 `docs/`、`contracts/`、`server/database/migrations/` 纯 DDL；不改 `server/app`、`admin/`、`ZWXC-Star/`、`web/`，不写业务代码，不跑构建，不 push。

## 1. 背景与目标

**用户已确认口径（照此设计，不扩展成多触点模型）**
- 渠道：`pc`/ `h5`/ `mp`/ `app`/ `web`。
- 来源：UTM 的 `utm_source`/`utm_medium`/`utm_campaign`+ referrer 分类（百度、必应、豆包、DeepSeek、千问、微信、其他、直接）。
- 触点：仅**首访来源**与**末访来源**；**注册归首访，下单归末访**。
- 采集：匿名 `visit_id`；登录后绑定 `user_id`；下单请求带 `visit_id`；小程序用 `scene`、WEB 用 referrer。
- 报表：渠道 × 来源 × 时间去重访问、注册、下单、金额，可下钻订单。
- 隐私：只存归因字段，IP 脱敏，UTM 参数白名单，不存个人信息。

**现状证据（历史基线）**
- 订单与会员：`contracts/db/core-12.sql:126-141`（`order`，显式 `biz_type=resource|vip`，`amount decimal(10,2)`，无归因列）、`:111-123`（`vip_plan`）、`:161-179`（`entitlement`）；C 端创建订单 `openapi.yaml:657` 起（`OrderCreateRequest` 仅 `biz_type`/`biz_id`，`:2758`）；管理端订单列表/详情 `contracts/admin.yaml:2613` 起。
- 用户与登录：`contracts/db/core-12.sql:19-44`（`user`/`user_auth`）；C 端微信登录 `openapi.yaml:533`、`/auth/me` `:571`；管理端权限 `contracts/admin.yaml:7473`（`PermissionCode`，共 29 码）、错误码表 `:187` 起。
- 报表基线：管理端 `/reports/overview` `contracts/admin.yaml:4436`、`/reports/trends` `:4479`、`/reports/export` `:4540`、`/reports/daily`；统一分页/时间/金额口径见 `contracts/admin.yaml`「统一响应」段。
- 渠道枚举现状：C 端 `ChannelParam` 仅 `app/h5/web/mp`（D-026，无 `pc`）；`ClientPlatform` 为 `mp-weixin/h5/ios/android/harmony`（无 `web`/`pc`）；管理端 `PublishChannel` 为 `h5/mp-weixin/app/web`。归因渠道独立定义 `AttributionChannel`，不复用/不改动既有 `ChannelParam` 与 `PublishChannel`，避免影响 D-026/D-028 语义。
- 任务/合规边界：`AGENTS.md` 三（4C/4G 单机、无 Docker/K8s、不引入重型监控）、五（契约优先、统一响应、整数分）、`docs/02-进度&过程管理文档/决策台账.md`（D-016 基线、D-022 取消审核、D-028 WEB 出口、D-030 结果表范式）。

## 2. 方案选项与取舍

| 决策点 | 选项 | 结论 |
|---|---|---|
| 存储结构 | A. 独立归因三表 `attribution_visit`（匿名访问）+ `attribution_touchpoint`（用户首/末触点）+ `attribution_order`（订单归因快照）；B. 在 `order`/`user` 加列；C. 只存访问明细实时聚合 | **A**：不污染核心 `order`/`user` 表；订单归因快照不可变、可下钻、可追溯；与 D-027/D-028/D-030 独立状态表同构；代价多 3 张表与 1 次订单创建事务内写入 |
| 触点模型 | A. 仅首访/末访两条触点（单触点归因）；B. 全链路多触点/权重分摊；C. 仅末访 | **A**（用户明确「不要自行扩展成多触点模型」）：`attribution_touchpoint` 唯一键 `(user_id,touch_type)`，每用户仅 `first`/`last` 各一条；注册归首访、下单归末访 |
| 来源优先级 | A. `utm_source`（白名单）→ 小程序 `scene`→ `referrer_host` 分类 → `direct`；B. referrer 优先于 UTM；C. 只存原始参数报表再解析 | **A**：显式投放参数优先；无 UTM 时按 referrer/scene 分类；都没有兜底 `direct`；原始 referrer/UTM 参数不原样入库 |
| 未知来源兜底 | A. 无 referrer/UTM → `direct`，有 referrer 未识别 → `other`，非法/超长 UTM 丢弃后按下一优先级；B. 全部归 `other`；C. 拒绝上报 | **A**：区分「直接访问」与「未识别来源」，不因脏参数阻断上报/下单 |
| 跨端传递 | A. 每端各自生成 `visit_id`，通过 URL 查询/小程序 `scene`/深链携带 `carried_visit_id`，登录绑定同时绑定当前与 carried visit；B. 全端共用同一 `visit_id` 并覆盖 channel；C. 不跨端传递 | **A**：保持每端访问渠道独立可统计，同时跨端首访/末访可按时间归并；不引入多触点链；`carried_visit_id` 仅参考、已绑定其他用户则忽略 |
| 订单关系 | A. 独立 `attribution_order` 快照表（`order_id` 主键，`attribution_status=attributed/unattributed`），金额/状态仍以 `order` 为准；B. 改 `order` 加归因列；C. 订单不落归因，报表实时 join 用户当前末访 | **A**：订单创建时快照末访来源，后续末访变化不影响历史订单；不改核心表；无有效 visit/末访时记 `unattributed` 并在汇总单独返回，不伪造来源 |
| 权限码 | A. 沿用 `report.view`；B. 新增 `attribution.view`/`attribution.export` | **A**：归因报表是既有报表模块的只读下钻，同一受众与数据范围；不新增权限码可避免 RBAC 种子/菜单权限迁移；下钻含 `user_id`/订单金额，如后续要求更细粒度再评审新增（AT-05） |
| 采集端点 | A. 独立 `POST /attribution/visits`（匿名）+ `POST /attribution/bind`（登录）+ 下单请求带 `visit_id`；B. 所有读接口隐式采集；C. 仅客户端本地统计 | **A**：显式、可限流、可校验、可幂等；读接口不隐式写库，避免放大写压力与副作用；`visit_id` 仅归因用途 |

## 3. 口径细则

### 3.1 渠道 `channel`

- 枚举固定为 `pc`（PC 浏览器/桌面端）、`h5`（移动 H5）、`mp`（微信小程序）、`app`（原生 App：iOS/Android/鸿蒙）、`web`（WEB SEO/GEO 独立出口，D-028）。
- 由客户端按端上报（`platform/env.ts` 统一产出），服务端只校验枚举，非法返回 `422/40002`；不从 UA 猜测，不因缺失而默认。
- 渠道在 `attribution_visit` 首次上报时确定；同一 `visit_id` 重复上报不改变首次来源快照与渠道。
- 既有 D-026 `channel` 查询参数（`app/h5/web/mp`）与 `PublishChannel` 保持不变；`pc` 仅用于归因渠道，不复用于内容可见性过滤。

### 3.2 来源 `source` 与未知兜底

- **UTM 白名单**：仅接收 `utm_source`（≤64）、`utm_medium`（≤64）、`utm_campaign`（≤128）三个键；其余 `utm_*`（如 `utm_content`/`utm_term`/`utm_id`）一律忽略、不落库。值统一 trim、转小写、仅保留 `[a-z0-9._-]`，超长截断；归一化后为空或全非法则视为未提供（丢弃，不报错）。
- **来源类型 `source_type`**：`utm`/ `referrer`/ `scene`/ `direct`。
- **优先级与归一化**：
  1. 归一化后 `utm_source` 非空 → `source_type=utm`，`source=utm_source`；`utm_medium`/`utm_campaign` 原样快照（白名单内归一化值）。
  2. 否则小程序 `scene` 可解析为已知来源 token（或已知前缀，清单待 AT-01）→ `source_type=scene`，`source` 为对应分类；`scene` 非空但无法识别 → `source_type=scene`，`source=other`。
  3. 否则 `referrer_host`（或服务端从 `Referer` 头解析的 host，仅 hostname）命中分类规则 → `source_type=referrer`，`source` 为分类枚举；host 非空但未命中 → `source=other`。
  4. 以上都没有 → `source_type=direct`，`source=direct`。
- **referrer 分类枚举**：`baidu`（百度）、`bing`（必应）、`doubao`（豆包）、`deepseek`（DeepSeek）、`qwen`（千问）、`wechat`（微信，含 `mp.weixin.qq.com` 等）、`other`（其他/未识别）、`direct`（直接访问，无 referrer）。域名映射清单与子域规则待 AT-01（默认按可配置映射表，仅存分类，不存 host/URL）。
- **落库字段**：`attribution_visit`/`attribution_touchpoint`/`attribution_order` 均存 `source_type`、`source`、`utm_source`、`utm_medium`、`utm_campaign`、`referrer_source`（分类，未命中为 `direct` 或 `other`，有 UTM 时仍记录可识别的 referrer 分类，缺省 `direct`）；**不存**原始 referrer URL/host、`utm_content`/`utm_term`、页面路径、查询串。

### 3.3 采集与 `visit_id` 生命周期

- **`visit_id` 格式**：16–32 位 `[A-Za-z0-9_-]`；推荐 32 位小写十六进制 UUID（去掉连字符），以兼容微信小程序 `scene`32 字符上限。客户端生成、本地持久化（H5/WEB 第一方存储、小程序本地存储、App 本地存储）；禁止包含 `user_id`/手机号/openid/unionid 等任何身份信息。
- **上报**：`POST /api/attribution/visits`（公开、IP 限流）。按 `visit_id` 幂等 upsert `attribution_visit`：
  - 首次上报：写入渠道、来源快照、`first_seen_at`、`last_seen_at`、脱敏 IP；
  - 重复上报：仅更新 `last_seen_at`、脱敏 IP（以及缺失的 `carried_visit_id` 若原先为空），不覆盖首次来源快照与渠道；
  - `carried_visit_id` 可选：记录跨端传入的来源 visit_id（仅作绑定参考），未知或已绑定其他用户时静默忽略。
- **登录绑定**：`POST /api/attribution/bind`（JWT）。将当前 `visit_id`（及可选 `carried_visit_id`）写入 `attribution_visit.user_id`/`bound_at`：
  - 同一用户重复绑定幂等；`visit_id` 已绑定其他用户返回 `409/40902`，不转移绑定；
  - 不存在的 `visit_id` 返回 `404/40401`；格式非法返回 `422/42215`；
  - 绑定成功后按 3.4 维护首/末触点。
- **下单携带**：`POST /api/orders` 请求体可选 `visit_id`。有效且属于当前用户或未绑定的 visit 记为当前末访（必要时同时绑定该 visit）并快照到 `attribution_order`；格式非法 `422/42215`；合法但不存在/已绑定其他用户时忽略并回退当前用户末访触点；仍无末访则 `attribution_order.attribution_status=unattributed`（不阻断下单）。
- **清理/TTL**：匿名 visit 保留期与客户端本地 `visit_id` 有效期待 AT-02；首版不自动清理、不自动轮换；过期/清理后旧 `visit_id` 下单按「未知 visit」回退处理。

### 3.4 首访 / 末访触点规则

- 每用户仅两条触点（`attribution_touchpoint` 唯一键 `(user_id,touch_type)`），不记录中间触点、不做多触点分摊。
- **首访 `first`（注册归因）**：
  - 在用户首次绑定（含注册时的首次登录绑定）时，从可绑定的 visit（当前 `visit_id` 与有效 `carried_visit_id`）中取 `first_seen_at` 最早的一条，写入 `first` 触点（快照渠道/来源/UTM/scene/`occurred_at=first_seen_at`）；
  - 写入后**永不覆盖**；后续任何端/任何 visit 绑定都不改变首访；
  - 注册指标按 `user.created_at` 与 `first` 触点归属；无首访触点的历史用户/从未上报访问的注册不计入归因报表（不伪造来源）。
- **末访 `last`（下单归因）**：
  - 每次绑定/上报（已登录场景）或下单携带有效 visit 时，比较 visit 的 `last_seen_at` 与当前 `last.occurred_at`，仅当更新时 upsert `last` 触点（快照来源与 `occurred_at=last_seen_at`）；
  - 下单时：优先使用请求 `visit_id` 对应 visit（若有效且可绑定/属于本人）更新末访并快照；否则使用用户当前 `last` 触点；都没有则 `unattributed`；
  - 订单归因写入 `attribution_order`（`order_id` 主键、来源快照、`visit_id`、`touch_id`、`order_created_at`、`attributed_at`），与订单创建同事务；快照后续不随末访变化而变。
- **跨端**：首访取跨端绑定 visit 中最早 `first_seen_at`，末访取最新 `last_seen_at`；同一用户多端访问不新建第二条 `first`/`last`。

### 3.5 跨端 `visit_id` 传递

- 每端各自生成并持久化 `visit_id`，**不共用同一 visit 行**（保证渠道独立统计）。
- 传递载体：
  - H5 / WEB：落地 URL 查询参数 `visit_id`（或分享链接参数），客户端读取后作为 `carried_visit_id` 上报；
  - 小程序：`scene` 参数（32 字符上限）承载来源 visit_id 时，客户端解析为 `carried_visit_id`（若 scene 为业务 token 则作为 `scene` 来源分类输入，不当作 visit_id）；
  - App：深链/启动参数中的 `visit_id` 解析为 `carried_visit_id`；
  - 传递值必须符合 `visit_id` 格式；不合法的直接丢弃，不上报错误、不阻断页面。
- 登录绑定当前端 `visit_id` 时，若 `carried_visit_id` 存在且未绑定其他用户，服务端一并绑定并按时间参与首/末触点计算；若 carried visit 已绑定其他用户则静默忽略（不泄露、不合并用户）；账号合并仍只走 `unionid`（D-015/D-016）。
- 不新增 `parent_visit_id` 链/多级触点表；`carried_visit_id` 仅保留一层来源参考。

### 3.6 与现有订单/会员/权益的关系

- `order` 表结构不改；`attribution_order` 与 `order`1:1（`order_id` 主键，逻辑引用不建外键）。订单金额/状态/支付时间以 `order`/`payment_record` 为准，报表实时联表取当前值；`attribution_order` 只存归因维度与 `order_created_at` 快照。
- `biz_type=resource` 与 `biz_type=vip` 同一归因口径：会员订单同样按末访归因；会员开通/权益发放（`entitlement`）不另建归因表、不改变权益判定；`membership_unlocks_all` 不受影响。
- 退款/关单不删除 `attribution_order`；报表默认 `amount_cents` 为已支付订单金额（`paid/fulfilled/refunding/refunded`），是否扣减退款净额待 AT-03；`unattributed` 订单不计入渠道/来源指标，在汇总单独返回 `unattributed_orders`/`unattributed_amount_cents`。
- 注册归因依赖 `user.created_at` 与 `first` 触点；会员激活指标不纳入首版归因报表（仅访问/注册/下单/金额四类）。

### 3.7 报表口径

- 时区 `Asia/Shanghai` 自然日；`date_from`/`date_to` 闭区间，默认最近 30 天，最大跨度 366 天，倒置/越界 `422/40001`；分组粒度 `day`/`week`/`month`（复用 `ReportGranularity`，周/月起始日按自然周/月）。
- 指标：
  - `visits`：`attribution_visit` 按 `visit_id` 去重，按 `first_seen_at` 归属时间与渠道/来源（每条 visit 仅一个来源快照，不重复计数）；
  - `registrations`：`user` 按 `user_id` 去重，`user.created_at` 在范围内且存在 `first` 触点，按首访触点渠道/来源归属；
  - `orders`：`attribution_order.attribution_status=attributed` 且 `order_created_at` 在范围内的订单数；
  - `paid_orders`：上述订单中 `order.status in (paid, fulfilled, refunding, refunded)` 的数量；
  - `amount_cents`：上述已支付订单 `order.amount` 换算整数分求和（不做退款净额扣减，口径待 AT-03）。
- 分组维度：`period × channel × source_type × source × utm_source × utm_medium × utm_campaign`；`source_type` 仅 `utm/referrer/scene/direct`；每条 visit/注册/订单只归属一个分组，分组求和无重复。
- 下钻：`attribution_order` 关联 `order` 返回订单摘要与末访来源快照；支持按订单/用户/业务类型/订单状态/渠道/来源/UTM/日期筛选；默认仅 `attributed`，可显式查 `unattributed`；不返回昵称/手机号/openid/unionid/IP/UA/原始 referrer URL。
- 权限：全部沿用 `report.view`；数据范围为全局报表（同既有 `/reports/*`）；不新增审计动作（只读）。

### 3.8 隐私边界

- **只存归因字段**：渠道、来源类型、归一化来源、UTM 白名单三字段、referrer 分类、scene 脱敏 token、`carried_visit_id`、脱敏 IP、`visit_id`、`user_id`（绑定后）、时间戳与订单归因快照。
- **IP 脱敏**：IPv4 掩码最后一段为 `0`（`/24`），IPv6 保留 `/64` 前缀，其余置零；不存完整 IP、不存原始请求头。
- **不存个人信息**：不存 UA、完整 referrer URL、页面路径/查询串、设备指纹、手机号、昵称、openid、unionid、地理位置；`referrer_host` 仅用于服务端分类，不落库；`scene` 仅存 `[A-Za-z0-9_-]` 白名单 token（≤64），业务明文不落库。
- **接口不回传**：上报/绑定响应仅返回归一化归因字段与首末触点快照；管理端报表不返回原始 IP/UA/referrer URL/身份标识。
- **限流与防滥用**：匿名上报按 IP 限流（复用 `RateLimitService`，阈值待 AT-02）；`visit_id` 不可伪造他人用户绑定（绑定需 JWT，且已绑定其他用户拒绝）；日志不打印原始请求体中的归因参数之外内容。

## 4. 契约、权限、错误码与 DDL

### 4.1 管理端契约 `contracts/admin.yaml` `1.5.0-stage3 → 1.6.0-stage3`（无破坏性）

新增 3 path / 3 operation（全部 `x-status: planned`，权限统一 `x-permission: report.view`，不新增权限码/审计/任务枚举）：

| Method & Path | operationId | 说明 |
|---|---|---|
| `GET /reports/attribution/summary` | `attributionSummary` | 汇总：`totals`（去重访问/注册/下单/已支付订单/金额 + 未归因订单数/金额）与 `channels[]` 按渠道拆分；筛选日期/渠道/来源类型/来源/UTM |
| `GET /reports/attribution/sources` | `attributionSourceReport` | 按 `period × channel × source_type × source × utm_source × utm_medium × utm_campaign` 分组分页；`granularity` 默认 `day`；排序白名单 `period`/`visits`/`registrations`/`orders`/`paid_orders`/`amount_cents`，默认 `period:desc` |
| `GET /reports/attribution/orders` | `attributionOrderReport` | 下钻订单分页；筛选 `attribution_status`（默认 `attributed`）/渠道/来源/UTM/日期/订单/用户/业务类型/订单状态；排序白名单 `order_created_at`/`order_id`/`amount_cents`，默认 `order_created_at:desc` |

- 新增 schema：`AttributionChannel`、`AttributionSourceType`、`AttributionStatus`、`AttributionMetrics`、`AttributionSummaryTotals`、`AttributionChannelSummary`、`AttributionSummary`、`AttributionSourceRow`、`AttributionSourcePage`、`AttributionSummaryResponse`、`AttributionSourcePageResponse`、`AttributionOrder`、`AttributionOrderPage`、`AttributionOrderPageResponse`；新增 tag `Attribution`。
- 不新增权限码（沿用 `report.view`，理由见 §2）；不新增错误码（复用 `40001`/`40002`/`40101`/`40301`/`422` 校验/`42901`/`50000`）；不新增审计动作/对象类型/任务类型。
- 计数：**112 path / 145 op（132 implemented / 13 planned）**。
- 版本：仅新增 path/schema 与可选筛选，无删除/改名/必填变化，次版本递增 `1.5.0-stage3 → 1.6.0-stage3`。

### 4.2 C 端契约 `openapi.yaml` `1.10.0-stage3 → 1.11.0-stage3`（无破坏性）

新增 2 path / 2 operation（均 `x-status: planned`）与 1 个可选请求字段：

| Method & Path | operationId | 鉴权 | 说明 |
|---|---|---|---|
| `POST /attribution/visits` | `reportAttributionVisit` | 公开 `security: []`，IP 限流 | 匿名访问上报：`visit_id`+ `channel` 必填，可选 `utm_source/medium/campaign`、`referrer_host`、`scene`、`carried_visit_id`；返回归一化来源与首次/最近时间 |
| `POST /attribution/bind` | `bindAttributionVisit` | `bearerAuth`（`Authorization: <token>`） | 登录后绑定当前 `visit_id`（及可选 `carried_visit_id`），维护首/末触点；返回首/末触点快照 |
| `POST /orders`（既有） | `createOrder` | 不变 | `OrderCreateRequest` 新增可选 `visit_id`；下单归末访并写 `attribution_order`；非法格式 `422/42215`，不存在/他人 visit 忽略回退，不阻断下单 |

- 新增 schema：`AttributionChannel`、`AttributionSourceType`、`AttributionReferrer`、`AttributionVisitReportRequest`、`AttributionVisitReportData`、`AttributionVisitReportResponse`、`AttributionBindRequest`、`AttributionTouchSnapshot`、`AttributionBindData`、`AttributionBindResponse`；新增 tag `Attribution`。
- 错误码：新增 `42215`（422，归因上报/绑定/下单 `visit_id` 校验失败，`data.fields` 给字段原因）；`visit_id` 已绑定其他用户复用 `409/40902`，绑定不存在 `visit_id` 复用 `404/40401`，匿名上报/绑定限流复用 `429/42901`，鉴权失败 `401/40101`/`401/40102`。
- 计数：**34 path / 36 op（34 implemented / 2 planned）**。
- 版本：仅新增 path/schema 与可选请求字段，无删除/改名/必填变化，次版本递增 `1.10.0-stage3 → 1.11.0-stage3`。

### 4.3 纯 DDL（幂等）

- `contracts/db/core-12.sql` 第 19 节（`:476` 起）与迁移 `server/database/migrations/20261218_0026_create_attribution_tables.sql`：
  - `attribution_visit`：`visit_pk`、`visit_id`（唯一）、`channel`、`source_type`、`source`、`utm_source`/`utm_medium`/`utm_campaign`、`referrer_source`、`scene`、`carried_visit_id`、`ip_masked`、`user_id`、`bound_at`、`first_seen_at`、`last_seen_at`、`created_at`/`updated_at`；索引 `uk_attribution_visit_id`、`idx_attribution_visit_user(user_id,last_seen_at)`、`idx_attribution_visit_dim(channel,source_type,source,first_seen_at)`、`idx_attribution_visit_first_seen(first_seen_at)`、`idx_attribution_visit_carried(carried_visit_id)`；
  - `attribution_touchpoint`：`touch_id`、`user_id`、`touch_type`（`first`/`last`）、`visit_id`、来源快照字段、`occurred_at`、时间戳；唯一键 `uk_attribution_touchpoint_user_type(user_id,touch_type)`；索引 `visit_id`、`(touch_type,channel,source_type,source,occurred_at)`；
  - `attribution_order`：`order_id` 主键、`user_id`、`visit_id`、`touch_id`、`attribution_status`、渠道/来源快照、`order_created_at`、`attributed_at`、时间戳；索引 `(channel,source_type,source,order_created_at)`、`(attribution_status,order_created_at)`、`(user_id,order_created_at)`、`visit_id`、`order_created_at`；
  - 不建外键（保留历史归因，与 `netdisk_check_result`/`job_item` 口径一致）；不含 `app_id`/`tenant_id`、无 DML 种子、无 `DROP/TRUNCATE/DELETE`；文末 `INSERT IGNORE INTO schema_migrations`；不改 `order`/`user`/`entitlement`/`vip_plan` 既有表结构。
- `server/database/migrations/README.md` 本轮未改（非纯 DDL 文件），0021~0026 条目待后续文档任务补齐。

## 5. 后续派活文件清单（仅清单，本轮不改）

### 5.1 C 端（`ZWXC-Star/`，uni-app x；含 `web/`WEB 出口）

| 文件 | 改动 |
|---|---|
| `ZWXC-Star/platform/attribution.ts`（新增） | 生成/持久化 32 位 `visit_id`；读取落地 URL query/`scene`/深链解析 `carried_visit_id` 与 UTM；端差异封装（页面不写 `#ifdef`） |
| `ZWXC-Star/platform/env.ts` | 产出归因渠道（`pc/h5/mp/app/web`）映射；与现有端标识解耦 |
| `ZWXC-Star/api/attribution.ts`（新增） | `reportVisit`、`bindVisit`，仅经 `common/request.ts` |
| `ZWXC-Star/types/attribution.ts`（新增）或 `types/api.ts` | 对齐 `openapi.yaml`1.11.0-stage3 的请求/响应类型 |
| `ZWXC-Star/common/request.ts`、`common/errorMap.ts` | `42215`/`40902`/`40401` 文案映射；匿名上报请求不附 JWT（或由平台层决定） |
| `ZWXC-Star/platform/auth.ts`、`stores/user.ts` | 登录成功（含首次注册）后调用 `bindVisit`；失败不阻断登录 |
| `ZWXC-Star/stores/attribution.ts`（新增）或 `stores/app.ts` | 全局保存 `visit_id` 与归一化来源快照（Pinia 仅全局态） |
| `ZWXC-Star/api/orders.ts`、`common/orderFlow.ts`、`pages/**` 下单入口 | `POST /orders` 请求体带 `visit_id`（由 api/平台层统一注入，页面不拼接） |
| `web/`（`web/composables/useAttribution.ts` 或 `web/lib/attribution.ts`、`web/app.vue`/布局） | WEB 出口以 `channel=web` 上报；referrer 由服务端 `Referer` 或 `referrer_host` 提供；不存原始 URL；本轮不改 `web/` |

### 5.2 后端（`server/`）

| 文件 | 改动 |
|---|---|
| `server/app/support/AttributionNormalizer.php`（新增） | `visit_id` 格式校验、UTM 白名单归一化、referrer/scene 分类、IP 脱敏、长度/字符集校验 |
| `server/app/service/AttributionService.php`（新增） | visit upsert、bind、首/末触点维护、订单归因快照、归因报表聚合（summary/sources/orders） |
| `server/app/api/controller/Attribution.php`（新增） | `POST /api/attribution/visits`、`POST /api/attribution/bind` |
| `server/app/admin/controller/Attribution.php`（新增） | `GET /adminapi/reports/attribution/summary|sources|orders` |
| `server/route/app.php` | 注册 2 个 C 端路由（visits 公开+IP 限流；bind 走 `ApiAuth`）与 3 个管理端路由（Session 鉴权 + `report.view`） |
| `server/app/service/OrderService.php`、`server/app/api/controller/Order.php` | 读取/校验 `visit_id`，订单创建事务内调用 `AttributionService::snapshotOrder`（失败不阻断下单） |
| `server/app/service/RateLimitService.php`（或中间件） | 匿名上报按 IP 限流（阈值配置） |
| `server/config/attribution.php`（新增） | UTM 白名单、referrer/scene 分类映射、visit TTL/清理、限流阈值 |
| `server/tests/`（新增契约/验收用例） | 覆盖首末触点、未知兜底、跨端绑定、订单归因、报表去重与权限 |
| `server/database/migrations/README.md`（后续文档任务） | 补记 0026 条目 |
| `server/database/seeds/`（按需） | 若后台菜单需新增入口则补菜单/权限种子（复用 `report.view`） |

### 5.3 管理后台（`admin/`）

| 文件 | 改动 |
|---|---|
| `admin/src/api/attribution.ts`（新增） | 3 个报表接口（summary/sources/orders），仅调 `/adminapi` |
| `admin/src/types/attribution.ts`（新增） | 对齐 `contracts/admin.yaml`1.6.0-stage3 类型 |
| `admin/src/views/reports/AttributionView.vue`（新增）或 `admin/src/views/attribution/` | 汇总卡片、渠道拆分、来源分组表（筛选/分页/排序）、订单下钻抽屉/弹窗 |
| `admin/src/router/modules.ts`、`admin/src/router/index.ts` | 新增报表菜单/路由，权限 `report.view`（无权限隐藏） |
| `admin/src/constants/`（新增或扩展） | 渠道/来源类型/归因状态枚举展示文案 |
| `admin/src/views/reports/` 现有页面（可选） | 入口跳转/导航；不新增导出端点，不改既有报表接口 |

## 6. 风险、待决与回退

- **待决事项（写入 `待决事项.md`§28，AT-01~AT-06）**：
  - AT-01 来源分类映射与 UTM 白名单取值（百度/必应/豆包/DeepSeek/千问/微信域名清单与子域规则、scene 编码约定、UTM 是否只允许键白名单还是值白名单）；
  - AT-02 `visit_id` 有效期/TTL、匿名上报限流阈值与清理归档策略；
  - AT-03 报表指标口径（下单/支付时间归属、退款是否扣减金额、注册去重边界、未归因订单是否展示）；
  - AT-04 各端 `channel` 映射与上报时机（`pc` 与 `web` 区分、App 是否上报、WEB `Referrer-Policy` 与 `referrer_host` 来源、跨端传递载体优先级）；
  - AT-05 权限与数据范围（沿用 `report.view` 是否满足下钻含 `user_id`/金额；是否后续拆 `attribution.view` 或要求 `order.view`）；
  - AT-06 菜单/后台入口归属与是否提供导出（本轮不加导出端点，后续按运营需求评审）。
- **代价**：新增 3 张表、5 个 planned 端点与订单创建事务内的归因快照写入；`attribution_visit`/`attribution_order` 随流量增长，需要后续归档/清理（AT-02）。
- **风险**：客户端不传/丢失 `visit_id` 或跨端携带失败导致 `unattributed` 偏高（汇总单列可观测）；UTM 值未做值白名单时来源基数可能膨胀（AT-01）；referrer 在隐私浏览器/小程序内被裁剪，分类可能退化为 `direct`/`other`。
- **回退**：`git revert` 本分支提交；DDL 新表保留不影响旧代码与既有订单/报表；契约版本退回 `1.5.0-stage3`/`1.10.0-stage3`；未改任何业务代码与前端目录。
- **验证（本轮）**：PyYAML 解析 `contracts/admin.yaml` 与 `openapi.yaml` 通过；`$ref` 无悬空；计数核对（管理端 112 path / 145 op，132 implemented / 13 planned；C 端 34 path / 36 op，34 implemented / 2 planned）；`core-12.sql` 第 19 节与迁移 0026 三表字段一致；迁移无 `DROP/TRUNCATE/DELETE`、无 `app_id/tenant_id`；未跑 DB 迁移、lint CLI、三端编译与前后端构建（本轮只改 docs/contracts + 纯 DDL，无业务代码）。
