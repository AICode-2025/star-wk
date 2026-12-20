# 星辰微库（star-wk）

星辰微库是一个知识付费资料库，提供素材 / 资源、资讯 / 周报等内容，支持会员与单篇付费；一套内容多端分发（小程序 / H5 / App / WEB SEO），管理后台为内容运营工作台。

## 目录结构

| 路径 | 说明 |
|---|---|
| `server/` | 新后端：PHP 8.2 + ThinkPHP 8.1.x + MySQL 8；C 端 `/api`、管理端 `/adminapi`；迁移与种子在 `server/database/` |
| `admin/` | 管理后台 SPA：Vue 3 + Vite + TypeScript + Pinia + Vue Router + Element Plus |
| `web/` | WEB SEO/GEO 发布出口（D-028）：Nuxt 3 SSG，独立站点，PC 布局不与 H5 共用底部导航 |
| `ZWXC-Star/` | C 端：uni-app x（蒸汽模式 / uvue），一套代码支持 APP / H5 / 小程序，保留布局与视觉风格 |
| `contracts/` | 管理端契约 `contracts/admin.yaml` 与数据库 DDL 汇总真源 `contracts/db/core-12.sql`（文件名沿用） |
| `openapi.yaml` | C 端接口契约真源 |
| `docs/` | 项目文档，固定 10 个一级分类；导航见 [`docs/README.md`](docs/README.md) |
| `scripts/`、`deploy/` | 本地检查 / 发布脚本与手动发布清单（不自动部署） |
| `AGENTS.md` | 项目 AI 开发规则、数据与契约纪律、分支模型（最高优先级入口） |

## 技术栈与版本

- 后端：PHP 8.2 + ThinkPHP 8.1.x（`topthink/framework`）+ MySQL 8；Composer 2；POC 不通过时按 D-016 回退 ThinkPHP 6.1.x。
- 管理后台：Node.js 22 + npm 10；Vue 3.5 + Vite 6 + TypeScript 5.7（strict）+ Pinia 2 + Vue Router 4 + Element Plus 2.9。
- C 端：uni-app x（蒸汽模式，兼容 VDOM）+ TypeScript 5.7 + Pinia 2；HBuilderX 构建（三端编译）；`ZWXC-Star/` 提供 `npm run typecheck`。
- WEB：Node.js 22 + Nuxt 3.16（SSG 静态生成）。
- 契约版本：以 `openapi.yaml`、`contracts/admin.yaml` 文件头 `info.version` 为准；数据库现状以 `server/database/migrations/` 实际文件为准（MySQL 8，库名 `bxb_v2`，无表前缀）。
- 支付：微信支付 API v3 + 支付宝按端分期；存储：COS 私有桶 + CDN（应用机只存 key、签名 URL 下载）；检索：MySQL 全文（ngram）+ `resource_meta_index`。

## 本地运行

### 后端（`server/`）

前置：PHP 8.2（`pdo_mysql`、`mbstring`、`curl`、`openssl`、`fileinfo` 等扩展）、Composer 2、MySQL 8。

```bash
cd server
composer install
cp .env.example .env      # 填写数据库等配置；.env 不入库、不提交密钥
php think db:migrate      # 幂等执行 database/migrations 并登记 schema_migrations
php think db:seed         # 幂等写入种子数据（首次超管密码见 DbSeed 输出）
php think run -H 127.0.0.1 -p 8899
```

- 迁移与种子说明见 [`server/database/migrations/README.md`](server/database/migrations/README.md)、[`server/database/seeds/README.md`](server/database/seeds/README.md)。
- 常用命令：`db:migrate`、`db:seed`、`audit:archive`、`pay:reconcile`、`finance:reconcile`、`import:run`、`compliance:rescan`、`netdisk:check`、`attribution:cleanup`。
- 健康检查与基础验收：`GET http://127.0.0.1:8899/health`；`php tests/db/verify_core12.php`；`php tests/acceptance.php http://127.0.0.1:8899`。
- 更细的目录与约定见 [`server/README.md`](server/README.md)。

### 管理后台（`admin/`）

```bash
cd admin
npm install
npm run dev                # http://127.0.0.1:5173，/adminapi 代理到 127.0.0.1:8899
npm run type-check
npm run build              # 产物 admin/dist/（不入库）
npm run preview
```

默认请求真实 `/adminapi`（基址由 `VITE_API_BASE` 配置）；`admin/src/api/links.ts`、`admin/src/api/import.ts` 仍为本地 Mock（后端接口待实现，已被外链巡检与导入页面引用，后续替换为 `request()`），其余接口走真实 API。环境变量见 `admin/.env.example`，说明见 [`admin/README.md`](admin/README.md)。

### C 端（`ZWXC-Star/`）

用 HBuilderX 打开 `ZWXC-Star/` 运行 / 编译 APP、H5、微信小程序。本地联调将 `ZWXC-Star/common/env.ts` 的 `ENV` 切为 `dev`，发布前切回 `prod`；平台差异只在 `ZWXC-Star/platform/` 与 `ZWXC-Star/common/` 内处理。类型检查：

```bash
cd ZWXC-Star
npm install
npm run typecheck
```

### WEB（`web/`）

```bash
cd web
cp .env.example .env       # 配置 NUXT_PUBLIC_API_BASE / SITE_URL / 站点名称等
npm install
npm run dev                # 本地预览
npm run generate           # SSG 静态生成
npm run build              # 服务端/混合构建（按需）
```

方案与页面口径见 [`ADR-D-028-WEB-SEO-GEO发布出口.md`](docs/02-进度&过程管理文档/ADR-D-028-WEB-SEO-GEO发布出口.md)。

## 契约

契约优先：先改契约并递增 `info.version`，再实现后端与前端；字段、错误码、枚举以 yaml 为准，前端不得猜字段。

- C 端契约：[`openapi.yaml`](openapi.yaml)（`/api`，JWT，`Authorization: <token>`）。
- 管理端契约：[`contracts/admin.yaml`](contracts/admin.yaml)（`/adminapi`，Session + CSRF）；说明见 [`contracts/README.md`](contracts/README.md)。
- 数据库 DDL 汇总真源：[`contracts/db/core-12.sql`](contracts/db/core-12.sql)（文件名沿用）；实际执行以 `server/database/migrations/` 为准。
- 统一响应：`{ "code": 0, "message": "ok", "data": {}, "request_id": "req_..." }`；分页 `page`/ `page_size`；接口金额整数分、库表 `decimal(10,2)`。
- 开发规范与接口约定：[`docs/05-开发文档/开发规范与接口约定.md`](docs/05-开发文档/开发规范与接口约定.md)。

## 规则与文档入口

- **开发规则（必读）**：[`AGENTS.md`](AGENTS.md)（目录边界、技术栈、数据与契约纪律、前端硬规则、协作流程、分支模型）。
- **文档导航**：[`docs/README.md`](docs/README.md)（按 10 类目录区分「现行口径」与「历史记录」）。
- 决策与待决：[`决策台账.md`](docs/02-进度&过程管理文档/决策台账.md)、[`待决事项.md`](docs/02-进度&过程管理文档/待决事项.md)。
- 新接手总览：[`新TRAE账号交接总览-20261218.md`](docs/05-开发文档/新TRAE账号交接总览-20261218.md) 与 [`本地与云端衔接手册.md`](docs/05-开发文档/本地与云端衔接手册.md)。

## 分支与发布

- `main` 是唯一长驻分支，同时是主干与发布分支；分支口径以 D-045 为准：短期分支 + `--no-ff` 合入，禁止 `--ff-only`、squash、rebase 合入；从 `main` 开短期 `feature/*`、`fix/*`、`docs/*`、`test/*` 分支，完成后由运维合入并删除。
- 仍禁止 force push/改写已推送历史、禁止把工作分支推成第二条主干或并行集成分支。
- 发布在 `main` 上打 `vX.Y.Z` 附注 tag 标记。
- 本地发布前检查：`scripts/publish.sh --mode check`（只检查 / 构建，不部署、不上传、不推送）；发布步骤见 [`deploy/RELEASE_CHECKLIST.md`](deploy/RELEASE_CHECKLIST.md)、[`docs/07-运维&上线交付文档/发布与运维手册.md`](docs/07-运维&上线交付文档/发布与运维手册.md) 与 [`发布清单与运行手册.md`](docs/07-运维&上线交付文档/发布清单与运行手册.md)。
