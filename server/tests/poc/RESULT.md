# POC 独立结论（p0_poc）

> 基线：`main` `84dc7ea`（`merge: stage0/integration (015d9bf) -> main`）。
> 本文件只记录 POC 验证矩阵结论、证据出处与 `server/` 骨架复核；不修改业务代码、不修改根目录。
> 证据时间：2026-12-16（沿用既有证据，本轮未复跑）。

## 1. 本轮环境检查与复跑结论

**环境缺失，未复跑，沿用既有证据。**

实际检查命令与输出（本机沙箱，2026-12-16）：

| 检查项 | 命令 | 实际结果 | 退出码 |
|---|---|---|---|
| 工具链可用性 | `command -v php composer mysql node npm` | 仅输出 `/usr/local/bin/node`、`/usr/local/bin/npm`；`php`/`composer`/`mysql` 均未找到 | 非 0（缺失） |
| PHP 版本 | `php -v` | `command not found`（shell 报 127） | 127 |
| Composer 版本 | `composer --version` | 无输出（未安装） | 非 0 |
| MySQL 客户端 | `mysql --version` | 无输出（未安装） | 非 0 |
| PHP 依赖目录 | `ls -la server/` | 无 `vendor/`；`composer.lock` 存在但未安装依赖 | — |
| 数据库/Redis 服务 | 未探测（无 mysql 客户端与 PHP，无法执行 `db:migrate` 与 POC 脚本） | 未验证 | — |

因此本轮**未执行** `bash tests/poc/run_all.sh` 与 `php tests/acceptance.php`，也未安装任何重型依赖；以下矩阵的「实际结果/退出码」全部引用既有证据出处，不伪造本机复跑输出。

既有证据来源：
- `server/README.md:121-135`（POC 结论表与补充说明）；
- `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`（首轮 POC 失败与定位，BUG-02/P1-01）；
- `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`（第二轮干净环境 POC 复跑 PASS，P1 关闭）；
- `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`（迁移/种子幂等与 `verify_core12` 12/12）。

## 2. 验证矩阵

既有证据环境（第二轮复核，`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`）：空库 `bxb_v2_r2`；`server/.env` 由 `cp server/.env.example server/.env` 生成并仅填写数据库连接，`COS_*` 保持空值；PHP 8.2.36、Composer 2.8.8/2.9.2、MariaDB 11.8.9、Redis 8.0.2。依赖版本以 `server/composer.lock` 为准：`topthink/framework v8.1.4`、`topthink/think-orm v4.0.51`、`topthink/think-validate v3.0.7`、`topthink/think-queue v3.0.12`、`firebase/php-jwt v7.3.1`、`qcloud/cos-sdk-v5 v2.6.17`、`phpunit/phpunit 11.5.58`。

| # | 验证项 | 命令（cd server） | 预期 | 既有实际结果（未复跑） | 退出码 | 结论 | 证据出处 |
|---|---|---|---|---|---|---|---|
| 1 | 路由 + 中间件（request_id、统一响应、异常脱敏、CORS） | `php think run -H 127.0.0.1 -p 8899` + `curl /health` + `php tests/acceptance.php http://127.0.0.1:8899` | 路由可达；响应 `{code,message,data,request_id}`；`X-Request-Id` 与 body 一致；404/422/500 脱敏；CORS 预检 204 | `200 OK`；`验收汇总: 24 passed, 0 failed`（含 `/health`、`/api/ping`、`/adminapi/ping`、`/api/demo/validate`、`/api/demo/boom`） | 0 | PASS（沿用证据） | `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`、`:222-224`；`server/README.md:127` |
| 2 | 验证器 | `php tests/poc/poc_validate.php` | 合法数据通过；非法枚举/长度/区间拒绝；必填缺失拒绝并返回错误信息 | `验证器 POC: 3 passed, 0 failed`（README 摘要 3/3） | 0（脚本内 `pocSummary`：失败则 1） | PASS（沿用证据） | `server/README.md:128`；`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md` |
| 3 | ORM + 事务 | `php tests/poc/poc_orm_transaction.php` | `AdminUser` create/query/update 成功；唯一键冲突回滚无残留；提交后 2 条可见并清理 | `ORM + 事务 POC: 6 passed, 0 failed`（连接 MariaDB 11.8.9） | 0（脚本内：失败则 1） | PASS（沿用证据，限 MariaDB；真实 MySQL 8 未验证） | `server/README.md:129`；`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md` |
| 4 | 缓存 / 队列 | `php tests/poc/poc_cache_queue.php` | file/redis 缓存 set/get/delete；`think-queue` 推送 Redis 并 `queue:work redis --once` 消费成功 | `缓存 / 队列 POC: 6 passed, 0 failed`；任务返回 `{"message":"queue-ok"}` | 0（脚本内：失败则 1） | PASS（沿用证据） | `server/README.md:130`；`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md` |
| 5 | JWT 签发与校验 | `php tests/poc/poc_jwt.php` | HS256 三段式 token；sub/自定义 claims 保留；TTL 与配置一致（30 天）；篡改/错误密钥/过期均拒绝 | `JWT POC: 7 passed, 0 failed`；有效期 2592000s | 0（脚本内：失败则 1） | PASS（沿用证据） | `server/README.md:131`；`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md` |
| 6 | 存储 / OSS-COS SDK | `php tests/poc/poc_cos.php` | `LocalStorage` 读写删与 URL；COS SDK 类可加载；`CosStorage` 实现 `StorageInterface`；空 `COS_*` 回落本地占位并生成本地签名 URL（不连真实桶） | `存储 / COS POC: 8 passed, 0 failed`；本地生成含 `q-sign-algorithm=sha1`/`q-signature` 的签名 URL，未发起网络请求 | 0（修复后；首轮曾为 1） | PASS（沿用证据；真实桶未验证） | `server/README.md:132,135`；`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`（首轮 FAIL → P1-01）；`:202,222`（修复 `02d1b78` 后 PASS） |
| 7 | 核心 12 表迁移 + 种子 + 校验 | `php think db:migrate`（×2）→ `php think db:seed`（×2）→ `php tests/db/verify_core12.php` | 迁移/种子幂等；12 核心表 + `schema_migrations`；唯一键一致；无 `app_id/tenant_id`；种子二次执行不变 | 首次 `applied=2, skipped=0`，二次 `applied=0, skipped=2`；种子首次 `[apply]`、二次 `[skip]`；`核心 12 表校验: 12 passed, 0 failed` | 0 / 0 / 0 | PASS（沿用证据，限 MariaDB） | `server/README.md:118,133`；`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md` |
| 8 | 汇总入口 `run_all.sh` | `bash tests/poc/run_all.sh` | `db:migrate` 成功且 5 个 POC 脚本全通过 | 第二轮：`db:migrate applied=2, skipped=0`；`poc_validate 3/3`、`poc_jwt 7/7`、`poc_orm_transaction 6/6`、`poc_cache_queue 6/6`、`poc_cos 8/8`，总 30/30 | 0（首轮为 1，`poc_cos 7 passed, 1 failed`） | PASS（修复后沿用证据） | `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`（首轮 FAIL）、`:216-224,242`（第二轮 PASS，P1 关闭）；`server/tests/poc/run_all.sh:1-17` |

### 2.1 首轮失败与修复记录（必须保留，作为已知历史）

- 首轮按 README 标准流程 `cp .env.example .env` 后执行 `bash tests/poc/run_all.sh`，退出码 **1**：`poc_cos` 报 `[FAIL] COS 本地生成签名 URL（不连真实桶） — RuntimeException: COS 配置不完整：需要 region / secret_id / secret_key`，与当时 README 的 8/8 宣称不一致（BUG-02/P1-01，见 `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`）。
- 原因：`.env.example:44-48` 预置空 `COS_*` 键，`poc_cos.php` 旧实现用 `env('COS_REGION', ...)` 默认值；键存在且为空时返回空串，导致 `CosStorage::client()` 判定配置不完整抛错。
- 修复：提交 `02d1b78`（`fix(server): POC COS 空环境变量回落本地占位`）修改 `server/tests/poc/poc_cos.php`（当前 `:22-36` 用 `$envOr` 将空值视为未设置，回落本地占位凭据）并同步 `server/README.md`；第二轮干净环境复跑退出码 0、30/30，P1 关闭（`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`）。

### 2.2 本轮未验证 / 沿用证据即有的限制

- 真实 MySQL 8 实例下的迁移、种子、ORM/事务（仅 MariaDB 11.8.9 验证，见 `server/README.md:151-152`、`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`）。
- 真实 COS 桶上传/下载/删除/签名访问（POC 仅本地占位签名，`server/README.md:153`、`docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`）。
- 对象存储键名 `COS_*` 与文档 `OSS_*` 的最终口径（待决 P1A-12，`server/README.md:163`）。
- 其它阶段 0 未验证项（微信登录、微信支付、支付宝、得到大脑、飞书/夸克/LLM、检索/成本、生产部署与压测等）见 `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`，不属于本 POC 套件通过依据。

### 2.3 环境可用时的复跑步骤（供后续环境执行）

```bash
cd server
composer install
cp .env.example .env   # 仅填 DB_*；COS_* 保持空值
# 新建空库（本地）并确认 Redis 可用
php think db:migrate
bash tests/poc/run_all.sh
php tests/db/verify_core12.php
php think run -H 127.0.0.1 -p 8899 &
php tests/acceptance.php http://127.0.0.1:8899
```

## 3. `server/` 骨架复核（只记录，未改根目录）

### 3.1 关键目录/文件清单（`git ls-files server/` 现有跟踪文件 52 个，不含本文件）

| 目录/文件 | 现状 | 与规划/README 对照 |
|---|---|---|
| `server/app/api/controller/` | `Ping.php`、`Demo.php` | 与 README §2 一致 |
| `server/app/admin/controller/` | `Ping.php`（命名空间 `app\admin`） | **与 AGENTS/规划 `app/adminapi` 不一致，P0-13 待决，本轮未改** |
| `server/app/command/` | `DbMigrate.php`、`DbSeed.php`，并在 `config/console.php` 注册 | 一致 |
| `server/app/controller/` | `Health.php` | 一致 |
| `server/app/exception/`、`ExceptionHandle.php` | `BusinessException.php` + 全局异常处理 | 一致 |
| `server/app/job/` | `ExampleJob.php` | 一致 |
| `server/app/middleware/`、`app/middleware.php` | `RequestId.php`、`Cors.php`，全局注册 | 一致 |
| `server/app/model/` | `AdminUser.php` | 阶段 0 示例模型 |
| `server/app/service/` | `JwtService.php` | 一致 |
| `server/app/storage/` | `StorageInterface.php`、`LocalStorage.php`、`CosStorage.php` | 一致 |
| `server/app/support/` | `ApiResponse.php` | 一致 |
| `server/app/provider.php`、`service.php` | 存在 | 一致 |
| `server/config/` | `app/database/cache/queue/log/jwt/storage/console` 共 8 个 | 一致 |
| `server/database/migrations/` | `README.md`、`20261216_0001_create_schema_migrations.sql`、`20261216_0003_create_core_12_tables.sql` | 编号缺 0002（README 记原 `poc_item` 迁移已退役）；一致 |
| `server/database/seeds/` | 仅 `README.md`（种子逻辑在 `app/command/DbSeed.php`） | 记录：种子无独立 SQL/php 文件，靠命令实现；后续阶段需确认是否补独立种子脚本 |
| `server/public/` | `index.php`、`router.php` | 一致 |
| `server/route/` | `app.php`（5 条阶段 0 路由） | 一致 |
| `server/storage/app/local/` | `.gitkeep` | 一致 |
| `server/tests/` | `acceptance.php`、`bootstrap.php`、`db/verify_core12.php`、`poc/`（5 脚本 + `run_all.sh` + `lib.php` + 本文件） | 一致；`bootstrap.php` 需 `vendor/autoload.php`（当前无 `vendor/`） |
| 根文件 | `composer.json`、`composer.lock`、`.env.example`、`.gitignore`、`README.md`、`think` | 一致；README §2 未列 `route/` 与 `tests/bootstrap.php`（仅文档小缺口） |

缺口记录（不改根目录/不擅自补文件）：
1. `server/app/admin/` vs `server/app/adminapi/`：见 §4（P0-13）。
2. 无 `server/app/common/` 目录（规划/口径中出现过 `app/common`；阶段 0 未建，仅记录）。
3. `server/database/seeds/` 只有说明文档，无独立种子脚本文件；当前种子由 `app/command/DbSeed.php` 幂等实现。
4. `server/README.md` 的目录树未列出 `route/`、`tests/bootstrap.php` 与本文件；不影响运行。
5. 当前沙箱无 `vendor/`、`runtime/`、`.env`（均属不入库项）。

### 3.2 根目录是否清爽

- 仓库根 `ls -1A`：`admin/`、`AGENTS.md`、`contracts/`、`docs/`、`.git/`、`.gitignore`、`LICENSE`、`openapi.yaml`、`README.md`、`server/`、`ZWXC-Star/`（无 `.tmp/` 及临时文件；`.tmp/` 已被根 `.gitignore` 覆盖）。
- `git status --short` 干净（本文件写入前）；`git status --ignored --short` 无输出（本沙箱未生成忽略产物）。
- `git ls-files` 对禁止入库产物扫描：仅命中 `admin/.env.example`、`server/.env.example`（占位示例），无真实 `.env`、证书、`vendor/`、`node_modules/`、`dist/`、`runtime/`、`unpackage/`。

### 3.3 `.gitignore` 覆盖核对

| 项 | 根 `.gitignore` | `server/.gitignore` | 结论 |
|---|---|---|---|
| `vendor/` | 第 10 行 `vendor/` | 第 1 行 `/vendor/` | 覆盖 |
| `node_modules/` | 第 11 行 `node_modules/` | 未列 | 根覆盖；`server/` 单独成库时会缺，记录不修改 |
| `.env` / `.env.*` | 第 35-37 行 `.env`、`.env.*`、`!.env.example` | 第 2-4 行 `/.env`、`/.env.*`、`!/.env.example` | 覆盖 |
| 证书/密钥（`.pem/.key/.p12/.pfx/.crt/.cer/.jks/.keystore/id_rsa*` 等） | 第 38-49 行 | 未列 | 根覆盖；`server/` 单独成库时会缺，记录不修改 |
| 日志/运行时 | 第 21-27 行 `*.log`、`logs/`、`runtime/` 等；`.tmp/` 第 23 行 | 第 5 行 `/runtime/`；未列 `*.log`/`logs/` | 根覆盖；`server/` 单独成库时 `*.log`/`logs/` 缺，记录不修改 |
| `server` 本地存储/缓存 | — | 第 6-8 行 `/storage/app/local/*`、`!.gitkeep`、`.phpunit.result.cache` | 覆盖 |

### 3.4 骨架复核结论

- 阶段 0 骨架目录/文件与 `server/README.md` §2 基本吻合，根目录清爽，禁止入库项均未入库。
- 发现的缺口仅为上述 5 项记录（主要是 `app/admin` 命名待决、`seeds/` 无独立脚本、`server/.gitignore` 依赖根 `.gitignore` 兜底、README 目录树小缺口、缺 `app/common`），**本轮均未改动**。

## 4. P0-13 命名差异记录（不修改，待用户/架构拍板）

- 现状：`server/app/admin/controller/Ping.php` 存在（命名空间 `app\admin`），`server/app/adminapi/` **不存在**；`server/route/app.php` 路由为 `Route::get('adminapi/ping', '\app\admin\controller\Ping@index')`，对外前缀已统一 `/adminapi`；PSR-4 映射 `"app\\": "app/"`（`server/composer.json:22-24`）。
- 待决出处：`docs/02-进度&过程管理文档/待决事项.md:39`（P0-13，阻塞 0）；差异亦见 `docs/06-测试&验证标准文档/历史验收归档.md#阶段0验收报告md`。
- 待决选项（按 `待决事项.md:39`）：
  - A. 统一为 `server/app/adminapi`（调目录/命名空间/路由/README）；
  - B. 保留 `app/admin` 并修订规划 §15/AGENTS；
  - C. 两目录并存或互为别名（不推荐）。
- 本轮处理：**保持 `app/admin` 现状，不创建 `app/adminapi`，不改路由与命名空间**；待 P0-13 拍板后在 1A 业务开发前统一。
