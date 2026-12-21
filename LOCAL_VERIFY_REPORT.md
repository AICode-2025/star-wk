# LOCAL_VERIFY_REPORT — 星辰微库 stage2/integration 本地运行验证

- 报告生成时间：2026-12-17 10:12（本机时间，收尾采集）
- 验证执行日期：2026-12-17
- 仓库：`AICode-2025/star-wk`（本地工作区 `f:\项目开发\STAR-WK`）
- 执行方式：只从远程拉取，**未 push、未合并、未改 main、未部署、未上传 VPS**

## 0. 基线说明（重要）

| 项 | 值 |
|---|---|
| 现分支 | `local-verify-fixes-20261217`（本地新建，含 1 个补丁提交 `b7e75f7`） |
| 验证基线 SHA | **`38155b109d2c49f8f9748868fc191d15c1ef19e6`**（`stage2/integration`，即本次任务指定的目标提交） |
| 与 `e39e6c7` 的关系 | **本地环境没有 `e39e6c7`**；`git rev-parse HEAD` 在打补丁前为 `38155b1…`。除「提交补丁」外的**全部步骤都在 `38155b1…` 上完成** |
| 补丁提交 | `b7e75f7`（父提交 `38155b1…`，仅在本地分支） |
| main | 仍为 `cba1d16bfb646d4b65807e516f81cac504a661a2`，未改动、未切换 |
| 契约版本 | `contracts/admin.yaml` = `0.5.0-stage2`、`openapi.yaml` = `1.5.0-stage2` |

`git status --short`（补丁提交前，实测）：

```text
 M server/database/migrations/20261216_0009_extend_job_item_for_import.sql
 M server/database/migrations/20261217_0012_extend_job_item_targets.sql
?? "docs/06-测试&验证标准文档/本地验证/"
?? server/config/route.php
```

> 说明：`docs/06-测试&验证标准文档/历史验收归档.md#本地验证20261217-stage2-integrationmd` 是本次验证的过程版报告，保留在工作区未提交；本文件（根目录 `LOCAL_VERIFY_REPORT.md`）为交付版。

## 1. 环境与数据

| 项 | 值 |
|---|---|
| OS / Shell | Windows / PowerShell 5 |
| PHP | 8.2.31（`D:\Program Files\php-8.2.31\php.exe`） |
| Composer | `php composer.phar`（`composer.bat` 为 0 字节不可执行） |
| MySQL | 8.4.9（`D:\Program Files\mysql-8.4.9`，127.0.0.1:3306） |
| Node | v25.2.1 |
| Python | 3.14.4 + PyYAML 6.0.3 |
| **数据库** | **`bxb_v2_verify`（独立测试库，35 张表）** |
| 连接过的库 | 仅 `bxb_v2_verify`；`SHOW DATABASES LIKE 'bxb%'` 只列出、**未连接**旧库 `bxb`；未连接任何生产/线上库 |
| 后端服务 | `php think run -H 127.0.0.1 -p 8899`（验证结束已停止） |
| 后台服务 | `npm run dev`（127.0.0.1:5173，`/adminapi` 代理到 8899；验证结束已停止） |
| 密钥 | `server/.env`、`admin/.env` 均被 `.gitignore` 忽略，未入库；本报告与补丁中不出现密码/token/证书，敏感项统一记为 `<已配置>` |

## 2. 执行步骤（命令 · 退出码 · 关键输出）

### 2.1 同步与基线确认

```text
git fetch origin                        退出码 0
git checkout stage2/integration         退出码 0
git pull --ff-only                      退出码 0（Already up to date.）
git rev-parse HEAD                      38155b109d2c49f8f9748868fc191d15c1ef19e6
git merge-base --is-ancestor 38155b1… HEAD   退出码 0（目标基线已在 HEAD）
git status --porcelain                  空（工作区干净）
```

契约版本：`Select-String contracts\admin.yaml -Pattern "version:"` → `version: 0.5.0-stage2`；`openapi.yaml` → `version: 1.5.0-stage2`。

### 2.2 后端依赖

```text
cd server && php composer.phar install --no-interaction --no-progress
Verifying lock file contents can be installed on current platform.
Nothing to install, update or remove
退出码 0
```

### 2.3 空测试库迁移

```text
mysql: DROP DATABASE IF EXISTS bxb_v2_verify; CREATE DATABASE bxb_v2_verify …
退出码 0（仅测试库，任务已授权重建空库）

php think db:migrate
第一次：在 20261216_0009 失败（见 §5 F-1）        退出码 1
打补丁后：applied=13, skipped=0                   退出码 0
二次执行：applied=0, skipped=13                   退出码 0（幂等）
```

### 2.4 种子

```text
php think db:seed
首次：setting=5, admin_user=1, permission=24, role=3, role_permission=33 …   退出码 0
二次：全部 [skip]，计数不变                                                  退出码 0（幂等）
```

### 2.5 结构核对

```text
vip_plan：duration_value int NULL / duration_unit varchar(16) NULL /
          is_lifetime tinyint(1) NOT NULL DEFAULT 0 / duration_days int NULL（兼容）/ price decimal(10,2)
CHECK：chk_vip_plan_is_lifetime / _duration_unit / _duration_value / _duration_days / _price（5 条）
payment_record.status：varchar(16) NOT NULL DEFAULT 'pending'
schema_migrations：13
```

CHECK 生效性实测（非仅定义）：

```text
INSERT … is_lifetime=2              → 3819 Check constraint 'chk_vip_plan_is_lifetime' is violated.
INSERT … duration_unit='decade'     → 3819 Check constraint 'chk_vip_plan_duration_unit' is violated.
```

### 2.6 后端接口冒烟（`php think run` 起 8899）

脚本：`.tmp/verify-20261217/smoke_admin.php`、`smoke_admin2.php`、`smoke_ce.php`、`smoke_order.php`、`smoke_discount_quota.php`、`smoke_round.php`（均为只读调用 + 少量测试夹具，退出码 0）。

### 2.7 后台构建与页面

```text
cd admin && npm ci        退出码 0
cd admin && npm run build 退出码 0（仅警告：Some chunks are larger than 500 kB，index-*.js 1097 kB / gzip 362 kB）
npm run dev               5173 启动成功
```

页面检查通过 CDP 驱动无头 Edge（脚本 `.tmp/verify-20261217/cdp-admin.mjs`、`cdp-editor.mjs`，退出码 0），截图见 §4。

### 2.8 C 端

```text
D:\HBuilderX\cli.exe --help        → 未检测到已打开的HBuilder（未启动 HBuilderX）
D:\HBuilderX\cli.exe open          → 进程 PID 存在，等待 25s
D:\HBuilderX\cli.exe --help（重试）→ 仍报未检测到
等待 30s 后重试                    → 仍报未检测到（同一方案失败 2 次即停）
```

编译未执行；改为源码逐项核对（见 §3.4）。

### 2.9 静态验收

```text
python server/tests/membership_accept/static_acceptance_check.py   退出码 1 → 61 passed, 21 failed
python .tmp/verify-20261217/yaml_check.py                          退出码 0
   OK contracts/admin.yaml version=0.5.0-stage2 paths=68 schemas=199
   OK openapi.yaml version=1.5.0-stage2 paths=26 schemas=74
其余 13 个既有静态脚本逐个运行，结果见 §5 F-7（全部为脚本基线过期）
```

## 3. 期望 vs 实际（逐条）

### 3.1 会员设置 `/adminapi/settings/membership`

| # | 期望 | 实际 | 判定 |
|---|---|---|---|
| 1 | 默认 80 / 0 / false | `{"member_discount_percent":80,"monthly_free_quota":0,"free_quota_enabled":false,"version":1}` | 通过 |
| 2 | PATCH 成功且 version+1 | 200，version 1→2 | 通过 |
| 3 | 旧 expected_version → 409 | HTTP 409 `{"code":40902,"message":"配置版本不一致，请刷新后重试"}` | 通过 |
| 4 | 折扣 0 → 422 | 422 `{"code":40001,"message":"member_discount_percent 不能小于 1"}` | 通过 |
| 5 | 缺 confirm → 422 | 422 `敏感操作需要 confirm=true 二次确认` | 通过 |
| 6 | 审计 `setting.update` 含前后值 | `before={version:1,80,0,false} after={version:2,75,3,true}` | 通过 |

### 3.2 VIP 套餐 `/adminapi/membership-plans`

| # | 期望 | 实际 | 判定 |
|---|---|---|---|
| 7 | 月卡 2990 分 / 1 month | 201，`price_cents=2990`、`1 month`、兼容列 `duration_days=30` | 通过 |
| 8 | 年卡 19900 / 1 year | 201，兼容列 `365` | 通过 |
| 9 | 终身：周期列 null | 201，`duration_value/duration_unit/duration_days` 均 `null`，`is_lifetime=true` | 通过 |
| 10 | 仅传 `duration_days=30` 可兼容 | 201，归一为 `30 day` | 通过 |
| 11 | 编辑改价改周期 | 200，`3990` / `3 month` / 兼容列 `90` | 通过 |
| 12 | 详情 `GET /{id}` 返回单条 | 基线返回**列表**（F-2）；补丁后返回单条对象 | 基线失败 → 已修 |

### 3.3 C 端套餐 / 额度 / 订单 / 访问控制

| # | 期望 | 实际 | 判定 |
|---|---|---|---|
| 13 | 套餐含周期字段与 H5 支付引导 | 3 条，`duration_value/unit/is_lifetime` + `purchase_channels=["wechat_h5","alipay_wap"]` | 通过 |
| 14 | 额度启用 3 篇 | `monthly_free_quota=3, used=0, remaining=3, reset_at=2027-01-01T00:00:00+08:00` | 通过 |
| 15 | 额度关闭或 0 → 0/0/null | `0/0/0` 且 `reset_at=null` | 通过 |
| 16 | 8 折 0.01 元 | `amount_cents=1` | 通过 |
| 17 | 8 折 99.00 元 | `amount_cents=7920` | 通过 |
| 18 | 8 折 199.99 元 | `amount_cents=15999`，DB `order.amount=159.99` | 通过 |
| 19 | 非会员 99.00 / 100.00 | `9900` / `10000` | 通过 |
| 20 | 折扣随 setting 变化 | 折扣改 75% 后 199.99→14999、100.00→7500 | 通过 |
| 21 | 未解锁下载被拒 | 422 `{"code":42201,"message":"未解锁，请购买或开通会员"}` | 通过 |
| 22 | 未解锁详情不泄露 | 200，`has_entitlement=false`、`download_url=null`，无正文 | 通过 |
| 23 | 会员权益可访问 membership 资源 | `has_entitlement=true` | 通过 |
| 24 | `both` 资源无对应权益不放行 | `has_entitlement=false`（只认显式权益） | 通过 |
| 25 | 废弃开关接口存在即可 | `GET/PATCH …/membership-unlocks-all` 200；字段名为 `enabled`；PATCH 后 `version` 仍为 1（未递增），按「存在不判失败」记录 | 记录 |
| 26 | 无 setting.manage 权限被拒 | 内容编辑账号 GET → 403 `{"code":40301,"message":"无权限"}`；同时 resources 200 | 通过 |

### 3.4 后台页面（5173）

| # | 期望 | 实际 | 判定 |
|---|---|---|---|
| 27 | 登录成功 | 跳转 `/dashboard`，无错误提示 | 通过 |
| 28 | 会员设置回显 80 / 0 / 开关 / 版本 | 显示 80、0、开关状态、「版本 N」 | 通过 |
| 29 | 折扣 1–100 校验 | 填 0 后保存：`member_discount_percent 须为 1–100 的整数`，未发请求 | 通过 |
| 30 | 保存成功 | 提示「会员设置已保存」，版本 5→6 | 通过 |
| 31 | 套餐列表周期标签 | 6 行，显示 `3 个月` / `30 天` / `终身`，价格 `¥39.90`（元） | 通过 |
| 32 | 终身禁用周期 | 勾选「终身有效」后周期输入 `disabled=true` | 通过 |
| 33 | 无权限账号 | 菜单无「会员」模块；`/members/settings` 重定向 `/403`；`/members/plans` 无「新建套餐」、列表空 | 通过 |
| 34 | 保存时版本冲突页面提示 | 仅 API 层验证 409；页面未构造并发场景 | 未验证 |

### 3.5 C 端源码核对（编译未执行）

| # | 期望 | 实际（文件:行号） | 判定 |
|---|---|---|---|
| 35 | 周期标签按新字段渲染 | `ZWXC-Star/pages/vip/index.uvue:166`，缺失回退 `duration_days` | 通过 |
| 36 | 额度卡片按生效额度展示 | `pages/vip/index.uvue:35-51,263-269`，`monthly_free_quota>0` 才展示 | 通过 |
| 37 | 无试用 / 不自动续费文案 | `pages/vip/index.uvue:27,30,157` | 通过 |
| 38 | 支付引导（小程序仅微信、H5 微信+支付宝、iOS 小程序隐藏） | `platform/pay.ts:161-191,242-247` | 通过 |
| 39 | 素材详情 H5 非 JSAPI 点击只提示 | `pages/sucai/detail.uvue:544-545` | 通过 |
| 40 | 未解锁下载提示 | `pages/sucai/detail.uvue:481` | 通过 |
| 41 | 会员专区只出现 membership/both | `pages/member-zone/index.uvue:114` | 通过 |
| 42 | dev 环境指向本地后端 | `common/env.ts:11,28`（`dev` + `http://127.0.0.1:8899`） | 通过 |

## 4. 截图（绝对路径）

```text
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\01-login.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\02-dashboard.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\03-membership-settings.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\04-settings-validation.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\05-settings-saved.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\06-membership-plans.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\07-plan-create-dialog.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\08-plan-lifetime.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\09-editor-dashboard.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\10-editor-settings-denied.png
F:\项目开发\STAR-WK\.tmp\verify-20261217\screenshots\11-editor-plans.png
```

注：截图中套餐 3/4/5 名称为乱码，是本次用 PowerShell 造测试数据时的中文编码问题（GBK 写入），非产品缺陷；PHP 客户端新建的套餐 6 名称正常。

## 5. 失败项（命令 · 输出片段 · 文件:行号 · 最小复现）

### F-1（阻断）MySQL 8 迁移在 0009 中断

- 命令：`cd server && php think db:migrate` → 退出码 1
- 输出片段：

```text
[fail] 20261216_0009_extend_job_item_for_import
SQLSTATE[HY000]: General error: 1553 Cannot drop index 'uk_job_item_job_resource':
needed in a foreign key constraint
```

- 位置：[0009 迁移](file:///F:/项目开发/STAR-WK/server/database/migrations/20261216_0009_extend_job_item_for_import.sql) 第 4 节删唯一键处（补丁后为 84-94 行）；[0012 迁移](file:///F:/项目开发/STAR-WK/server/database/migrations/20261217_0012_extend_job_item_targets.sql) 第 4 节（补丁后 39-48 行）
- 最小复现：空库 → `php think db:migrate`（未打补丁）
- 结论：外键 `fk_job_item_job(job_id)` 依赖 `uk_job_item_job_resource`，MySQL 8 禁止删除外键唯一依赖索引（MariaDB POC 未暴露）
- 对应补丁：`server.patch`（D-1）

### F-2（阻断）集合路由前缀吞掉详情路由

- 命令：`curl http://127.0.0.1:8899/api/resources/1`（基线）→ 200 但返回列表
- 输出片段：`{"code":0,"data":{"list":[…],"total":N,"page":1,"page_size":…}}`
- 位置：[server/route/app.php](file:///F:/项目开发/STAR-WK/server/route/app.php) 集合路由先于详情路由注册（如 `:80` 与 `:82`）；`route_complete_match` 默认 false
- 影响：`GET /api/resources/<id>`、`/adminapi/membership-plans/<id>`、`/adminapi/resources/<id>/download-url`、`/adminapi/imports/<id>/items`、`/adminapi/batch-jobs/<id>` 全部中招
- 最小复现：空库起服务 → 上述任一路径请求
- 对应补丁：`server.patch`（D-2，新增 [server/config/route.php](file:///F:/项目开发/STAR-WK/server/config/route.php)）

### F-3（高，Windows 本地）文件缓存前缀含冒号导致下单 500

- 命令：`POST /api/orders {"biz_type":"resource","biz_id":1}` → HTTP 500 `50000 服务内部错误`
- 输出片段：

```text
file_put_contents(F:\…\server\runtime/cache/\xcwk:\4b\0721….php): Failed to open stream:
No such file or directory
```

- 位置：`server/.env.example:27` `CACHE_PREFIX=xcwk:`；框架 `vendor/topthink/framework/src/think/cache/driver/File.php:187`
- 最小复现：按 `.env.example` 复制 `.env`（保留 `CACHE_PREFIX=xcwk:`）→ Windows 下调用任何走缓存的接口
- 处置：本地 `.env` 改 `CACHE_PREFIX=xcwk_`（未入库，**未进入补丁**；产品侧建议在 file 驱动对前缀做文件名安全化）

### F-4（高，本地联调）跨域带凭据被浏览器拦截，后台登录报「网络异常」

- 命令：浏览器打开 `http://127.0.0.1:5173/login` 提交登录 → 页面提示「网络异常，请检查后端服务是否可用」
- 输出片段（预检 `OPTIONS /adminapi/auth/login`）：

```text
Access-Control-Allow-Origin: *
（无 Access-Control-Allow-Credentials）
```

- 位置：[admin/src/api/http.ts](file:///F:/项目开发/STAR-WK/admin/src/api/http.ts) 默认 base 回落 `http://127.0.0.1:8899`；[server/app/middleware/Cors.php](file:///F:/项目开发/STAR-WK/server/app/middleware/Cors.php) 在 `CORS_ALLOW_ORIGIN=*` 时返回 `*`
- 最小复现：不建 `admin/.env`，直接 `npm run dev` 后登录
- 处置：本地新建 `admin/.env` 设 `VITE_API_BASE=/adminapi` 走 vite 代理（未入库，**未进入补丁**）

### F-5（中）`membership_unlocks_all` 与 `resource_id=0` 通配残留

- 命令：`python server/tests/membership_accept/static_acceptance_check.py` → 21 项失败中的 12 项
- 位置：`contracts/admin.yaml`（8 处）、`openapi.yaml`（1 处及 `resource_id=0` 通配 1 处）、`server/route/app.php:146-147`、`server/app/service/SettingService.php:19,27`、`admin/src/types/membership.ts:78,80`、`admin/src/api/membership.ts:74,76,79,83`、`admin/src/api/mock.ts:321`；`contracts/admin.yaml` 仍 11 处 `resource_id=0`
- 说明：后端已标废弃且不参与判定；按任务口径「接口存在不判失败」，本项只记录，未改契约/未改测试脚本
- 对应补丁：**无**（需产品先拍板契约口径）

### F-6（中）C 端契约未暴露 `free_quota_enabled` / `member_discount_percent`

- 命令：同上静态脚本（另有 6 项失败）
- 位置：[openapi.yaml](file:///F:/项目开发/STAR-WK/openapi.yaml) 仅定义 4 个额度展示字段（`openapi.yaml:12,2029,2046-2061`）；[MembershipPlanService.php](file:///F:/项目开发/STAR-WK/server/app/service/MembershipPlanService.php) 只输出周期与价格（226-243 行）
- 判定：与验收文档 M-C08 口径不一致，但属**契约设计选择**（运行行为正确：关闭/0 时额度与剩余为 0、`reset_at=null`），归「待产品确认」，未改代码
- 对应补丁：无

### F-7（脚本基线过期，非产品缺陷）

`python server/tests/membership_accept/static_acceptance_check.py` 21 项失败中 9 项为脚本断言按旧字段名/旧版本：

```text
- 管理端契约存在除 unlocks-all 外的会员设置接口        → 实际 contracts/admin.yaml:2247 已存在
- config/membership.php 指向免费额度 setting key       → 实际 config/membership.php:27-31 已定义
- MembershipService 读取 setting 并提供 freeQuotaEnabled→ 实际 MembershipService.php:22-34 已改读 SettingService
- MembershipPlanService 响应已输出周期字段             → 运行态已输出
- admin/ZWXC-Star 前端类型「均对齐旧 duration_days」   → 两端口径已升级（否定式断言过期）
- 其余同类断言 4 项
```

其余 13 个既有脚本（逐个运行）：`p1b2b`、`p2_biji`、`p2_fix`、`p2_report`、`p2external` 全绿；`p1b2`(1)、`p1b2c`(1)、`p1b_accept`(10)、`p1b_p1fix`(4)、`p2import`(1)、`p2_batch_price`(2)、`p2_h5_alipay`(2)、`p2_search`(3) 的失败均为硬编码旧契约版本（`0.4.0-stage2` / `1.4.0-stage2`）或改动边界按错误基线做 `git diff`。**未修改任何断言让其变绿。**

### F-8（未执行）C 端编译

- 命令：`D:\HBuilderX\cli.exe --help` / `cli open` 后重试 → 两次均「未检测到已打开的HBuilder，请先执行 cli open 启动后再重试」
- 处置：失败 2 次即停，未继续试；改做源码核对（§3.5），编译结论按要求标「未执行」，不写通过

## 6. 补丁与失败项对应关系

| 补丁文件 | 目录 | 对应失败项 | 内容 | 行数 |
|---|---|---|---|---|
| `server.patch` | `server/` | F-1、F-2 | ① 0009/0012 删除旧唯一键前幂等补 `idx_job_item_job`；② 新增 `config/route.php` 开启 `route_complete_match` | +35 / -0 |
| `admin.patch` | `admin/` | 无 | 无产品代码改动（仅本地 `admin/.env`，被忽略，未入库） | 0 |
| `ZWXC-Star.patch` | `ZWXC-Star/` | 无 | 无代码改动（仅静态核对） | 0 |

```text
git diff --stat stage2/integration..HEAD -- server/
 server/config/route.php                                    |  8 ++++++++
 .../20261216_0009_extend_job_item_for_import.sql           | 14 ++++++++++++++
 .../20261217_0012_extend_job_item_targets.sql              | 13 +++++++++++++
 3 files changed, 35 insertions(+)

git diff --stat stage2/integration..HEAD -- admin/ ZWXC-Star/   → 空
```

补丁提交：`b7e75f7`，分支 `local-verify-fixes-20261217`（父 `38155b1…`）。**未 push、未合并、未动 main。**

## 7. 未验证项及原因

| 项 | 状态 | 原因 |
|---|---|---|
| C 端 H5 / 微信小程序编译 | 未执行 | HBuilderX CLI 两次报未检测到已打开实例（F-8） |
| C 端页面/真机走查 | 未执行 | 依赖编译产物 |
| `ZWXC-Star` tsc 类型检查 | 未执行 | 未安装 `node_modules`，`tsc` 不在 PATH |
| 后台保存时版本冲突的页面提示 | 仅 API 验证 | 未构造双标签并发；API 409/40902 已确认 |
| 8 折「不叠加活动价」 | N/A | 资源模型当前只有基础价（`OrderService.php:148`） |
| 免费额度领取/消耗/抵扣/清零/回退 | 未验证（按约定不验） | 规则未定（MEMBER-08） |
| 微信/支付宝支付、回调、对账、退款 | 未验证 | 无商户凭据，且不在本次范围 |
| COS 直传/签名下载 | 未验证 | `STORAGE_DRIVER=local`，无 COS 凭据 |
| Redis 相关边界 | 未验证 | 本地未起 Redis |

## 8. 安全与边界确认

- 报告与补丁中不含密码、token、证书内容；涉及处统一写 `<已配置>`
- `server/.env`、`admin/.env` 为本地文件，均被 `.gitignore` 忽略，**未入库**
- 仅使用独立测试库 `bxb_v2_verify`；未连接旧库 `bxb`、未连接任何生产库
- 未 push、未合并、未改 `main`、未部署、未上传 VPS
- 未修改只读区（`xcwk-server/`、旧库、原型目录、`.trae/attachments/`）、契约与测试脚本
- 验证结束后已停止：后端 8899、vite 5173、HBuilderX、两次 CDP 无头 Edge；上一轮遗留的 vite/esbuild 进程亦已清理
