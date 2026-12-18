# 本地运行验证报告 · 阶段 2 集成基线（2026-12-17）

> **分支口径（D-029）**：历史上曾按阶段使用集成分支口径，已于 D-029 废弃；现行 `main` 为唯一长驻主干与发布分支，开发从 `main` 开短期分支，发布以 tag（`vX.Y.Z`）标记。以下历史记录保留决策事实，不改写。

> 验证人：本地验证 Agent（只拉取、不 push、不合并、不改 main、不部署）
> 仓库：`AICode-2025/star-wk`；基线提交：以 `git rev-parse origin/main` 为准（历史验证记录）
> 说明：本次在本地临时验证分支上带 3 处最小补丁验证（见 §7），所有结论均给出命令输出或「文件:行号」。

## 1. 结论摘要

| 范围 | 结论 | 证据 |
|---|---|---|
| 代码基线 | HEAD 与目标基线一致；两份契约版本正确 | `git rev-parse HEAD` 与目标基线一致（历史值已不可解析）；`admin.yaml` `version: 0.5.0-stage2`；`openapi.yaml` `version: 1.5.0-stage2` |
| 后端依赖 | `composer install` 退出码 0（Nothing to install） | §3.1 |
| 空库迁移 | **基线失败**：MySQL 8.4.9 在 `0009` 因外键索引被删报 1553；补最小索引后 13 条全部 apply，二次执行全 skip | §3.2、缺陷 D-1 |
| 结构核对 | `vip_plan` 周期三列存在；5 个 CHECK **实测拦截**非法值；`payment_record.status` 默认 `pending`；`schema_migrations`13 条 | §3.3 |
| 会员设置接口 | 默认 80 / 0 / false；PATCH 200 且 version+1；旧 version → 409/40902；1–100 校验 422；`confirm` 必填 422；审计 `setting.update` 前后值齐全 | §4.1 |
| VIP 套餐 | 月/年/终身均可建；元↔分换算正确；`duration_days` 兼容可用；终身周期列为 null | §4.2 |
| 订单 8 折 | 0.01→1 分、99.00→7920 分、199.99→15999 分；非会员 9900；折扣随 setting 生效（75% 时 14999） | §4.4 |
| 免费额度 | `free_quota_enabled=false` 或额度 0 → 额度/剩余 0、`reset_at=null` | §4.5 |
| 访问控制 | 未解锁下载 422/42201；详情不返回下载地址/正文；`membership`/`both` 依显式权益判定 | §4.6 |
| 后台 admin | `npm ci`、`npm run build` 退出码 0（仅 chunk>500kB 警告）；登录/设置/校验/保存/套餐/无权限表现均实测通过 | §5 |
| C 端 | 源码静态符合要求（周期标签、8 折、额度卡片、无试用/不自动续费、支付引导、会员专区过滤）；**H5 编译未执行**（HBuilderX CLI 未检测到实例，两次失败即停） | §6 |
| 静态验收 | `static_acceptance_check.py`**61 passed / 21 failed**（与预期基线一致）；失败已分「产品缺口 12 项 / 脚本基线过期 9 项」 | §8 |
| 缺陷 | 阻断级 2（D-1 迁移、D-2 路由前缀吞详情）、高 2（D-3 Windows 文件缓存前缀、D-4 跨域带凭据登录）、中 1（D-5 废弃开关/通配契约残留） | §7 |

## 2. 环境与操作前置

| 项 | 值 |
|---|---|
| OS / Shell | Windows / PowerShell 5 |
| PHP | 8.2.31（`D:\Program Files\php-8.2.31\php.exe`），扩展含 pdo_mysql/openssl/mbstring/curl/bcmath/zip；**无 fileinfo/intl/gd**（composer.json 未要求） |
| Composer | `composer.phar`（`composer.bat` 为 0 字节不可执行，改用 `php composer.phar`） |
| MySQL | 8.4.9（服务 `MySQL849`，127.0.0.1:3306），`sql_mode` 含 `STRICT_TRANS_TABLES,ONLY_FULL_GROUP_BY` |
| Node | v25.2.1（`D:\Program Files\nodejs`） |
| Python | 3.14.4 + PyYAML 6.0.3 |
| HBuilderX | 已安装（`D:\HBuilderX`），CLI 不可用（见 §6） |
| 数据库 | **`bxb_v2_verify`（独立测试库）**；未连接旧库 `bxb`、未连接任何线上库 |
| 后端进程 | `php think run -H 127.0.0.1 -p 8899` |
| 后台进程 | `npm run dev`（127.0.0.1:5173，`/adminapi` 代理到 8899） |

安全边界：`.env` 与密钥未写入仓库、未出现在本报告；`server/.env`、`admin/.env` 均被 `.gitignore` 忽略。

## 3. 后端

### 3.1 依赖

```text
cd server && php composer.phar install --no-interaction --no-progress
Installing dependencies from lock file (including require-dev)
Verifying lock file contents can be installed on current platform.
Nothing to install, update or remove
EXIT=0
```

### 3.2 空库迁移（基线失败 → 补丁后通过）

空库重建：`DROP DATABASE IF EXISTS bxb_v2_verify; CREATE DATABASE bxb_v2_verify DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;`（仅测试库；用户已授权重建空库）

**基线（未打补丁）实测**：

```text
[apply] 20261216_0001_create_schema_migrations
... 0003 ~ 0008 apply
[fail] 20261216_0009_extend_job_item_for_import:
SQLSTATE[HY000]: General error: 1553 Cannot drop index 'uk_job_item_job_resource':
needed in a foreign key constraint
EXIT=1
```

原因（`SHOW CREATE TABLE job_item`）：`fk_job_item_job(job_id)` 当时唯一的可用索引就是 `uk_job_item_job_resource(job_id,resource_id)`，MySQL 8 不允许删除外键依赖的索引（MariaDB 阶段 0 POC 未暴露此差异）。

**补丁后实测**：

```text
[apply] 0001~0014 共 13 条
db:migrate 完成：applied=13, skipped=0   EXIT=0
二次执行：db:migrate 完成：applied=0, skipped=13   EXIT=0
```

种子（`php think db:seed`）：首次 `setting=5, admin_user=1, permission=24, role=3, role_permission=33, ...`；二次执行全部 `[skip]`，计数不变（幂等通过）。

### 3.3 结构核对

```text
vip_plan: duration_value int NULL / duration_unit varchar(16) NULL /
          is_lifetime tinyint(1) NOT NULL DEFAULT 0 / duration_days int NULL（兼容列）/ price decimal(10,2)
CHECK: chk_vip_plan_is_lifetime / duration_unit / duration_value / duration_days / price  （5 条全部存在）
payment_record.status: varchar(16) NOT NULL DEFAULT 'pending'
schema_migrations: 13
```

CHECK 生效性（不只存在，实测拦截）：

```text
INSERT ... is_lifetime=2  -> 3819 Check constraint 'chk_vip_plan_is_lifetime' is violated.
INSERT ... duration_unit='decade' -> 3819 Check constraint 'chk_vip_plan_duration_unit' is violated.
```

种子内容：`membership_discount_percent=80`、`membership_monthly_free_quota=0`、`membership_free_quota_enabled=false`；`vip_plan` 月/年两档占位（`duration_value=1`+ `month`/`year`，`price=0.00`，`is_on_sale=0`）；**无 `membership_unlocks_all`setting 行**。

## 4. 后端接口冒烟（期望 vs 实际）

### 4.1 会员设置 `GET/PATCH /adminapi/settings/membership`

| 用例 | 期望 | 实际 | 判定 |
|---|---|---|---|
| GET 默认值 | 80 / 0 / false | `{"member_discount_percent":80,"monthly_free_quota":0,"free_quota_enabled":false,"version":1}` | 通过 |
| PATCH 带 `expected_version` | 200，version+1 | 200，`version 1→2`，三键同批更新 | 通过 |
| 旧 `expected_version` | 409/40902 | HTTP 409 `{"code":40902,"message":"配置版本不一致，请刷新后重试"}` | 通过 |
| `member_discount_percent=0` | 422 字段错误 | 422 `{"code":40001,"message":"member_discount_percent 不能小于 1"}` | 通过 |
| 缺 `confirm` | 422 | 422 `敏感操作需要 confirm=true 二次确认` | 通过 |
| 审计 | `setting.update` 带前后值 | `audit_log: before={version:1,80,0,false} after={version:2,75,3,true}` | 通过 |

### 4.2 VIP 套餐 `POST/PATCH/GET /adminapi/membership-plans`

| 用例 | 期望 | 实际 |
|---|---|---|
| 月卡 `price_cents=2990, 1 month` | 分↔元、周期三列 | 201，`price_cents=2990`，`duration_value=1/unit=month`，兼容列 `duration_days=30` |
| 年卡 `19900, 1 year` | 兼容列 365 | 201，`duration_days=365` |
| 终身 `is_lifetime=true` | 周期列 null | 201，`duration_value/unit/duration_days` 均 `null` |
| 仅传 `duration_days=30`（废弃字段兼容） | 归一为 `30 day` | 201，`duration_value=30/unit=day` |
| PATCH 改价改周期（3990 / 3 month） | 回显一致 | 200，`price_cents=3990`、`3 month`、兼容列 90 |
| 写操作缺 `confirm` | 422 | 422 `敏感操作需要 confirm=true 二次确认` |

注：套餐详情 `GET /adminapi/membership-plans/{id}` 在**基线**返回的是列表（D-2），补丁后返回单条对象。

### 4.3 C 端套餐列表 `GET /api/membership-plans`

返回 `duration_value / duration_unit / is_lifetime / price_cents`，仅上架套餐（3 条），并附 `purchase`：`purchase_channel=wechat_h5`、`purchase_channels=["wechat_h5","alipay_wap"]`、`purchase_entry_visible=true`（H5 端，符合「H5 微信+支付宝」）。

### 4.4 单篇下单 8 折（整数分四舍五入、不叠加活动价）

| 资源价 | 会员/非会员 | 期望 | 实际 `amount_cents` | DB `order.amount` |
|---|---|---|---|---|
| 0.01 元 | 会员 | 1 | 1 | — |
| 99.00 元 | 会员 | 7920 | 7920 | — |
| 99.00 元 | 非会员 | 9900 | 9900 | — |
| 199.99 元 | 会员 | 15999 | 15999 | `159.99` |
| 100.00 元 | 非会员 | 10000 | 10000 | `100.00` |

补充：把 setting 折扣临时改为 75 后，会员 199.99 → 14999、100.00 → 7500，说明折扣实时读取 setting（`server/app/service/OrderService.php:148-151`）。
「不与活动价叠加」：实现注释明确当前资源只有基础价、无活动价字段（`OrderService.php:148`），本项无可叠加场景，判 **N/A**。

### 4.5 免费额度展示 `/api/auth/me`

| setting | 实际 `data.membership` |
|---|---|
| 启用 + 额度 3 | `monthly_free_quota=3, free_quota_used=0, free_quota_remaining=3, free_quota_reset_at=2027-01-01T00:00:00+08:00` |
| 关闭 + 额度 0 | `monthly_free_quota=0, free_quota_used=0, free_quota_remaining=0, free_quota_reset_at=null` |
| 启用 + 额度 0 | 同上（0/0/null） |

未验：领取、消耗、抵扣、月度清零、失败回退（规则未定，按清单不验收）。

### 4.6 访问控制

| 用例 | 实际 |
|---|---|
| `GET /api/resources/1/download-url`（未解锁） | HTTP 422 `{"code":42201,"message":"未解锁，请购买或开通会员"}` |
| `GET /api/resources/2`（membership，无会员） | 200，`requires_entitlement=true, has_entitlement=false, download_url=null`（详情不含下载地址/正文） |
| `GET /api/resources/2`（membership，有会员权益） | 200，`has_entitlement=true` |
| `GET /api/resources/3`（both，仅有 resource 2 的权益） | 200，`has_entitlement=false`—— 符合「访问判定只看显式权益，不按 access_mode 现算」 |
| `GET /adminapi/settings/membership-unlocks-all` | 200 `{"key":"membership_unlocks_all","enabled":false,"version":1}` |
| `PATCH .../membership-unlocks-all {"confirm":true,"enabled":true}` | 200 `enabled=true`，**version 仍为 1（未递增）**；字段名是 `enabled`（传 `membership_unlocks_all` 返回 422 `enabled 必须为布尔值`）。按任务口径「接口存在不判失败」，记录行为 |

### 4.7 权限

`GET /adminapi/settings/membership` 用「内容编辑」账号调用 → HTTP 403 `{"code":40301,"message":"无权限"}`；同一账号 `GET /adminapi/resources`200（有 resource.view）。

## 5. 后台 admin（`admin/`）

| 项 | 命令/操作 | 结果 |
|---|---|---|
| 依赖 | `npm ci` | 退出码 0（首次失败因上一轮遗留 `esbuild.exe` 占用，停止遗留 dev 进程后成功） |
| 构建 | `npm run build`（含 `vue-tsc --noEmit`） | 退出码 0；唯一警告 `Some chunks are larger than 500 kB`（`index-*.js`1097 kB / gzip 362 kB） |
| 登录 | 页面填账号密码提交 | 跳转 `/dashboard`，无错误提示 |
| 会员设置 | 打开 `/members/settings` | 显示「折扣百分比」80、「每月免费额度」0、开关状态、`版本 N`；文案含「80 表示 8 折；仅作用于会员单篇购买，不与活动价叠加」 |
| 1–100 校验 | 折扣填 0 后保存 | 表单错误 `member_discount_percent 须为 1–100 的整数`，未发请求 |
| 保存 | 折扣 80、额度 0 保存 | 提示「会员设置已保存」，页头版本 5→6 |
| 版本冲突提示 | 双端并发 | 仅 API 层验证 409/40902（页面未构造并发场景，见 §9） |
| VIP 套餐列表 | `/members/plans` | 6 行；有效期列显示 `3 个月`/ `30 天`/ `终身`；价格列 `¥39.90` 等（元展示） |
| 终身禁用周期 | 勾选「终身有效」 | 周期数值/单位输入框 `disabled=true`，价格输入仍可编辑 |
| 无权限账号 | 内容编辑登录 | 左侧菜单无「会员」模块；直接访问 `/members/settings` 被重定向 `/403`；`/members/plans` 无「新建套餐」按钮、列表空 |

截图（本地临时产物目录，未入库）：
`.tmp/verify-20261217/screenshots/01-login.png`、`02-dashboard.png`、`03-membership-settings.png`、`04-settings-validation.png`、`05-settings-saved.png`、`06-membership-plans.png`、`07-plan-create-dialog.png`、`08-plan-lifetime.png`、`09-editor-dashboard.png`、`10-editor-settings-denied.png`、`11-editor-plans.png`

注：截图里套餐 3/4/5 名称为乱码，是本次用 PowerShell 造测试数据时中文编码问题（GBK 写入），非产品缺陷；用 PHP 客户端新建的套餐 6 名称正常。

## 6. C 端 ZWXC-Star

环境：`ZWXC-Star/common/env.ts:11` 为 `const ENV: 'dev' | 'prod' = 'dev'`，`devOrigin='http://127.0.0.1:8899'`（`env.ts:28`），符合验证要求。

**H5 / 微信小程序编译：未执行。**
`D:\HBuilderX\cli.exe --help` 与 `publish` 均返回「未检测到已打开的HBuilder，请先执行 cli open 启动后再重试」；执行 `cli open` 后 HBuilderX 进程存在（PID 38436），等待 25s、再等 30s 后重试仍报同一错误（同一方案连续失败 2 次即停）。
补充：`npm run typecheck`（tsc）未执行成功——`ZWXC-Star` 未安装 `node_modules`，`tsc` 不在 PATH；C 端主验证通道为 HBuilderX，未额外安装。

静态源码核对（按任务清单逐项，给出位置）：

| 检查项 | 结果 | 证据 |
|---|---|---|
| VIP 页周期标签 | 按 `duration_value/unit/is_lifetime` 渲染，缺失回退 `duration_days` | `ZWXC-Star/pages/vip/index.uvue:166` |
| 8 折与价格 | 价格以后端 `price_cents` 展示；折扣由后端计算，前端不自行打折 | `pages/vip/index.uvue`、`types/trade.ts` |
| 额度卡片 | 仅 `monthly_free_quota>0` 展示，缺失不伪造；展示「X 篇/月、本月已用、本月剩余、重置时间」 | `pages/vip/index.uvue:35-51,263-269` |
| 无试用 / 不自动续费 | 有 | `pages/vip/index.uvue:27`「无免费试用」、`:30`「到期不自动续费」、`:157` 底部说明 |
| 支付引导 | 小程序 iOS 隐藏入口、Android 仅 `wechat_jsapi`；H5 `wechat_h5 + alipay_wap`；隐藏原因文案 | `platform/pay.ts:161-191,242-247` |
| 素材详情 H5 非 JSAPI 点击 | 仅 toast 提示「H5 支付通道接入中，暂不支持发起支付」 | `pages/sucai/detail.uvue:544-545` |
| 素材详情未解锁下载 | 42201 映射为「请先购买或开通会员解锁后再下载」 | `pages/sucai/detail.uvue:481` |
| 会员专区只出现 membership/both | 客户端按 `access_mode==='membership'||'both'` 过滤（契约暂无该查询参数） | `pages/member-zone/index.uvue:114` |
| 外链资源小程序不展示 | 有提示文案 | `pages/sucai/detail.uvue:151` |

## 7. 缺陷与本地补丁

> 补丁仅在本地临时验证分支，未提交、未 push、未合并；测试脚本与契约未改。

### D-1（阻断，迁移）MySQL 8 删外键依赖的唯一索引失败
- 现象：`db:migrate` 在 `20261216_0009` 报 `1553 Cannot drop index 'uk_job_item_job_resource': needed in a foreign key constraint`，迁移中断（13 条只完成 8 条）。
- 根因：`job_item` 的 `fk_job_item_job(job_id)` 依赖 `uk_job_item_job_resource(job_id, resource_id)`；`0012` 有同样写法。
- 证据：`server/database/migrations/20261216_0009_extend_job_item_for_import.sql:84-94`、`server/database/migrations/20261217_0012_extend_job_item_targets.sql:39-48`；`SHOW CREATE TABLE job_item`。
- 补丁：删除旧唯一键前，幂等补 `KEY idx_job_item_job (job_id)`（`0009` 新增 14 行、`0012` 新增 13 行），patch：`.tmp/verify-20261217/patches/server-migrations.patch`。
- 建议：把「先保证外键可用索引」写进迁移规范，并在 CI 用真实 MySQL 8 跑迁移。

### D-2（阻断，路由）集合路由前缀吞掉详情路由
- 现象（基线）：`GET /api/resources/1`、`GET /adminapi/membership-plans/6`、`GET /adminapi/resources/1/download-url`、`GET /adminapi/imports/1/items`、`GET /adminapi/batch-jobs/1` 全部返回**列表**（`data.list/total/page`），详情逻辑不执行；`GET /api/resources/1` 亦如此（C 端素材详情不可用）。
- 根因：`route_complete_match` 默认 false，且集合路由注册在详情路由之前（`server/route/app.php:13,17,19`、`:80,82,85`、`:101,104`、`:136,138`），前缀匹配先命中。
- 补丁（新增文件）：`server/config/route.php`（`route_complete_match => true`）。验证：`/api/resources/1`→ `40401 资源不存在`、`/adminapi/membership-plans/6`→ 单条对象、`/adminapi/batch-jobs/99999`→ `40401 批量任务不存在`。
- 风险：全局完全匹配可能影响依赖「多余路径段」的路由，需回归全部路由表（本次仅抽查上述 5 条 + 列表接口）。

### D-3（高，本地 Windows）文件缓存前缀含冒号导致下单 500
- 现象：`POST /api/orders`→ HTTP 500 `50000 服务内部错误`；日志 `file_put_contents(F:\...\runtime/cache/\xcwk:\4b\...php): Failed to open stream: No such file or directory`。
- 根因：`server/.env.example:27` `CACHE_PREFIX=xcwk:`，Windows 文件名不允许 `:`，目录创建失败；`vendor/topthink/framework/src/think/cache/driver/File.php:187`。
- 现状处置：仅在本地 `.env` 改为 `CACHE_PREFIX=xcwk_`（不入库）。**产品侧仍建议**在 file 缓存驱动对前缀做文件名安全化，或文档本地示例改为 `xcwk_`。
- 影响：任何 Windows 本地环境按 `.env.example` 起步都会导致「下单/限流等走缓存路径」的接口 500。

### D-4（高，本地联调）跨域带凭据被浏览器拦截，后台默认配置无法登录
- 现象：`admin` 默认 `VITE_API_BASE` 回落 `http://127.0.0.1:8899`（`admin/src/api/http.ts:69-78`），登录页报「网络异常，请检查后端服务是否可用」。
- 根因：服务端 CORS 在 `CORS_ALLOW_ORIGIN=*` 时返回 `Access-Control-Allow-Origin: *` 且**不带** `Access-Control-Allow-Credentials`（`server/app/middleware/Cors.php:24-29`），而前端 `credentials: 'include'`，浏览器直接拒绝。
- 现状处置：本地新建 `admin/.env`（不入库）设 `VITE_API_BASE=/adminapi`，走 vite 代理后登录、页面全部正常。
- 建议（二选一，待拍板）：① 本地开发统一走 vite 代理（`VITE_API_BASE=/adminapi`，并调整 `.env.example` 默认值）；② 后端对显式 Origin 回显并加 `Allow-Credentials: true`（不允许 `*`+ 凭据）。

### D-5（中，清理）`membership_unlocks_all` 与 `resource_id=0` 通配口径残留
- 后端已标废弃、不参与判定（`server/route/app.php:146-147`、`server/app/service/SettingService.php:19,27` 注释与实现），但契约与前端仍存在：`contracts/admin.yaml`8 处、`openapi.yaml`1 处、`admin/src/types/membership.ts:78,80`、`admin/src/api/membership.ts:74,76,79,83`、`admin/src/api/mock.ts:321`。
- `contracts/admin.yaml` 仍 11 处 `resource_id=0` 通配描述、`openapi.yaml`1 处。
- 与「不再出现该开关」的验收口径冲突；按任务要求「接口存在不判失败」，本项只记录、不计入运行失败。

## 8. 静态验收

### 8.1 `server/tests/membership_accept/static_acceptance_check.py`

`python server/tests/membership_accept/static_acceptance_check.py`→ 退出码 1，**61 passed, 21 failed**（与预期基线一致）。

分类（21 项）：

**A. 产品缺口（12 项）**

| # | 失败项 | 判定依据 |
|---|---|---|
| 1 | `openapi.yaml` 含 `member_discount_percent` | C 端契约只定义 4 个额度展示字段，未暴露折扣（`openapi.yaml:12,2029,2046-2061`） |
| 2 | `openapi.yaml` 含 `free_quota_enabled` | 同上，契约只暴露「生效后的月度额度」，不暴露开关 |
| 3 | C 端会员摘要/计划响应暴露 `free_quota_enabled` | 同上（契约设计选择，但与验收文档 M-C08 口径不一致） |
| 4 | `ZWXC-Star/types` 对齐 `free_quota_enabled` | 同上 |
| 5 | C 端会员摘要/计划响应暴露 `member_discount_percent` | 同上 |
| 6 | `MembershipPlanService::format` 返回免费额度/折扣展示字段 | 实际只返回周期与价格（`server/app/service/MembershipPlanService.php:226-243`） |
| 7-13 | `membership_unlocks_all` 残留：`contracts/admin.yaml`(8)/`openapi.yaml`(1)/`route/app.php`/`SettingService.php`/`admin types`/`admin api`/`admin mock` | 见 D-5 |
| 14 | 管理后台前端已移除全域解锁开关调用 | `admin/src/api/membership.ts:74-83`、`admin/src/api/mock.ts:321` |
| 15 | `admin` 契约已清理 `resource_id=0` 通配描述（仍 11 处） | 见 D-5 |
| 16 | `openapi` 契约无 `resource_id=0` 通配描述 | 见 D-5 |

> 说明：上表 1–6 是「C 端是否暴露开关/折扣」的契约口径分歧，属**待产品确认**而非运行缺陷；7–16 是真实清理缺口。

**B. 脚本基线过期（9 项）**

| # | 失败项 | 实际状态 |
|---|---|---|
| 1 | 管理端契约存在除 unlocks-all 外的会员设置接口 | `contracts/admin.yaml:2247` 已有 `/settings/membership` |
| 2 | `config/membership.php` 指向免费额度 setting key | `server/config/membership.php:27-31` 已定义 `membership_setting_keys` |
| 3 | `MembershipService` 读取 setting 并提供 `freeQuotaEnabled` | 已改为 `MembershipService::settings()` 读 `SettingService`（`MembershipService.php:22-34`） |
| 4 | `MembershipPlanService` 响应已输出周期字段 | 运行态已输出（§4.2/§4.3） |
| 5 | admin/ZWXC-Star 前端类型「均对齐旧 duration_days」 | 两端口径均已升级，断言方向过期 |
| 6-9 | 其余 4 条为上述 1–6 中依赖旧字段名的同类断言 | 同上 |

### 8.2 其余既有静态脚本（基线对照）

| 脚本 | 退出码 | 失败数 | 失败项与归类 |
|---|---|---|---|
| `p1b2b/run_static_checks.py` | 0 | 0 | — |
| `p2_biji/static_contract_checks.py` | 0 | 0 | — |
| `p2_fix/static_contract_checks.py` | 0 | 0 | — |
| `p2_report/static_contract_checks.py` | 0 | 0 | — |
| `p2external/run_static_checks.py` | 0 | 0 | — |
| `p1b2/run_static_checks.py` | 1 | 1 | 微信回调统一 Envelope 断言（既有基线失败） |
| `p1b2c/run_static_checks.py` | 1 | 1 | 硬编码 `openapi 1.3.0-stage1b`（脚本基线过期） |
| `p1b_accept/static_acceptance_check.py` | 1 | 10 | 旧版本号/旧 operation 数/迁移 0001-0008 等（脚本基线过期） |
| `p1b_p1fix/run_static_checks.py` | 1 | 4 | 控制器签名与 operation 数（脚本基线过期） |
| `p2import/static_contract_checks.py` | 1 | 1 | 断言 `admin 0.4.0-stage2`（契约已 0.5.0-stage2，脚本基线过期） |
| `p2_batch_price/run_static_checks.py` | 1 | 2 | 断言 `admin 0.4.0-stage2`/ `openapi 1.4.0-stage2`（脚本基线过期） |
| `p2_h5_alipay/static_contract_checks.py` | 1 | 2 | 断言 `openapi 1.4.0-stage2`/ `admin 0.4.0-stage2`（脚本基线过期） |
| `p2_search/run_static_checks.py` | 1 | 3 | 断言 `openapi 1.4.0-stage2`+ 改动边界按错误基线做 `git diff`（脚本基线过期，与 `docs/06`F-06 一致） |

未为了让脚本变绿修改任何断言或契约。

### 8.3 YAML 解析

```text
OK contracts/admin.yaml version=0.5.0-stage2 paths=68 schemas=199
OK openapi.yaml version=1.5.0-stage2 paths=26 schemas=74
```

## 9. 未验证项与原因

| 项 | 状态 | 原因 |
|---|---|---|
| C 端 H5 / 微信小程序编译 | **未执行** | HBuilderX CLI `publish` 需先检测到已打开的 HBuilderX；`cli open` 后仍报未检测到（两次失败即停） |
| C 端真机/浏览器页面走查 | **未执行** | 依赖 H5 编译产物 |
| `ZWXC-Star` tsc 类型检查 | **未执行** | 未安装 `node_modules`，`tsc` 不在 PATH |
| 后台「保存时版本冲突」页面提示 | **仅 API 验证** | 页面未构造双标签并发；API 已确认 409/40902 与前端 `apiErrorText` 映射 |
| 会员 8 折「不叠加活动价」 | **N/A** | 当前资源模型只有基础价，无活动价字段（`OrderService.php:148`） |
| 免费额度领取/消耗/抵扣/清零/回退 | **未验证（按约定不验）** | 规则未定（MEMBER-08） |
| 支付回调/对账/退款 | **未验证** | 无微信/支付宝凭据，且本次范围不含 |
| COS 直传/签名下载 | **未验证** | `STORAGE_DRIVER=local`，无 COS 凭据 |
| Redis 边界（显式 redis 不可达） | **未验证** | 本地未起 Redis |
| 旧库 `bxb` | **未连接** | 按约定禁止 |

## 10. 本次清理与保留

**本次保留**
- 本地临时验证分支（含 D-1/D-2 补丁，未提交前的改动在工作区）
- `server/.env`（本地环境，内含测试库与本地密钥，不入库）
- `admin/.env`（本地代理配置，不入库）
- `.tmp/verify-20261217/`：验证脚本（`sql.php`、`smoke_*.php`、`cdp-*.mjs`、`run-static.ps1`、`yaml_check.py`）、`patches/`、`screenshots/`
- 测试库 `bxb_v2_verify`（已建 13 表 + 种子 + 本次测试资源/订单/权益夹具）

**本次清理**
- 停止上一轮遗留的 `npm run dev`（vite/esbuild，PID 19068/40872/22692）与本次两次 CDP 无头 Edge 实例
- MySQL 客户端临时 defaults 文件放在系统临时目录（`%TEMP%\starwk-verify`），未入库
- 未删除任何用户成果；未修改 `xcwk-server/`、旧库、原型目录、`.trae/attachments/`、契约、测试脚本
