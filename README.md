# 星辰微库（star-wk）

星辰微库是一个知识付费资料库站点：提供素材 / 资源、资讯 / 周报等内容，支持会员与单篇付费，一套内容分发到微信小程序、H5、App 与 WEB 站点。

- **读者与用户**：在 H5、微信小程序、App 与 WEB 端浏览、搜索、购买与下载内容。
- **内容与运营人员**：在管理后台管理素材、资讯、会员、订单、发布渠道、合规与报表。
- **开发者**：本仓库包含后端、管理后台、C 端与 WEB 出口四个工程，以及契约、文档、验证与发布脚本。

## 组成与技术栈

| 组成 | 目录 | 技术栈 | 职责与入口 |
|---|---|---|---|
| 后端 | `server/` | PHP 8.2 + ThinkPHP 8.1.x + MySQL 8（库名 `bxb_v2`，无表前缀），Composer 2 | C 端 `/api`（JWT）、管理端 `/adminapi`（Session + CSRF）、健康检查 `/health`；迁移与种子在 `server/database/` |
| 管理后台 | `admin/` | Node.js 22 + Vue 3 + Vite 6 + TypeScript（strict）+ Pinia + Vue Router + Element Plus | 运营工作台 SPA，只调用 `/adminapi`；本地 dev server `http://127.0.0.1:5173`，代理 `/adminapi` 到 `127.0.0.1:8899` |
| C 端 | `ZWXC-Star/` | uni-app x（蒸汽模式 / uvue，兼容 VDOM）+ TypeScript + Pinia，HBuilderX 构建 | 一套代码承载 App / H5 / 微信小程序；平台差异封装在 `platform/` 与 `common/` |
| WEB 出口 | `web/` | Node.js 22 + Nuxt 3（SSG / 静态生成） | 面向搜索引擎与 AI 爬虫的独立公开站点，PC 布局不与 H5 共用底部导航 |
| 契约 | `openapi.yaml`、`contracts/` | OpenAPI | C 端 `/api` 契约在根 `openapi.yaml`；管理端 `/adminapi` 契约在 `contracts/admin.yaml` |

通用约定：统一响应 `{ code, message, data, request_id }`；分页 `page` / `page_size`；接口金额用整数分，库表金额用 `decimal(10,2)`。架构口径为微信支付 API v3 + 支付宝分端支付、COS 私有桶 + CDN 短时签名下载、MySQL 全文索引检索；真实外部依赖的验证状态见「当前状态与已知边界」。

## 目录结构

```text
.
├─ server/                 # 后端：app/（api、admin、service、model、command…）、config、database、route、tests、public
├─ admin/                  # 管理后台 SPA：src/api、src/types、src/views、src/stores、src/router、src/styles
├─ ZWXC-Star/              # C 端工程：pages、pagesSub、components、api、types、stores、platform、common
├─ web/                    # WEB SEO/GEO 出口：pages、layouts、components、modules、server、nuxt.config.ts
├─ contracts/              # 管理端契约 admin.yaml、契约说明 README.md、db/core-12.sql（只读结构设计说明）
├─ openapi.yaml            # C 端接口契约
├─ docs/                   # 项目文档，固定 10 个一级分类，导航见 docs/README.md
├─ scripts/                # 本地检查与手动发布脚本（publish.sh、verify-scripts.sh、check-secrets.sh）
├─ deploy/                 # 手动发布清单 RELEASE_CHECKLIST.md（不自动部署）
├─ tests/                  # 根级补充验收 / 静态检查脚本
├─ .github/workflows/      # CI：verify.yml
└─ AGENTS.md               # 开发规则、数据与契约纪律、分支模型（改代码前必读）
```

## 本地启动

### 后端（`server/`）

前置：PHP 8.2（启用 `pdo_mysql`、`mbstring`、`curl`、`openssl`、`dom`、`xml`、`fileinfo`、`bcmath` 等扩展）、Composer 2、MySQL 8。

```bash
cd server
composer install
cp .env.example .env          # 填写 DB_*、APP_KEY、JWT_SECRET（≥32 字节）等；.env 不入库
php think db:migrate          # 幂等执行 database/migrations 并登记 schema_migrations
php think db:seed             # 幂等写入种子；首次创建超管时密码生成规则见下
php think run -H 127.0.0.1 -p 8899
```

- 启动后健康检查：`GET http://127.0.0.1:8899/health`。
- `.env` 中注释统一使用 `;`，不要写 `#`（会导致配置解析失效）。
- 首次执行 `db:seed`：配置了 `SEED_ADMIN_PASSWORD` 则使用该值；未配置则随机生成并仅在首次创建时打印一次。种子可重复执行、只补缺不覆盖。
- 迁移与种子细节见 [`server/database/migrations/README.md`](server/database/migrations/README.md)、[`server/database/seeds/README.md`](server/database/seeds/README.md)。
- 其他命令：`php think audit:archive`、`pay:reconcile`、`finance:reconcile`、`import:run`、`compliance:rescan`、`netdisk:check`、`attribution:cleanup`。
- 目录与接口约定详见 [`server/README.md`](server/README.md)。

### 管理后台（`admin/`）

前置：Node.js 22、npm 10（`admin/.npmrc` 已指向 npmmirror registry）。

```bash
cd admin
cp .env.example .env          # VITE_API_BASE 默认 http://127.0.0.1:8899，请求层自动拼接 /adminapi
npm install
npm run dev                   # http://127.0.0.1:5173
npm run type-check            # vue-tsc --noEmit
npm run build                 # 产物 admin/dist/（不入库）
npm run preview               # http://127.0.0.1:4173
```

说明见 [`admin/README.md`](admin/README.md)。

### C 端（`ZWXC-Star/`）

前置：HBuilderX（用于运行与编译 H5 / 微信小程序 / App）。

- 用 HBuilderX 打开 `ZWXC-Star/` 运行或编译。
- 本地联调后端时，将 `ZWXC-Star/common/env.ts` 的 `ENV` 从 `'prod'` 切为 `'dev'`（指向 `http://127.0.0.1:8899/api`）；提交与发布前改回 `'prod'`。
- 平台差异（登录、支付、分享、权限等）只写在 `ZWXC-Star/platform/` 与 `ZWXC-Star/common/`，页面内不写端判断。

```bash
cd ZWXC-Star
npm install
npm run typecheck             # tsc --noEmit
npm run test:web              # 自动化测试（需本机 HBuilderX 与 jest）
npm run test:mp-weixin
```

测试启动器依赖 HBuilderX 安装目录（默认 `D:/HBuilderX`，可用环境变量 `HBUILDERX_HOME` 覆盖），说明见 `ZWXC-Star/test/uni-test-runner.js`。

### WEB（`web/`）

前置：Node.js 22。

```bash
cd web
cp .env.example .env          # 配置 NUXT_PUBLIC_API_BASE、NUXT_PUBLIC_SITE_URL、站点名称等
npm install
npm run dev                   # 本地开发预览
npm run generate              # SSG 静态生成
npm run build                 # 混合 / 服务端构建（按需）
```

方案与页面口径见 [`ADR-D-028-WEB-SEO-GEO发布出口.md`](docs/02-进度&过程管理文档/ADR-D-028-WEB-SEO-GEO发布出口.md)。

## 质量与验证

### CI（`.github/workflows/verify.yml`）

在 push 到 `main` 与 pull request 时触发，包含三个 job：

| Job | 负责什么 |
|---|---|
| `php-mysql-verify` | 在 PHP 8.2 + MySQL 8 服务容器中：`composer install`、`php -l` 检查 `server/app`、生成测试 `.env`、连续执行两次 `php think db:migrate` 校验幂等（第二次必须 `applied=0` 且无 `[apply]`/`[fail]`）、`php think db:seed`、SQL 断言（表、排序规则、生成列、唯一键、索引），并逐个运行列出的 PHP 单元测试（缺失文件跳过） |
| `contract-route-audit` | 运行 `server/tests/contract_route_audit.py`，对比 `openapi.yaml`、`contracts/admin.yaml` 与 `server/route/app.php` 的路由，按不变量断言（如控制器缺失必须为 0，允许的未实现/内部路由缺口） |
| `admin-build` | Node.js 22：`admin/` 下执行 `npm ci`、`npm run type-check`、`npm run build` |

C 端与 WEB 当前不在 CI 内，改动后需在本地按各自命令验证（`ZWXC-Star` 的 `npm run typecheck`、WEB 的 `npm run generate` 等）。

### 数据库结构

- `server/database/migrations/` 是数据库结构唯一真源；所有 schema 变更走迁移并登记 `schema_migrations`，脚本必须幂等，自动流程禁止 `DROP` / `TRUNCATE`。
- `contracts/db/core-12.sql` 只是只读的结构设计说明，不参与建库，也不承诺与迁移逐字一致；要建库请执行迁移。
- 结构漂移检查：`php server/tests/db/check_ddl_drift.php`（需已配置可连库的 `.env`）。

### 本地单测与检查

在 `server/` 下，CI 使用的用例都是独立 PHP 脚本，可按需单独执行：

```bash
cd server
php tests/db/verify_core12.php                         # 核心表结构与唯一键校验
php tests/acceptance.php http://127.0.0.1:8899        # 基础 HTTP 验收（需先启动后端）
php tests/upload/upload_unit.php                       # 单个单元测试示例
```

其他常用检查（在仓库根执行）：

```bash
python3 server/tests/contract_route_audit.py --format text   # 契约与路由对账
scripts/verify-scripts.sh                                    # 发布脚本自检 + 密钥扫描
npm_config_registry=https://registry.npmmirror.com npx --yes @redocly/cli@latest lint contracts/admin.yaml
```

- 契约与路由对账的读法与边界见 [`server/tests/README.md`](server/tests/README.md)。
- 契约 lint 命令与验收口径见 [`contracts/README.md`](contracts/README.md) §5。

### 发布前检查

```bash
scripts/publish.sh --mode check       # 只做本地静态 / 前置检查（默认模式）
scripts/publish.sh --mode dry-run     # 检查并打印将执行的命令与产物路径
scripts/publish.sh --mode build       # 仅本地构建 / 打包
```

脚本不部署、不执行数据库迁移、不上传、不推送、不云打包。手动发布步骤与门禁见 [`deploy/RELEASE_CHECKLIST.md`](deploy/RELEASE_CHECKLIST.md) 与 [`发布清单与运行手册.md`](docs/07-运维&上线交付文档/发布清单与运行手册.md)；生产发布必须取得明确同意。

## 契约与版本规则

契约优先：**先改契约并递增版本 → 后端实现 → 前端 `types/*.ts`、`api/*.ts` 对齐**。字段、错误码、枚举以 yaml 为准，前端不得猜字段；变更说明需引用决策编号与契约版本。

| 契约 | 范围 | 鉴权 |
|---|---|---|
| [`openapi.yaml`](openapi.yaml) | C 端 `/api/*` | JWT，请求头 `Authorization: <token>`（无 `Bearer` 前缀） |
| [`contracts/admin.yaml`](contracts/admin.yaml) | 管理端 `/adminapi/*` | Session Cookie + CSRF |

- 版本号以两份契约文件头的 `info.version` 为准，采用语义化版本：破坏性变更升主版本，新增可选字段 / 接口升次版本，文案与示例修正升修订号；版本号只增不减。
- 是否冻结、删除或改名已有字段等事项需先看决策台账与待决事项，并走 ADR 与用户确认；未定字段在契约中以 `description` / `x-todo` 标注。
- 契约说明、版本规则原文与 lint 命令见 [`contracts/README.md`](contracts/README.md)；统一响应、错误码、分页、鉴权、幂等与迁移约定见 [`docs/05-开发文档/开发规范与接口约定.md`](docs/05-开发文档/开发规范与接口约定.md)。

## 当前状态与已知边界

项目仍在开发与验证阶段，尚未上线。以下边界会随开发推进变化，以决策台账与待决事项为准：

- **外部依赖验证延后**：真实微信 / 支付宝支付、真实 COS 桶与真实生产启动检查尚未接入验证，按 D-048 延后到上线运营前补跑；开发期使用本地存储驱动（`STORAGE_DRIVER=local`）与 mock 开关（`PAYMENT_MOCK_ENABLED`、`WECHAT_MINI_MOCK` 等）。延后不等于豁免，上线前必须完成真实验证与生产配置。
- **业务数值默认留空**：签到积分、推广返佣比例、作者分成、提现门槛等业务数值统一走后台配置（`BusinessParams` 闭集，默认 `null`），未配置时相关字段返回 `null`、不生成积分或资金流水，无法进行的路径返回 `422/42218`；上线前必须完成配置。
- **C 端仍在完善**：C 端遗留问题按 D-049 整批挂起，待 C 端开发完成后统一重扫处理；C 端当前未纳入 CI，H5 微信登录等能力依赖公众号等外部配置。
- **契约先行、部分端点待实现**：契约中的部分路径尚在实现中；契约/路由对账按不变量允许「契约有、路由无」的合理缺口存在。
- **WEB 配置待定**：正式域名、OG 模板、爬虫策略等占位项（WEB-01~WEB-06）待拍板，`web/.env.example` 中为占位默认值。
- **不自动发布**：仓库脚本不执行部署、上传、推送或生产迁移；发布由人工按清单操作并保留审批。

## 规则与文档入口

- **开发规则（改代码前必读）**：[`AGENTS.md`](AGENTS.md)（目录边界、技术栈、数据与契约纪律、前端硬规则、分支模型）。
- **文档导航**：[`docs/README.md`](docs/README.md)。
- **决策与待决**：[`决策台账.md`](docs/02-进度&过程管理文档/决策台账.md)、[`待决事项.md`](docs/02-进度&过程管理文档/待决事项.md)。
- **新接手总览**：[`交接总览.md`](docs/05-开发文档/交接总览.md) 与 [`本地与云端衔接手册.md`](docs/05-开发文档/本地与云端衔接手册.md)。
- **上线配置**：[`上线配置清单.md`](docs/07-运维&上线交付文档/上线配置清单.md)、[`发布清单与运行手册.md`](docs/07-运维&上线交付文档/发布清单与运行手册.md)。
