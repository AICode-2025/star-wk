# 星辰微库 · 后端 `server/`

> 技术栈：PHP 8.2 + ThinkPHP 8.1.x（`topthink/framework`）+ MySQL 8（库名 `bxb_v2`，无表前缀）。旧 `xcwk-server/` 只读参考，不改造、不迁移；新库为空库 + 种子 + 幂等迁移。

## 1. 目录结构

```text
server/
├─ app/
│  ├─ api/controller/        # C 端控制器（/api）
│  ├─ admin/controller/      # 管理端控制器（/adminapi；目标路径 app/adminapi 见待决 P0-13）
│  ├─ command/               # db:migrate、db:seed、audit:archive、pay:reconcile、finance:reconcile、import:run、compliance:rescan、netdisk:check、attribution:cleanup
│  ├─ controller/            # 健康检查等公共控制器
│  ├─ service/               # 领域服务
│  ├─ model/                 # ORM 模型
│  ├─ payment/               # 支付 Provider（微信/支付宝）
│  ├─ job/                   # 队列任务
│  ├─ middleware/            # RequestId、CORS、限流、鉴权等
│  ├─ storage/               # 存储抽象（Local / COS）
│  ├─ support/               # 统一响应与工具
│  ├─ ExceptionHandle.php    # 统一异常处理（脱敏）
│  └─ middleware.php / provider.php / service.php
├─ config/                   # app/database/cache/queue/log/jwt/storage 等配置
├─ database/
│  ├─ migrations/            # 按日期编号的幂等迁移（登记 schema_migrations）
│  └─ seeds/                 # 种子说明（由 php think db:seed 执行）
├─ public/                   # index.php / router.php
├─ route/app.php             # 路由定义（/api、/adminapi、/health）
├─ tests/                    # 静态验收脚本、HTTP/DB 验收与单元测试
├─ .env.example              # 环境变量占位（无真实密钥）
├─ composer.json / composer.lock
└─ README.md
```

## 2. 安装与运行

```bash
cd server
composer install
cp .env.example .env
# 填写 DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASS、APP_KEY、JWT_SECRET（≥32 字节）等；禁止提交 .env

php think db:migrate        # 幂等执行 database/migrations
php think db:seed           # 幂等写入种子（首次创建超管账号时未配置 SEED_ADMIN_PASSWORD 则随机生成并仅打印一次）
php think run -H 127.0.0.1 -p 8899
```

常用校验 / 命令：

```bash
php tests/db/verify_core12.php                          # 核心表结构与唯一键校验
php tests/acceptance.php http://127.0.0.1:8899         # 基础 HTTP 验收（需先启动服务）
php think pay:reconcile                                  # 支付对账（写 pay_reconcile_diff）
php think finance:reconcile                              # 资金/分润对账
php think audit:archive                                  # 审计日志按月归档（默认 dry-run）
php think netdisk:check                                  # 网盘链接失效检测
```

## 3. 契约与实现约定

- 契约真源：C 端 `openapi.yaml`（`/api`）、管理端 `contracts/admin.yaml`（`/adminapi`）；版本以文件头 `info.version` 为准，先改契约并递增版本再实现。
- 统一响应 `{code,message,data,request_id}`；分页 `page`/ `page_size`；接口金额用整数分，库表用 `decimal(10,2)`。
- 迁移放 `server/database/migrations/`，必须幂等（`CREATE TABLE IF NOT EXISTS`、条件更新等）并登记 `schema_migrations`；自动流程禁止 `DROP`/`TRUNCATE`。DDL 汇总真源为 `contracts/db/core-12.sql`（文件名沿用）。
- 种子执行入口 `php think db:seed`（`app/command/DbSeed.php`），只补缺不覆盖；说明见 `server/database/seeds/README.md`。
- 鉴权：C 端 JWT（`Authorization: <token>`，无 `Bearer` 前缀）；管理端 Session + CSRF；RBAC 权限码以 `contracts/admin.yaml` 为准；敏感操作二次确认并写 `audit_log`。
- 密钥、证书只进 `.env` 或 Vault，不入库、不入文档/日志；临时产物放仓库根 `.tmp/<任务名>/`。

## 4. 文档入口

- 开发规范与接口约定：`docs/05-开发文档/开发规范与接口约定.md`
- 决策台账：`docs/02-进度&过程管理文档/决策台账.md`；待决事项：`docs/02-进度&过程管理文档/待决事项.md`
- 数据库与架构：`docs/04-架构&技术设计文档/`（总体架构、ERD、数据字典、状态机）
- 项目规则：根 `AGENTS.md`；文档导航：`docs/README.md`
