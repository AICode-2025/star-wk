# 接口契约目录（contracts）

> 契约优先：先改契约并递增版本 → 后端实现 → 前端对齐（`docs/05-开发文档/开发规范与接口约定.md` §1）。

## 1. 契约文件清单

| 文件 | 范围 | OpenAPI | 当前版本 | 状态 |
|---|---|---|---|---|
| `contracts/admin.yaml` | 管理后台接口 `/adminapi/*`（Session + CSRF） | 3.0.3 | `1.0.0` | 管理端接口契约；127 path / 164 operation；未冻结 |
| `../openapi.yaml` | C 端对外 API `/api/*`（JWT） | 3.1.0 | `1.0.1` | C 端接口契约；45 path / 52 operation；未冻结 |

> DDL 口径：`contracts/db/core-12.sql` 为结构设计说明，不参与建库；结构与 `server/database/migrations/` 不一致时，以 migrations 为唯一真源（当前迁移合计 60 张业务表，另含 `schema_migrations` 系统表）。

`contracts/admin.yaml` 当前覆盖 164 个 operation：Auth/Admin/RBAC、Resource（CRUD + 发布/下架/侵权/批量改价/导入）、Category/Tag（含小程序可见性 `mp_visible` 与资讯分类/标签 `article-categories`/`article-tags`）、Upload、Audit、Payment（支付配置与退款）、Entitlement、Setting（含广告位配置 `/settings/ad-slots`）、MembershipPlan、Order、Reconcile（差异/重试/任务）、Link（巡检/白名单/签名跳转）、NetdiskCheck（网盘检测任务/结果/重检/标记处理，复用 `link.manage`）、Biji（得到大脑只读导入与素材转资讯草稿）、Article/Weekly（资讯列表/详情/创建/更新/Markdown 预览/发布/下线、周报列表）、PublishJob（内容手动发布：素材/资讯/周报批量发布/下线、任务列表/详情与失败重试，复用 `job/job_item` 与既有发布权限码）、Report（概览/趋势/导出/日报）、Attribution（归因汇总/按来源分组/下钻订单，复用 `report.view`）、Ad（广告事件汇总/明细分页/CSV 导出，复用 `report.view`）、Withdraw（提现审核/打款）、Rebate（分润明细/汇总）、Copyright（版权投诉工单）、Compliance（规则 CRUD、扫描、灰区放行、重扫、状态列表）、Topic（专题/合集草稿/更新/关联内容替换/发布/下线）、UserBehavior（收藏/浏览历史/下载记录只读查询，复用 `report.view`）。

`openapi.yaml` 当前覆盖 52 个 operation：资源列表/详情/下载、搜索、分类/标签、微信登录（小程序与 H5 网页授权）、会员计划、订单与支付、外链签发、提现、版权投诉、资讯/周报、流量来源归因、广告位配置与事件上报、专题合集、收藏/浏览历史/下载记录等。

未定字段与未定规则以 `description` / `x-todo` 标注；每个 operation 以 `x-permission` 给出权限码占位（`TBD` 表示待 RBAC 权限码清单定稿）。

## 2. 版本与冻结规则

- 版本号遵循语义化版本（`docs/05-开发文档/开发规范与接口约定.md` §1）：
  - 破坏性变更升主版本；
  - 新增可选字段/接口升次版本；
  - 文案与示例修正升修订号；版本号只增不减。
- 当前管理端契约版本为 `1.0.0`，C 端契约版本为 `1.0.1`，均尚未冻结。
- 冻结后修改管理端契约必须同步更新：
  1. `contracts/admin.yaml` 的 `info.version`；
  2. 对应后端实现（`server/`）与后台前端类型（`admin/`）；
  3. PR 说明引用 ADR 编号与契约版本（`docs/05` §7）。
- 冻结前允许补充路径与字段；删除/改名已有字段、改变必填或响应结构须走 ADR 与用户确认。
- 与 C 端契约独立版本、独立递增；涉及同一业务字段（资源、金额、权益）时保持一致命名与单位口径，金额统一以整数分为准（字段名待评审）。

## 3. 与 `openapi.yaml` 的关系

- `openapi.yaml`（仓库根）是 **C 端接口唯一真源**，描述 `/api/*`，使用 `{code, message, data, request_id}` 统一响应与 JWT 鉴权（请求头 `Authorization: <token>`，无 `Bearer ` 前缀）。
- `contracts/admin.yaml` 是 **管理端接口契约**，描述 `/adminapi/*`，使用 `{code, message, data, request_id}` 统一响应、Session Cookie + CSRF 请求头、`code` 分段错误码。
- 两者共用业务数据模型（`resource`、`resource_asset`、`resource_category`、`resource_tag`、`payment_config`、`audit_log` 等）与金额/时间约定，但请求/响应包装、鉴权与错误码体系不同，不互相引用 `$ref`。

## 4. GEO 覆盖说明（仅文档，不改契约）

- `docs/02-进度&过程管理文档/ADR-D-031-国内大模型GEO覆盖矩阵.md` 将 15 家国内大模型纳入 GEO 范围，属于文档/设计口径扩展；**不改 `contracts/admin.yaml`、`openapi.yaml` 的路径、字段或错误码**。
- 现有 `SeoMeta`（`openapi.yaml`）与 `SeoProfile`（`contracts/admin.yaml`）字段已覆盖矩阵所需结构化数据（`seo_title`/`seo_description`/`summary`/`key_points`/`related_links`/`author_name`/`source_name`/`source_url`/`canonical_path`/`og_image_url`/`noindex`/`content_updated_at`）；`web/` 的 `robots.txt`/`sitemap.xml`/`llms.txt`/JSON-LD 直接消费现有契约与 `NUXT_PUBLIC_*` 配置，不需要新增契约字段。
- 待决 `GEO-01`~`GEO-04` 见 `docs/02-进度&过程管理文档/待决事项.md` §27；其中涉及外部账号/预算的动作不改变契约。

## 5. Lint 命令

使用 npmmirror registry，经 `npx` 执行（不向仓库写入依赖；临时缓存建议指向 `.tmp/`）：

```bash
npm_config_registry=https://registry.npmmirror.com npx --yes @redocly/cli@latest lint contracts/admin.yaml
```

可选替代校验（Swagger CLI）：

```bash
npm_config_registry=https://registry.npmmirror.com npx --yes @apidevtools/swagger-cli validate contracts/admin.yaml
```

验收口径：`0 error`（warning 需在交付说明中列出）。

## 6. 目录纪律

- 本目录只放契约与说明文件，不放临时文件、脚本输出与截图；临时产物统一放 `.tmp/`（已被 `.gitignore` 忽略）。
- 草案中的 `x-todo` 在对应评审后逐项消除，不在实现中静默猜测字段。

## 7. 变更记录

- 当前版本：管理端契约为 `1.0.0`，C 端契约为 `1.0.1`（草案，未冻结）。
