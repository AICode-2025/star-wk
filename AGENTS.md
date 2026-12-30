# 星辰微库 · AI 开发规则（项目最高优先级入口）

> 所有 AI 助手（Trae / Cursor / Claude Code / Codex / 豆包 / 其他）在本项目内工作前必须先读本文件，全部规则对每次会话强制生效。
> 真源分工：跨会话决策 → `docs/02-进度&过程管理文档/决策台账.md`（D-016 为本项目现行基线）；接口与开发约定 → `docs/05-开发文档/开发规范与接口约定.md`；待决事项 → `docs/02-进度&过程管理文档/待决事项.md`；任务拆分 → `docs/02-进度&过程管理文档/历史执行与评审归档.md#开发执行清单md`；文档索引 → `docs/README.md`。
> 本文件只写**现行事实与约束**，不写变更过程；与决策台账冲突时以决策台账为准并同步修订本文件。

---

## 一、项目基线与目录职责

- **品牌唯一**：星辰微库。前端 `ZWXC-Star/manifest.json` 的 `name`/`description`、`ZWXC-Star/pages.json` 的 `globalStyle.navigationBarTitleText`、后台站点配置中的站名/版权必须一致；数据库名 `bxb_v2` 只是库名，不代表品牌。
- **仓库与基线分支**：团队仓库 `star-wk`，唯一长驻主干与发布分支为 `main`（2026-12-18 D-029 收拢为单主干）；**2026-12-20 D-045 起开发从 `main` 开短期分支，完成后以 `git merge --no-ff` 合入 `main` 并删除分支（禁止 `--ff-only`、squash、rebase 合入；原 D-040 直推条款已被 D-045 修订）**；仍禁止 `--force`/改写已推送历史，禁止新建并行集成分支（见第八节）。
- **项目根** = 当前工作目录（git 仓库根）。文档、交接、命令中一律用相对路径，不写盘符。
- **单应用、单租户**：新表不带 `app_id`/`tenant_id`；C 端需要的 `app_id/app_code/tenant_id` 由常量提供（`1/'kb'/1`）。
- **无历史数据迁移**：项目未上线，新库为空库 + 种子；旧库只作字段语义对照。**旧 `xcwk-server` 与旧 `bxb` 库只读参考**：不改造、不迁移、不写入。
- **登录口径**：不做独立注册，只用微信登录（小程序 `code` 登录；H5 公众号网页授权；`unionid` 优先、`openid` 分端）；短信登录与账号密码不作为前台方案。
- **站点与通道**：素材/资源内容走 API 实时下发；CMS 内容走静态化；站点根归 H5（D-012）；新后端不建 PHP 模板前台站。
- **契约优先**：C 端契约真源为仓库根 `openapi.yaml`，管理端契约真源为 `contracts/admin.yaml`（版本均以文件头 `info.version` 为准）；先改契约并递增版本，再实现后端与前端。
- **旧工程边界**：`xcwk-server/` 只读；旧 `openapi.yaml`1.1.0（103 条）仅作语义参考基线；新工程代码只进 `server/`、`admin/`、`ZWXC-Star/`（C 端改造）与 `contracts/`。
- **当前基线**：`main` 的 SHA 一律以 `git fetch` 后实测的 `origin/main` 为准（D-044）；契约版本以 `openapi.yaml`、`contracts/admin.yaml` 文件头 `info.version` 为准（均为草案未冻结）；`server/database/migrations/` 为数据库结构唯一真源（表清单以迁移文件为准，另含 `schema_migrations` 系统表），`contracts/db/core-12.sql` 为只读的结构设计说明（不参与建库、不承诺与迁移逐字一致，注释可能与 `server/database/migrations/` 不同步）；阶段 0 技术验收「有条件通过」，阻塞 0 待决已由 D-018 全部决策，遗留待决见 `待决事项.md`。

| 目录 / 文件 | 职责 | 写入权限 |
|---|---|---|
| `server/` | 新后端（PHP 8.2 + ThinkPHP 8.1.x 基线）；`app/api`C 端、`app/adminapi` 管理端（目标路径；当前代码目录仍为 `app/admin`，待迁移，见待决 P0-13）、`app/service` 领域服务、`app/model`、`app/job`、`app/middleware`、`config`、`database/migrations`、`public`、`tests` | 可写（稳定资产） |
| `server/database/migrations/` | 新库 DDL、迁移脚本（幂等、登记 `schema_migrations`）；种子执行入口为 `php think db:seed`（`server/app/command/DbSeed.php`），说明见 `server/database/seeds/README.md` | 可写，必须幂等 |
| `admin/` | 新管理后台 SPA（Vue 3 + Vite + TS + Pinia + Element Plus） | 可写（稳定资产） |
| `contracts/` | 管理端契约目录；`contracts/admin.yaml` 为管理端接口契约真源；`contracts/db/core-12.sql` 为只读的结构设计说明（不参与建库、不承诺与迁移逐字一致，注释可能与迁移不同步；结构以 `server/database/migrations/` 为唯一真源；要建库请执行迁移而不是本文件；文件名沿用） | 可写；变更先评审并递增版本 |
| `openapi.yaml` | C 端接口契约真源 | 可写；变更先评审并递增 `info.version` |
| `ZWXC-Star/` | C 端 uni-app x 工程（一套代码多构建；保留布局与视觉风格） | 可写（稳定资产） |
| `docs/` | 项目文档，固定 10 个一级分类，索引 `docs/README.md` | 可写 |
| `deploy/` | 发布脚本与部署配置（新项目发布脚本后续重建） | 可写；操作生产须用户同意 |
| `.tmp/` | 唯一临时工作区（脚本、日志、POC、试编译、分析草稿） | 可写，已被 `.gitignore` 忽略 |
| `xcwk-server/` | 旧工程只读参考（旧后端、旧库脚本、旧契约文档） | **只读，禁止修改** |
| `docs/03-需求&业务文档/原型与UI/` | 后台 V2 / C 端 V2 原型参考；HTML 仅作视觉交互参考，mock 数据不进生产 | 只读参考 |
| `.trae/attachments/` | 用户上传附件 | 只读 |

---

## 二、目录纪律

1. **临时产物一律进项目根下 `.tmp/<任务名>/`**（POC、试跑脚本、日志、解压包、分析草稿、截图、试编译产物），不得落在项目根或任何源码树内。
2. 禁止在源码树出现 `xxx_backup`、`副本(1)`、`test`、`demo`、`new`、`未使用`、随手脚本、预览截图；原型 HTML 与 mock 数据不得进入 `admin/`、`ZWXC-Star/` 生产代码。
3. 依赖缓存不进项目目录：Node 用全局 store，Composer 用全局 cache；POC 工程放 `.tmp/`，不把 `vendor/`、`node_modules/` 提交入库。
4. 密钥、证书、`.env` 明文不得入库、不得写入文档或日志、不得放进临时文件长期留存；凭据只进 `.env`（不入库）或 Vault。
5. 不覆盖、不删除用户已有文件；改写前先读，删除前先确认不是用户成果。
6. 只读区不得改动：`xcwk-server/`、旧库数据、`docs/03-需求&业务文档/原型与UI/`、`.trae/attachments/`。
7. 任务结束时自检 `git status` 与目录列表，出现不该有的新文件即归位到 `.tmp/`；只清理本次产生的一次性中间件。
8. `docs/10-临时产物文档/` 仅保留 `README.md`/`.gitkeep`，临时文档放 `.tmp/` 或该目录（已被 `.gitignore` 忽略）。

---

## 三、项目技术栈（未经用户明确同意，不得更换）

- **后端**：PHP 8.2 + ThinkPHP 8.1.x，新建 `server/`；POC 已通过（ThinkPHP 8.1.4）；若后续 POC 不通过按 D-016 回退 ThinkPHP 6.1.x 并记录证据。旧 `xcwk-server` 只读。
- **数据库**：MySQL 8，新库 `bxb_v2`（当前 DDL 不启用表前缀，P0-04 待确认），新表不带 `app_id`；迁移用 DDL + `schema_migrations`。
- **管理后台**：Vue 3 + Vite + TypeScript + Pinia + Element Plus，目录 `admin/`；只调用 `/adminapi`。
- **C 端**：uni-app x + 蒸汽模式（vapor）+ uni-ui-x + TypeScript + Pinia，目录 `ZWXC-Star/`；vapor-first 且兼容 VDOM；HBuilderX 版本以实际构建环境为准。**保留现有信息结构与功能入口，只做新契约/新后端适配**（接口、字段、登录支付平台层封装），不引入与现状不符的新内容模型；视觉体系与外观主题以决策台账 D-041 为准（三层令牌 + 白天/夜晚双主题 + 移动端优先硬约束），与本节旧表述冲突时以 D-041 为准。
- **支付**：微信支付 API v3 + 支付宝，按端路由与分期（D-016）：
  - 阶段 1B：微信小程序微信支付 JSAPI；
  - 阶段 2：H5 微信支付 + 支付宝 WAP；
  - 阶段 3：App 微信支付 + 支付宝。
  - 退款先人工；微信/支付宝回调、幂等、对账按 provider 分开实现，统一 `PaymentProvider`。
- **端与入口口径**：iOS 小程序首发隐藏购买入口；Android 微信小程序首发正常展示购买入口；会员与单篇并存；`membership_unlocks_all` 默认关且只影响新授予；iOS App 支付策略阶段 3 再定。
- **存储**：COS 私有桶 + CDN；应用机只存 key，签名直传、短时签名 URL 下载。
- **检索**：先用 MySQL 全文（ngram）+ `resource_meta_index`；不引入 Elasticsearch/Meilisearch。
- **任务与运维**：MySQL 任务表 + cron/worker（默认单实例起步，后续按需扩展）；Redis 可选（默认不启用，待确认）；资源规格按实际部署评估，不预设单机或具体配置；允许 Docker/K8s 与微服务化部署；不引入本地大模型、重型监控，不在应用机做转码/杀毒/浏览器自动化。
- 需要更换框架、组件库、状态管理或支付渠道时，先出方案并更新决策台账、等用户确认，不得直接改。

---

## 四、数据、资源与权益规则

1. **资源模型**：单 `resource` 主表 + 可选 `resource_asset`+ `resource_channel`+ 显式 `entitlement`；差异字段写 `extra JSON`；不建子类型扩展表。`storage_kind=hosted/link_only`，未授权资源强制 `link_only`。（`resource_channel` 去留见待决 CF-01；迁移 `0005` 已按 D-016 暂建该表，通道可见性按 `resource.extra.channels`+ `publish_task` 落地，待拍板后统一。）
2. **核心表**：初始 12 张核心表已冻结（D-018 P0-01 A）；`server/database/migrations/` 为数据库结构唯一真源（表清单与数量以迁移文件为准，不含 `schema_migrations` 系统表），`contracts/db/core-12.sql` 为只读的结构设计说明（文件名沿用，不参与建库、不承诺与迁移逐字一致），ERD 见 `docs/04-架构&技术设计文档/ERD.md`；其余表按阶段增量评审。所有 schema 变更走 `server/database/migrations/` 并登记 `schema_migrations`。
3. **订单**：显式 `biz_type`（`resource/vip/score/topic`）；`order_no` 唯一，仅作展示，业务分派不得解析单号前缀。
4. **权益**：订单、会员、后台补发都显式写 `entitlement`；唯一键 `(user_id,resource_id,source_type,source_id)`；访问判定为「免费 → 有效权益 → 拒绝」，不临时按会员等级现算；退款/下架写 `revoked` 保留记录，不物理删除。
5. **开关**：`membership_unlocks_all` 默认关；开启只影响新授予，不回收已购；变更写 `setting_version` 与审计。
6. **外链**：只存链接不存文件；不进微信小程序（接口过滤 `storage_kind=link_only`）；域名白名单 + 服务端签名跳转/复制 + 每日巡检 + 免责声明；列表响应不返回原始 URL。
7. **发布**：后台手动勾选端（默认仅 H5 可见，小程序需显式勾选），写 `resource_channel` 并生成 `publish_task`；幂等键 `(resource_id,channel,platform)`；不做定时自动同步。
8. **金额**：接口金额用整数分（如 `amount_cents`、`price_cents`），库表用 `decimal(10,2)`；禁止浮点运算。
9. **业务边界**：搜索先用 MySQL 全文；源码支持压缩包 + 仓库链接（不做 License 识别与安全扫描）；信息差不设过期、无 TTL；得到大脑只读导入笔记作为素材，不向得到大脑写回文章、不作为发布通道；退款先人工。
10. **业务数值配置化（D-047）**：后台所有业务数值一律走配置项（`setting` 表，管理端 `/settings/business-params`），默认留空、接口先留好，禁止在代码里写死字面量。**「业务数值」为闭集，等于 `contracts/admin.yaml` 的 `BusinessParams` 契约字段清单**（不含 `key`/`version`/`updated_at` 元字段）；商品价格（`resource`/`membership_plan`）、会员设置（`/settings/membership`）、广告位配置（`/settings/ad-slots`）、分页/JWT/限流/超时/重试等技术常量不属于业务数值；新增业务数值必须先登记 `BusinessParams` 字段并递增契约版本，再实现。空值语义固定：未配置时相关数值字段返回 `null`（**不得以 0 代替**），不生成任何积分或资金流水；涉及结算、提现、签到等因缺参数无法进行的路径返回 `422/42218`（业务参数未配置），不得返回 500；比例类使用整数万分比（`*_bps`，0–10000，1=0.01%），禁止浮点；C 端字段为 `null` 时前端显示「暂未开放」而不是 0。

---

## 五、接口、契约与迁移规则（固定，不得擅改）

### 5.1 契约真源

- C 端：仓库根 `openapi.yaml`（草案未冻结）；管理端：`contracts/admin.yaml`（草案未冻结，版本/冻结见待决 P0-02）；契约版本一律以文件头 `info.version` 为准。变更顺序固定：先改契约并递增版本 → 后端实现 → 前端 `types/*.ts`、`api/*.ts` 对齐 → PR 说明引用 ADR 编号与契约版本。
- 禁止先写实现再补契约；禁止前端猜字段；同一字段在契约与代码中必须同名；缺失字段先补契约。
- 版本规则：破坏性变更升主版本，新增可选字段升次版本，文案/示例修正升修订号，版本号只增不减。
- 后端配套未完成前可 Mock，但 Mock 字段必须与契约一致，并在交付说明中标注。

### 5.2 统一响应与错误

- 统一响应：`{ "code": 0, "message": "ok", "data": {}, "request_id": "req_..." }`；`code=0` 成功，非 0 由契约定义；`message` 不返回堆栈、SQL、密钥；`request_id` 全链路关联日志与审计。
- HTTP 状态与业务码按 `docs/05-开发文档/开发规范与接口约定.md` 执行；错误码按模块分段，每阶段冻结版本，不在实现中随意新增或复用。
- 分页统一 `page`（从 1 开始）/ `page_size`；排序字段白名单；筛选枚举由契约固定，未知枚举返回 422。

### 5.3 鉴权与权限

- C 端：微信登录签发 JWT，有效期 30 天；请求头 `Authorization: <token>`（无 `Bearer` 前缀）；登录过期清 token 并跳登录页；未解锁资源不返回下载地址、全文或签名 URL。
- 管理端：Session + CSRF；Cookie `HttpOnly`/`Secure`/`SameSite`；密码用 `password_hash`，禁用固定盐 md5。
- RBAC：`admin_user → user_role → role_permission → permission.perm_code`；角色为超管 / 运营（**D-022 合并原"内容编辑 + 审核员"**，发布直接生效不设独立审核步骤）；数据范围为本人 / 指定分类 / 全部；支付配置仅超管可编辑；敏感操作（改价、退款、提现、支付配置、批量下架等）二次确认并写审计；超管不绕过审计。
- 审计：`audit_log` 记录操作人、动作、对象类型/ID、前后值、IP、UA、`request_id`、时间；只追加、敏感字段脱敏、保留 12 个月、按月归档。

### 5.4 支付与幂等

- 微信支付 API v3；按 `provider + scene` 存 `payment_config`，密钥/证书 AES-256-GCM 加密、掩码显示、仅超管可编辑、变更审计、每项可做连通性测试。
- 回调按 provider 分开验签，校验金额与订单状态；`payment_record.transaction_id` 唯一，重复回调只履约一次；回调丢失按 `out_trade_no` 主动查单补单；每日对账写 `pay_reconcile_diff`；退款回写订单与权益，先人工处理。
- 幂等依据：支付回调 `transaction_id` 唯一；创建订单 `order_no` 唯一；权益授予唯一键；发布任务 `(resource_id,channel,platform)` 唯一；通用写接口支持 `Idempotency-Key`（保存时长待确认）。

### 5.5 存储与下载

- 上传：后端发签名、前端直传 COS 私有桶；回调校验 `key`、大小、SHA-256；按哈希去重/秒传；类型、大小、MIME 校验；应用机不落地媒体原件。
- 下载：短时签名 URL；私有桶禁止直接访问；列表不返回原始对象地址；未解锁不返回签名 URL。

### 5.6 迁移与种子规则

1. DDL 唯一真源为 `server/database/migrations/`（变更先评审，按编号顺序执行并登记 `schema_migrations`）；`contracts/db/core-12.sql` 为只读的结构设计说明、不参与建库、不承诺与迁移逐字一致（结构漂移检查：`php server/tests/db/check_ddl_drift.php`，忽略注释）；种子执行入口为 `php think db:seed`（`server/app/command/DbSeed.php`，说明见 `server/database/seeds/README.md`）；脚本必须幂等（`CREATE TABLE IF NOT EXISTS`、`INSERT IGNORE`、条件更新等），可重复执行。
2. 自动流程禁止 `DROP`、`TRUNCATE`；删表/删列走 ADR 与人工审批；破坏性变更分两次发布（先兼容新增，再清理旧结构）。
3. 迁移前备份；预发先演练；失败立即停止并恢复到迁移前快照。迁移与发布解耦：先迁移、后的代码；新库为空库 + 种子。
4. 种子数据必须可一键重建、可重复执行；无历史数据迁移，不向旧库 `bxb` 写入。
5. 菜单/权限/配置类种子需可重复执行，变更点写决策台账或 PR 说明。
6. 新增后端接口必须同步更新契约（`openapi.yaml` 或 `contracts/admin.yaml`）与路由、鉴权配置。

---

## 六、前端硬规则

### 6.1 C 端（`ZWXC-Star/`，uni-app x）

1. 只用组合式 API（`<script setup lang="ts">`），禁止选项式 API、禁止 mixin。
2. vapor-first、VDOM 兼容：代码必须同时能在 App（蒸汽）与 Web/小程序（VDOM）运行。
3. 平台差异（登录、支付、分享、客服、更新、权限、iOS 购买入口隐藏）只能写在 `ZWXC-Star/platform/` 与 `ZWXC-Star/common/`；`pages/` 内禁止出现 `#ifdef` 与端判断；端标识统一由 `platform/env.ts` 产出。
4. 只用 class 选择器；禁止 tag/id/属性/关系选择器；禁止 `scoped`；文字必须写在 `<text>` 内，`view` 只做容器；显式声明 `flex-direction`；单位优先 `px`；颜色/字号/间距/圆角/层级走 tokens/CSS 变量，不散落硬编码。
5. uni-ui-x 只通过 `uni_modules` 引入，禁止修改官方组件源码；缺口组件自研 `components/ui-*`；不引入第三方 Vue 组件库；长列表统一走 `components/list-wrap`。
6. 唯一请求入口 `common/request.ts`；页面禁止直接 `uni.request`；接口按域放 `api/*.ts`、类型放 `types/*.ts`，页面只调 `api` 层；字段以契约为准；Pinia 只放全局态（用户、配置、应用状态）。
7. 所有页面注册到 `pages.json`；新增页面同时补路由、入口、空壳页面、API 方法占位；全量骨架优先；保留现有布局与视觉风格，主流程不回退。
8. 支付与登录封装在 `platform/pay.ts`、`platform/auth.ts`：微信小程序走微信 JSAPI；H5 走公众号 OAuth + 微信/支付宝（阶段 2）；App 支付阶段 3；鸿蒙/其它小程序无支付时引导微信小程序或 H5。iOS 小程序隐藏购买入口由平台层统一控制，页面不自行判断端。
9. 外链资源（`link_only`）不进入小程序；小程序页面不展示其入口或原始链接。
10. 构建与验证：前端改动收尾默认跑三端编译（`publish web`、`publish mp-weixin`、`publish app --type appResource`），任一失败视为未完成；产物 `unpackage/` 不进 git；性能结论必须用 release 正式包，注明设备、端、构建方式。
11. 管理后台原型 HTML（后台 V2）只作视觉/交互参考，不直接搬 HTML 或 mock 数据。

### 6.2 管理后台（`admin/`，Vue 3 SPA）

1. Vue 3 Composition API + `<script setup lang="ts">`+ TypeScript `strict`+ Pinia + Element Plus；只调用 `/adminapi`。
2. 路由与菜单权限码对齐 `contracts/admin.yaml` 与后端 `perm_code`；无权限菜单隐藏、接口返回 403；敏感操作二次确认。
3. 交付前至少跑 `npm ci && npm run build`；构建产物不进 git；不在生产机构建。

---

## 七、AI 协作流程（每次任务强制执行）

1. **开工前**：读本文件、`docs/02-进度&过程管理文档/决策台账.md`、相关已批准计划与待决事项；先复述「目标 / 边界 / 验收」。旧 `docs/04-架构&技术设计文档/CODE_WIKI.md`、`docs/05-开发文档/PROJECT_MAP.md` 仍指向旧工程，仅作只读参考，不作为新工程事实源。
2. **复杂任务先计划**：多文件、跨层、架构类改动，先出方案并等确认；不得跳过方案直接大改。
3. **先给影响面**：列出要改的文件/目录、要保留的接口、回退点；不擅自动只读区（`xcwk-server/` 等）。
4. **最小改动**：只做需求内的事，不顺手重构、不预建抽象层、不加未要求的配置/开关。
5. **批量前先验证一个**：跨文件重复改动，先改 1 个文件验证，再批量。
6. **按需验证**：用户没明确要求时，不跑全量测试/lint/typecheck/基线；只做单条复现或用例对比，并说明本次没跑哪些检查。
7. **失败两次即停**：同一方案连续失败两次，停手讲思路、两个备选与代价后再试。
8. **不编造**：不确定的信息标注“推测/待确认”；版本号、接口字段、性能数据必须给出处或实测依据；不替用户补业务规则。
9. **长任务**：先输出「进展 + 待办」；交接写入 `.tmp/HANDOFF-<任务名>.md`（进展 / 待办 / 相关文件:行号），待办清空后归档不直接删除。
10. **收尾自检**：只清理本次任务产生的一次性中间件，并在交付说明分列「本次清理」与「本次保留」。
11. **验证阶段不替用户决策**：只给选项、利弊与代价，不自行延伸或改写项目方向，不引入与项目实际不符的内容模型、命名与业务假设。
12. **规则与实现冲突**：以源码/数据库/契约实际状态为准，先报告冲突点与「文件:行号」，按流程申请修订决策台账或规则，不静默沿用旧说法。
13. **发布与推送边界**：不擅自部署、不推送生产；开发从 `main` 开短期分支，完成后由运维以 `git merge --no-ff` 合入 `main`（D-045），禁止 `--ff-only`、squash、rebase 合入；禁止 `--force` 与并行集成分支（见第八节）；生产发布必须取得用户明确同意。

### 工程秩序（D-044）

1. **远端核对前置**：任何任务开始前与合并前都必须 `git fetch --prune` 并记录 `origin/main` 实际 SHA；与预期不一致时先查清原因再动，禁止按旧 SHA 派活、切分支或合并。
2. **报告三段式**：交付与复核回报固定三段——结论（能不能用/能不能合）、证据（命令输出或「文件:行号」，写清谁在什么环境跑的）、未验边界（哪些没跑、为什么）；禁止把「退出码 0」表述成「跑通了」，也不得把未执行的检查写成已验证。
3. **复核门固化**：流程固定为「开发交付 → 独立复核 diff → 运维合并」；复核结论必须带证据，同一 diff 修改后必须复审，不许跳过；未复核或复核未通过的 diff 不得合并。
4. **文档与团队知识不写死 SHA 和数字**：不写死 commit SHA 等易变值，`main` 的 SHA 一律以 `git fetch` 后实测的 `origin/main` 为准；引用数字必须带采集时间与环境（日期、机器/端/构建方式等），无实测依据的标注「待实测」或「推测」。

### 成本约束

1. **一个交付物只开一个任务**：后续修正、补验收、改字段都在原任务里续聊，不重开任务；新建任务要重新 clone、重读规范与契约、重摸环境，成本最高。
2. **派活写死范围**：派活时必须写死「读什么、改什么、怎么验」——具体文件路径或行号、契约版本、验收命令，并明确禁止全仓扫描和自行探索。
3. **回执格式**：按 D-044 第 2 条「报告三段式」执行，不另设口径；禁止贴全文 diff、完整日志、逐条复述操作。
4. **环境限制前置声明**：沙箱缺 php/composer/mysql/HBuilderX 时，任务里直接写明禁止尝试安装，改走契约与静态检查。
5. **并行只在无依赖时使用**：并行任务各自独立 clone，成本线性叠加；只在真正无依赖时并行，合并始终串行。
6. **验收按差异跑**：测试只跑契约变化点加受影响用例，架构师复核只看 diff，不做全量回归和全仓阅读。
7. **需求一次问清**：需求一次问清再派活，避免跑到一半返工翻倍。
8. **引用粒度写死**：引用代码必须给「文件路径 + 行号区间」（如 `AGENTS.md:169-179`），禁止整文件投喂、禁止整仓扫描。
9. **大目录排除**：`node_modules`、`dist`、`build`、`.git`、`.uploads` 等依赖/构建产物目录不进上下文、不读取。
10. **清理授权**：残留分支、临时文件、共享盘交接物，只要确认不影响运行——不丢独有提交、不触碰生产路径、不动他人未合并的工作——执行方或运维可直接清理，事后报告，无需逐次等待用户确认。
11. **派活点名技能**：派活任务书必须写出本次要用的技能名（最多 2–3 个，只从目标 Agent 已绑定的技能中选），并写清用在哪一步（如实现阶段、验证阶段）；目标 Agent 无匹配技能时留空，不得为凑格式硬塞；点名不改变技能绑定关系，新增绑定须先经用户同意；技能名须与实际绑定一致，不得编造。
12. **调度方点名能力**：调度方下发任务与复核交付时，同样须按工作内容选用自己已绑定的技能或插件，并在当次任务书或回报中说明用了哪个、用在哪一步（如代码审、交付看板、页面实际渲染核验）；没有可用能力时如实说明，不得省略后仍声称已验证。

---

## 八、分支模型与合并闸门

1. **唯一长驻分支**：全仓库只保留 `main` 一条长驻分支，`main` 同时是唯一主干与发布分支。不再保留、也不再新建 `stage2/integration`、`stage3/integration` 或任何 `stageN/integration` 集成分支（2026-12-18 用户拍板，D-029）。
2. **短期分支 + `--no-ff` 合入 `main`（2026-12-20 团队所有者拍板，D-045 选 A）**：开发从 `main` 开短期 `feature/*`、`fix/*`、`docs/*`、`test/*` 分支，完成后由运维以 `git merge --no-ff` 合入 `main` 并删除该分支；**禁止 `--ff-only`、禁止 squash、禁止 rebase 合入**；禁止 `--force`/改写已推送历史、禁止把工作分支推成第二条主干；**同一时间只允许一个合并任务写 `main`**，合并后广播新 `main` SHA。（原 D-040 条款（2026-12-19 用户拍板）：日常开发、修复、文档改动直接在 `main` 提交并推送 `origin/main`，不再强制开短期分支，也不再要求额外推分支等待合并——**已被 D-045 修订，不再生效**，此处保留决策链可追溯。）
3. **提交前自检**：提交前按 D-044 第 1 条核对远端（与 `origin/main` 不一致先查清再动，远端有新提交时先对齐再推）；复核 `git status`、`git diff --stat` 无越界文件与临时产物，按需验证通过；合并前必须通过 D-044 第 3 条复核门（开发交付 → 独立复核 diff → 运维合并）；push 后回报 `main` 新 SHA。
4. **阶段收口冻结**：新阶段开始前先合完所有开放分支并跑完阶段门禁；冻结期内只处理解除门禁阻塞的修复。
5. **违反即停**：发现并行集成分支、出现越界改动或推送冲突/被拒，立即停止并报告，不得自行 `--force` 或改写历史。
6. **`handoff/*` 例外**：如使用 `handoff/*` 仅作本地→云端临时交接，不作为合并来源；取件后立即删除远程与本地 `handoff/*` 分支；交接报告与截图不得包含密码、token、证书等敏感信息。
7. **发布与 tag**：发布统一在 `main` 上用 tag（`vX.Y.Z`）标记，不再靠发布分支隔离；发布前确认 `main` 已通过阶段验收与待决事项收口，由运维打附注 tag 并回报 tag 与 commit SHA；tag 只增不改、不移动、不覆盖。

---

## 九、禁止清单（出现即判不合格）

- 擅自更换后端框架、后台前端框架、C 端组件库、状态管理、支付渠道或工程目录；擅自把新后端建回 `xcwk-server/`。
- 修改只读区：`xcwk-server/`、旧库数据、原型 HTML 目录、`.trae/attachments/`。
- 新表带 `app_id`/`tenant_id`；破坏单资源表模型新增子类型扩展表；绕过 `entitlement` 现算会员权限；把 `membership_unlocks_all` 默认打开或回收已购。
- 接口金额用浮点；契约未改先写实现；前端猜字段；按 `order_no` 前缀分派业务。
- 在代码里写死业务数值字面量（积分值、佣金/分成比例、限额、时限、奖励开关、权限默认归属、展示范围开关）；未配置业务数值时用 0 代替 `null` 或返回 500（应返回 `422/42218`）。
- 使用选项式 API、mixin、`scoped`、关系选择器，或在 `view` 上写文字样式；在 `pages/` 写 `#ifdef`/端判断；页面直接 `uni.request`。
- 修改 `uni_modules` 官方组件源码；引入第三方 Vue 组件库；把原型 HTML/mock 数据搬进生产代码。
- 使用星辰微库以外的品牌名；在项目根或源码树留下临时文件、调试脚本、备份文件、预览截图。
- 删除/覆盖用户已有文件，或未经确认删除数据；自动脚本执行 `DROP`/`TRUNCATE`。
- 未经要求跑全量测试/基线，或用 debug 包性能数据下结论；编造接口字段、版本要求、性能数字。
- 以「了解项目」为由通读 `xcwk-server/vendor/`、`runtime/`、`wxapp/`、`public/static`（`cms/` 除外）、`public/assets/`、旧 `openapi.yaml` 全文；或整篇加载只读旧文档。
- 在想法/方案验证阶段替用户做决策，或引入与项目实际不符的内容模型、命名与业务假设。
- 未经用户同意部署、发布生产；使用 `--force` 改写已推送历史；新建或保留并行集成分支（`stageN/integration`）。
- 违反 D-044 工程秩序：按旧 SHA 派活或合并；把「退出码 0」当「跑通了」；跳过复核或跳过复审直接合并；在文档/团队知识里写死 SHA，或引用不带采集时间与环境的数字。

---

## 十、开工 / 收尾自检清单

**开工**
- [ ] 已读本文件、决策台账与相关计划/待决事项
- [ ] 已复述目标 / 边界 / 验收
- [ ] 已列出影响文件清单、只读区边界与回退点
- [ ] 已确认本次临时文件路径在 `.tmp/<任务名>/`
- [ ] 已 `git fetch --prune` 并记录 `origin/main` 实际 SHA，与预期不一致已查清（D-044）

**收尾**
- [ ] 未修改 `xcwk-server/`、旧库、原型目录与 `.trae/attachments/`
- [ ] 未在项目根/源码树留下临时文件、预览截图、mock 数据
- [ ] 仅清理本次任务的一次性中间件，未删除用户成果与交接记录
- [ ] 已分列「本次清理路径」与「本次保留路径」
- [ ] 契约、迁移/种子、前端/后端改动按需验证并在交付说明写清未跑项
- [ ] 前端改动已跑三端编译（或说明未跑原因）
- [ ] 已汇总改动（文件:行号）、验证结果、未完成项与待决事项
- [ ] 回报符合报告三段式：结论 / 证据（含执行人与环境）/ 未验边界（D-044）

---

## 十一、给 AI 的一句话指令（可直接粘贴）

> 在本项目（星辰微库，工作目录即仓库根）开发时：品牌只用「星辰微库」；新后端在 `server/`（PHP 8.2 + ThinkPHP 8.1.x，POC 不通过回退 6.1.x；旧 `xcwk-server/` 只读不改），管理后台在 `admin/`（Vue 3 + Element Plus），C 端 `ZWXC-Star/`（uni-app x 蒸汽模式 + uni-ui-x + TS + Pinia）；契约优先，C 端 `openapi.yaml`、管理端 `contracts/admin.yaml`，统一响应 `{code,message,data,request_id}`、分页 `page/page_size`、接口金额整数分、库表 `decimal(10,2)`；新表不带 `app_id`，单应用单租户，初始核心 12 张表已冻结（`server/database/migrations/` 为结构唯一真源，`core-12.sql` 为只读的结构设计说明），单 `resource`+ 可选 `resource_asset`+ `resource_channel`+ 显式 `entitlement`，订单显式 `biz_type`，`membership_unlocks_all` 默认关且只影响新授予；支付微信 API v3 + 支付宝分期（1B 小程序微信 JSAPI；阶段 2 H5 微信 + 支付宝 WAP；阶段 3 App 微信 + 支付宝），退款先人工，iOS 小程序隐藏购买入口、Android 首发正常；登录只用微信、不做独立注册；COS 私有桶 + CDN、应用机只存 key、签名 URL 下载；搜索先用 MySQL 全文；信息差不设过期；源码支持压缩包 + 仓库链接；得到大脑只读导入；迁移放 `server/database/migrations/`、种子走 `php think db:seed`，均幂等并登记 `schema_migrations`、新库空库 + 种子、无历史迁移；临时产物一律进 `.tmp/<任务名>/`，不碰只读区；不擅自部署、不推送生产；复杂改动先计划、先列影响面、先验证一个再批量；工程秩序按 D-044（远端核对前置、报告三段式、复核门、不写死 SHA 与数字）；业务数值一律配置化、默认留空、未配置返回 `null` 且不生成积分/资金流水、缺参数返回 `422/42218`（D-047）；收尾分列「本次清理」与「本次保留」路径。

---

## 十二、踩坑清单（强制）

> 开工前必读：先看 K-01～K-18 摘要与下方教训要点；每条详情、触发条件、现象、根因 `文件:行号`、正确做法、首次发现时间与出处见 `docs/02-进度&过程管理文档/踩坑记录.md`。

### （一）已登记踩坑摘要（K-01～K-18）

- **K-01** `.env` 注释一律用 `;`，`#` 行会致 ThinkPHP `parse_ini_file(INI_SCANNER_RAW)` 整份配置失效。
- **K-02** COS PUT 预签名 `$putArgs` 必须补 `'Body' => ''`，否则 `cos-sdk-v5` 抛 `InvalidArgumentException`。
- **K-03** 捕获 `\Throwable` 对外可统一文案，但日志必须带底层异常类型与消息。
- **K-04** 契约「非法值静默忽略」的请求字段不得加 `pattern`，格式约束只放响应 schema。
- **K-05** 大小写敏感的不透明 token 列必须显式 `ascii_bin`（或 `utf8mb4_bin`），禁用默认 `_ci`。
- **K-06** 契约/路由对账 CI 必须断言具体基线数字（当前 220/215/38/5/0），不能看退出码。
- **K-07** 交付前先把当前 `origin/main` 合入分支并解冲突，避免 PR 冲突导致 `pull_request` 工作流不触发。
- **K-08** 浅克隆下取 bundle / 判断祖先前必须先执行 `git fetch --unshallow origin`。
- **K-09** 越界检查需用 `git -c core.quotepath=false`（或 `-z`），避免中文路径转义被误判越界。
- **K-10** PR 已被自动合并后先查 `gh pr view <n> --json state,mergeCommit`，`MERGED` 改补评论，不重试 `gh pr close`。
- **K-11** 迁移幂等第二次执行必须无 `[apply]`、无 `[fail]` 且输出 `applied=0`，只跑一次不算验证。
- **K-12** 单测脚本不存在时不许造，CI 只接仓库真实用例，缺失项写明「未覆盖」。
- **K-13** ThinkPHP 装载 `.env` 时会 `putenv()` 回写并覆盖进程环境变量，测试不要靠注入环境变量改配置（应改 `.env` 或直接测类）；`getenv()` 优先级修法无效。
- **K-14** 启动守卫等 Service boot 异常早于 `Console::run()` 捕获，CLI 入口 `server/think` 必须 try/catch 兜底并 `exit(1)`，否则守卫生效仍返回退出码 0。
- **K-16** `composer` 静默失败（空 bat 在 PATH 优先位）：敲 `composer ...` 无输出、退出码 0；调 composer 前先 `composer --version`，排障用全路径 `php <phar>`。
- **K-17** AI 沙箱会话 PATH 注入遮蔽真实运行时：沙箱 PATH 最前注入 node v22.23.2 / python 3.13.16，会覆盖本机真实的 v25.2.1 / 3.14.4；沙箱里一律用全路径调用，回报写解释器绝对路径。
- **K-18** 机器级 PATH 残留被分号切开的条目（如 `D:\Pro` + `ram Files\nodejs\`）：系统不受影响但排障误导；修 PATH 前先备份原文，机器级改动需管理员权限。
- **K-19** HBuilderX CLI `publish mp-weixin` 会把 `ZWXC-Star/manifest.json` 的 `mp-weixin.appid` 回写为 `null`；编译后立即 `git checkout -- ZWXC-Star/manifest.json` 还原，提交前核对该字段仍为 `wxec8fe618e6d870ab`。

### （二）新坑登记规则（强制）

1. **新坑当天登记（元规则）**：**任何任务遇到新的坑（含配置、构建、CI、契约、迁移、Git 流程），必须在当次任务内追加一条 K 编号记录到 `docs/02-进度&过程管理文档/踩坑记录.md`，附触发条件与 `文件:行号` 依据；只修不记视为未完成。**
2. **只增不删**：K 编号连续递增；已不成立的坑不删除，标注「已修复，保留供追溯」并给出依据。
3. **摘要同步**：新增或修订 K 条目时同批更新本节摘要，保持与台账一致。

### （三）开工前必读教训（按领域归档）

#### 协作与派活

- **「改动已在 main」必须给 commit SHA**：回报前用 `git log --oneline -N -- <路径>` 核对作者、时间与提交数；文档归档提交不等于代码提交（12-20 只推了 `docs/` 下的交接文档与原型，`ZWXC-Star/` 提交数为 0，导致误判线上未生效）。
- **派活任务书必须点明所用插件/技能与验证方式**；视觉一致性必须用浏览器实测截图对照原型，禁止只读源码猜样式。
- **跑不通即停**：缺依赖/缺浏览器内核时立即停手回报，不重试、不擅自下载安装；先报不受阻部分的结论。
- **同一 clone 禁止并发 git 操作**：一个会话在执行迁移、切分支、合并期间，其它会话不得 pull/commit；写 `main` 的合并任务同一时间只允许一个。

#### 前端与主题（C 端）

- **uvue（App 端）禁止关系选择器与 `:last-child` 等伪类**：会被静默丢弃并报 `Invalid selector`，一律用显式 class。
- **外壳禁止用 `flex: 1`**：`flex-basis: 0` 配合 `uni-view` 默认 `overflow: hidden` 会把内容裁成一屏，导致全站不能滚动；外壳必须用 `min-height: 100vh`。
- **tabbar 禁止逐页挂载**：统一在外壳渲染 + 路由解析高亮 + `placeholder` 防遮挡。
- **`common/request.ts` 的非关键请求必须显式 `toastError: false`**：默认 `toastError=true`，旧路径 404 且响应体是 HTML 时取不到 message 会弹通用「请求失败」；埋点与非关键请求必须显式关闭。
- **空态不等于故障**：库里 0 条时列表为空是正常空态，禁止用假数据填充，也不得把空态描述成接口报错。
- **禁止把占位内容放上生产 UI**（如「广告位·预留」「后端字段待补」）。

#### 构建与上线

- **线上「看着像旧版」先验三件事再下结论**：`curl -sI` 看 `Cache-Control`、比对线上与本地产物 SHA-256、检查站点根是否有残留旧包与 vhost `root` 指向；禁止先猜缓存。
- **`index.html` 必须 `Cache-Control: no-cache`**，`assets/` 才长缓存。
- **发版后必须校验线上 JS 含新版特征字符串**（旧接口名命中数应为 0、新结构 class 命中）并核对页面 chunk 哈希一致。
- **构建产物时间必须晚于源码最后改动**，否则等于把旧包传上线。
- **静态资源替换必须用 `rsync --delete`**，属主 `www:www`、目录 755、文件 644，不碰 `server/`、`admin/`。

#### 运维（宝塔 / OpenCloudOS）

- **宝塔 nginx 由 SysV 托管**：用 `/etc/init.d/nginx reload|restart`，不得用 systemctl 启停；php-fpm socket 为 `/tmp/php-cgi-82.sock`。
- **MySQL 5.7 不支持 `utf8mb4_0900_ai_ci`**，会阻断迁移。
- **phpMyAdmin 报 `SELECT command denied ... mysql.user`** 是宝塔用低权库账号登录所致：改 `auth_type=config` 直连 root，并把新口令同步进面板 `default.db`。
- **部署目录保持简单**（`server/` + `server_bak/`），禁止使用 `releases/server-<sha>` 这类结构。
- **服务必须配开机自启并真机重启一次验证**，不能只看进程在跑。
- **需要代理推送时用一次性参数** `git -c http.proxy=http://127.0.0.1:7890 -c http.version=HTTP/1.1`，不得写进全局配置。
