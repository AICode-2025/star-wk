# 星辰微库 · 手动多端发布清单（阶段 3 `p3_publish`）

> 适用范围：`admin/`、`server/`、`ZWXC-Star/`（H5 / 微信小程序 / Android / 鸿蒙）。
> 依据：`docs/07-运维&上线交付文档/发布清单与运行手册.md`、`docs/07-运维&上线交付文档/上线配置清单.md`、`ZWXC-Star/docs/android-harmony-build.md`。
> 边界：本清单只描述人工发布步骤与检查项；**不自动部署、不上传、不提审、不推送生产**。生产发布必须取得用户明确同意。
> 本清单只写环境变量名与获取方式，**不写任何密钥、密码、证书或 token 的值**；真实值只进生产 `.env` 或 Agent Vault。

## 1. 脚本入口

```bash
# 默认：只做发布前检查（不构建、不触发任何线上操作）
scripts/publish.sh --mode check

# dry-run：检查 + 打印将执行的命令、产物路径、回滚提示（不构建）
scripts/publish.sh --mode dry-run

# 本地构建/打包：admin 构建打包、C 端 HBuilderX 本地编译；仍不部署/上传/云打包/推送
scripts/publish.sh --mode build --platform admin

# 单平台检查
scripts/publish.sh --platform server --server-env-file <生产env文件路径>
scripts/publish.sh --platform c-h5
scripts/publish.sh --platform c-mp-weixin
scripts/publish.sh --platform android
scripts/publish.sh --platform harmony

# 脚本自检（bash -n / 权限 / 密钥扫描）
scripts/verify-scripts.sh
```

- 缺依赖（node/npm/php/composer/HBuilderX/DevEco）或缺必需环境变量时脚本以非 0 退出。
- 默认输出目录：`.tmp/p3-publish/out/`（已忽略，不入库）。
- 脚本行为核对：`scripts/publish.sh --help`；脚本不包含 `git push`、部署、数据库迁移、上传提审、云打包执行逻辑。

## 2. 全局发布门禁（每次发布必做）

| # | 检查项 | 要求 / 证据 |
|---|---|---|
| G-01 | 用户明确同意 | 生产发布前取得用户明确同意；不得由脚本自动放行 |
| G-02 | 发布 tag 与 commit | 在 `main` 上打发布 tag，记录 tag、commit SHA、变更说明 |
| G-03 | 工作区干净 | `git status --short` 无未提交改动；不使用未提交代码构建 |
| G-04 | 缺陷清零 | 无未关闭 P0/P1；P2 有用户确认的影响面、替代方案与期限 |
| G-05 | 发布前备份 | `mysqldump` 全库 + 对象存储清单 + 加密，记录备份路径、大小、SHA-256；备份密钥与备份分开保管 |
| G-06 | 迁移演练 | 涉及迁移时预发完整演练，记录耗时与锁等待；先迁移后切代码；失败不继续部署 |
| G-07 | 最低检查项 | 按《发布清单与运行手册》§4.1 逐项确认：构建退出码与校验和、健康检查、冒烟、回滚方案、告警通道 |
| G-08 | 发布窗口 | 按 P1B-10 B「随时可发」，但建议避开每日对账任务运行窗口；涉及支付/资金需预发/沙箱验证留证 |
| G-09 | 发布后回归 | 支付：金额不符被拒、同单多次回调只生效 1 次、权益只发 1 次；登录、上传、C 端关键路径（见 §9） |
| G-10 | 单写者 | 同一环境任一时刻只有一个写者；发布期间暂停定时任务与导入 worker |

## 3. 必需环境变量与外部凭据（只列名称与获取方式）

### 3.1 管理后台（admin 构建期）

| 变量名 | 用途 | 获取/填写方式 | 必需 |
|---|---|---|---|
| `VITE_API_BASE` | 管理接口基址（请求层自动拼接 `/adminapi`） | 运维提供生产 https 地址（不可为 `127.0.0.1`/localhost）；写入不入库的 `admin/.env.production` 或构建环境。**构建必须显式提供**；否则 `admin/src/api/http.ts:70-78` 会回退 `http://127.0.0.1:8899`，产物内嵌 `http://127.0.0.1:8899/adminapi` | 是 |
| `VITE_APP_TITLE` | 站点标题/品牌 | 固定 `星辰微库` | 是 |

### 3.2 后端（server 生产 `.env`）

> 生产 `.env` 由用户/运维维护，权限建议 `600`，不入库；也可通过 `--server-env-file` 指向 Vault 临时导出的受保护文件。脚本只校验键存在且非占位，不回显值。

| 变量名 | 用途 | 获取/填写方式 | 必需 |
|---|---|---|---|
| `APP_ENV` | 运行环境 | 固定 `production` | 是 |
| `APP_DEBUG` | 调试开关 | 固定 `false` | 是 |
| `APP_URL` | 站点 API 根地址 | 生产 https 域名（域名归属见待确认 O1） | 是 |
| `APP_KEY` | 应用密钥 | 运维随机生成（≥32 字节），存 Vault | 是 |
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` | MySQL 8 连接 | 运维在数据库侧创建最小权限账号并写入生产 `.env` | 是 |
| `CACHE_DRIVER` / `REDIS_HOST` / `REDIS_PORT` / `REDIS_PASSWORD` | Redis 缓存/限流/短期锁（256MB） | 运维部署 Redis 并配置（`CACHE_DRIVER` 生产为 `redis` 或留空走默认） | 是（`REDIS_PASSWORD` 视部署） |
| `ADMIN_COOKIE_SECURE` | 管理端 Cookie 仅 HTTPS | 固定 `true` | 是 |
| `STORAGE_DRIVER` | 存储驱动 | 固定 `cos`（生产禁止 `local`） | 是 |
| `COS_REGION` / `COS_BUCKET` / `COS_SECRET_ID` / `COS_SECRET_KEY` / `COS_CDN_URL` | 腾讯云 COS 私有桶 + CDN | 腾讯云控制台 COS 私有桶与 CAM 子账号最小权限密钥；只在生产 `.env`/Vault 配置 | 是 |
| `SECRET_STORE_DRIVER` | 支付/敏感配置密钥存储驱动 | 当前代码仅支持 `local`（见 `SecretStoreFactory`）；生产 Vault 驱动待实现/绑定 | 是 |
| `SECRET_STORE_KEY` | AES-256-GCM 主密钥 | 运维/安全生成恰好 32 字节（可 `base64:` 前缀），存 Vault，与备份分开 | 是 |
| `PAYMENT_MOCK_ENABLED` | 支付 mock 开关 | 固定 `false` | 是（禁止 true） |
| `WECHAT_OAUTH_MOCK_ENABLED` | H5 公众号授权 mock 开关 | 固定 `false` | 是（禁止 true） |
| `JWT_SECRET` | C 端 JWT 签名密钥 | 运维随机生成（≥32 字节），存 Vault | 是 |
| `LINK_SIGN_SECRET` | 外链签名跳转密钥 | 运维随机生成，存 Vault | 是 |
| `LINK_DOMAIN_WHITELIST` | 外链域名白名单（种子输入，运行时真源为 `setting`） | 运营/业务提供白名单域名，逗号分隔 | 是 |
| `WECHAT_MINI_APPID` / `WECHAT_MINI_SECRET` | 微信小程序登录 | 微信公众平台 → 小程序开发设置/开发管理 | 是 |
| `WECHAT_OAUTH_APPID` / `WECHAT_OAUTH_SECRET` / `WECHAT_OAUTH_REDIRECT_URI` | H5 公众号网页授权 | 微信公众平台 → 服务号设置/网页授权域名；回调须 https | 是 |
| `WECHAT_PAY_MCHID` / `WECHAT_PAY_SERIAL_NO` / `WECHAT_PAY_API_V3_KEY` / `WECHAT_PAY_APPID` / `WECHAT_PAY_NOTIFY_URL` | 微信支付 API v3（小程序/App） | 微信支付商户平台（商户号、APIv3 密钥、商户 API 证书序列号、AppID、回调地址） | 是 |
| `WECHAT_PAY_PRIVATE_KEY` 或 `WECHAT_PAY_PRIVATE_KEY_PATH` | 商户 API 私钥 | 微信支付商户平台下载的商户证书私钥；推荐用 `_PATH` 指向仓库外受保护文件 | 是（二选一） |
| `WECHAT_PAY_PLATFORM_PUBLIC_KEY` / `_PATH` 或 `WECHAT_PAY_PLATFORM_CERT` / `_PATH` | 平台公钥/证书（回调验签） | 微信支付商户平台下载/平台公钥 | 是（至少一项） |
| `WECHAT_PAY_H5_APPID` / `WECHAT_PAY_H5_MCHID` / `WECHAT_PAY_H5_NOTIFY_URL` | 微信 H5 支付 | 微信支付商户平台；H5 AppID 为服务号 AppID，禁止与小程序 `WECHAT_PAY_APPID` 相同 | 是 |
| `ALIPAY_APP_ID` / `ALIPAY_PRIVATE_KEY` 或 `_PATH` / `ALIPAY_PUBLIC_KEY` 或 `_PATH` / `ALIPAY_NOTIFY_URL` | 支付宝（H5 WAP / App） | 支付宝开放平台应用密钥与回调地址 | 是 |
| `BIJI_API_BASE` / `BIJI_API_KEY` / `BIJI_CLIENT_ID` / `BIJI_GRANT_ID` | 得到大脑只读导入 | 得到大脑开放平台（按需启用） | 否（启用导入时必需） |
| `FEISHU_APP_ID` / `FEISHU_APP_SECRET` | 飞书通知 | 飞书开放平台（启用时） | 否 |
| `LLM_API_BASE` / `LLM_API_KEY` | 自动创作模型 | 模型服务商控制台（启用时） | 否 |
| `QUARK_COOKIE` | 夸克导入 | 运营侧授权（启用时） | 否 |
| `SEED_ADMIN_USERNAME` / `SEED_ADMIN_PASSWORD` | 首次初始化超管种子 | 仅首次建库执行 `php think db:seed` 时使用；留空则随机生成并只打印一次 | 首次种子时 |

### 3.3 C 端（H5 / 小程序 / Android / 鸿蒙）

| 变量名 / 配置项 | 用途 | 获取/填写方式 | 必需 |
|---|---|---|---|
| `ZWXC-Star/common/env.ts` 的 `ENV=prod` | 编译期环境切换 | 发布前由前端提交为 `prod`（当前基线为 `dev`，脚本会显式失败） | 是 |
| `ZWXC-Star/common/env.ts` 的 `DIST.host` / `scheme` / `apiPrefix` | 生产 API 域名 | 业务/运维确认域名归属后配置（当前 `wk.zwxc.cc`，O1 待确认） | 是 |
| `ZWXC-Star/manifest.json` 的 `mp-weixin.appid` | 小程序 AppID | 微信公众平台 → 小程序开发设置（运营填写，非密钥） | 小程序必需 |
| `ZWXC-Star/manifest.json` 的 `mp-weixin.setting.urlCheck` | 校验合法域名 | 固定 `true` | 小程序必需 |
| `HBUILDERX_CLI` | HBuilderX CLI 可执行文件路径 | 安装 HBuilderX 5.39 后设置；或使用标准安装路径自动探测 | 是（H5/小程序/Android/鸿蒙） |
| `ANDROID_CERT_FILE` | Android 签名证书文件 | 运营/运维自有发布证书（keystore/jks），放仓库外或 Vault 临时挂载 | Android 必需 |
| `ANDROID_CERT_ALIAS` | 证书别名 | 证书生成时设定，存 Vault | Android 必需 |
| `ANDROID_CERT_PASSWORD` | 证书密钥口令 | Vault/环境变量注入，禁止明文入仓库/日志 | Android 必需 |
| `ANDROID_STORE_PASSWORD` | 证书库口令 | Vault/环境变量注入，禁止明文入仓库/日志 | Android 必需 |
| `DEVECO_STUDIO_HOME`（或 `deveco-studio` 命令） | DevEco Studio 5.x 安装位置 | 打包机安装 DevEco Studio 5.x + 鸿蒙 SDK 后设置 | 鸿蒙必需 |
| `HARMONY_STORE_FILE` | 鸿蒙密钥库文件 | 华为开发者/DevEco 生成，放仓库外或 Vault 注入 | 鸿蒙必需 |
| `HARMONY_STORE_PASSWORD` | 密钥库口令 | Vault/环境变量注入 | 鸿蒙必需 |
| `HARMONY_KEY_ALIAS` | 鸿蒙密钥别名 | DevEco/证书生成时设定 | 鸿蒙必需 |
| `HARMONY_KEY_PASSWORD` | 鸿蒙密钥口令 | Vault/环境变量注入 | 鸿蒙必需 |
| `HARMONY_CERTPATH` | 鸿蒙证书路径 | 华为开发者平台/DevEco 导出，放仓库外 | 鸿蒙必需 |
| `HARMONY_PROFILE` | 鸿蒙 Profile 描述文件路径 | 华为 AppGallery Connect 生成，放仓库外 | 鸿蒙必需 |
| 本地 `ZWXC-Star/harmony-configs/build-profile.json5`、`entry/src/main/module.json5` | 鸿蒙签名配置与权限声明 | DevEco/HBuilderX 生成本地工程或 Vault 注入；禁止入库；`module.json5` 至少含 `ohos.permission.INTERNET` | 鸿蒙必需 |
| DCloud 账号登录 | HBuilderX 云打包/CLI 授权 | HBuilderX 中人工登录（`cli open`），非环境变量 | Android/鸿蒙云打包必需 |
| 华为开发者账号 / 微信公众平台管理员 | 上架、提审、域名/支付配置 | 人工在对应平台操作，非环境变量 | 对应端必需 |

> 运营素材（人工补齐，未完成该端不得发布）：Android 四套图标与启动图、鸿蒙图标、微信小程序合法域名（request/uploadFile/downloadFile）、隐私政策、用户协议、类目材料、iOS 隐藏购买入口截图、真机矩阵记录。

## 4. 管理后台（admin）

**前置检查**：`scripts/publish.sh --platform admin --mode check`（检查 node/npm、lock 文件、`VITE_API_BASE`/`VITE_APP_TITLE`）。

**步骤**：
1. 确认 `admin/.env.production` 或构建环境已配置 §3.1 变量；**必须显式提供生产 `VITE_API_BASE`**（如 `https://<生产域名>`），否则产物会回退并内嵌 `http://127.0.0.1:8899/adminapi`，浏览器无法访问。
2. `scripts/publish.sh --platform admin --mode build`（执行 `cd admin && npm ci && npm run build` 并打包 `admin/dist/`）；构建后确认产物含 `index.html`/`assets/` 且无 `127.0.0.1:8899`。
3. 记录产物路径与 SHA-256；人工确认无 P0/P1、已打 tag、用户已同意发布。
4. 人工将包上传/解压到生产发布目录（`releases/<tag>/admin`），切换 `current/admin` 软链；**Nginx 不能只切换站点根，必须配置 `/admin/` location**（`admin/vite.config.ts:7` 为 `base: '/admin/'`，`admin/src/router/index.ts:487` 为 `createWebHistory('/admin/')`，history 深链需回退到 `/admin/index.html`）：

```nginx
location = /admin { return 301 /admin/; }
location /admin/ {
    root /srv/xcwk/current;
    try_files $uri $uri/ /admin/index.html;
}
location /adminapi/ {
    # 保持现有后端转发 / PHP-FPM 配置不变
}
```

   - 匹配优先级：`/admin/` 带尾斜杠，不会命中 `/adminapi`；两者是独立前缀 location，Nginx 按最长前缀匹配，`/adminapi/*` 始终进后端。不要写成 `location /admin`（无尾斜杠，会与 `/adminapi` 前缀混淆）；如使用正则 location，须确保不拦截 `/admin/` 静态资源与 `/adminapi`，避免互相遮蔽。若用 `alias` 指向 `releases/<tag>/admin/`，同样保留 `try_files $uri $uri/ /admin/index.html`。
   - `nginx -t` 后重载 Nginx；直接访问 `/admin/dashboard` 等深链应返回 200 并落到 `/admin/index.html`。

**产物路径**：
- 原始静态产物：`admin/dist/`（含 `index.html`、`assets/`）
- 打包产物：`.tmp/p3-publish/out/admin/admin-dist-<git-sha>.tar.gz` 与 `.sha256`

**回滚步骤**：
1. 保留上一版本 `admin-dist-*.tar.gz` 与解压目录。
2. 将 `current/admin` 软链切回上一版本目录，`nginx -t` 后重载 Nginx（`location /admin/` 保持不变，继续指向 `current`）。
3. 强刷验证登录、资源列表、`/admin/dashboard` 深链与 `/adminapi` 接口；记录回滚时间与原因。

## 5. 后端（server）

**前置检查**：`scripts/publish.sh --platform server --server-env-file <生产env文件>`（检查 PHP ≥8.2、扩展、composer.lock、迁移文件幂等与破坏性语句、生产配置占位）。
> 当前环境无 `php`/`composer` 时脚本会显式失败；需在具备 PHP 8.2 的预发/发布机执行。

**步骤**：
1. 在预发演练：`cd server && composer install --no-dev --optimize-autoloader && php think db:migrate`（幂等，重复执行跳过已登记迁移）；记录耗时与锁等待。
2. 生产发布前：`mysqldump` 全库备份 + 加密 + 对象存储清单；记录 tag、迁移版本、备份路径与校验和。
3. 发布代码到 `releases/<tag>/server`，安装依赖（`composer install --no-dev --optimize-autoloader`）。
4. 先迁移后切代码：`cd releases/<tag>/server && php think db:migrate`；失败立即停止并恢复迁移前快照，不继续部署。
5. 原子切换 `current` 软链到 `releases/<tag>/server`，重载 PHP-FPM。
6. 健康检查：`GET <APP_URL>/health` 返回 200 且 `status=ok`；检查数据库、Redis、对象存储、队列状态。

**产物路径**：
- 代码：`releases/<tag>/server` + `current` 软链（按 tag 保留）
- 迁移：`server/database/migrations/*.sql`（由 `php think db:migrate` 按文件名顺序执行并登记 `schema_migrations`）
- 备份：发布前 `mysqldump` 文件与对象存储清单（按运维备份目录/对象存储路径记录，不入仓库）

**回滚步骤**：
1. 停止后续步骤，保留构建与迁移日志。
2. 将 `current` 软链切回上一版本 `releases/<prev>/server`，重载 PHP-FPM。
3. 若迁移失败：恢复迁移前数据库快照；若已产生新订单/会员/提现，先导出增量再恢复；禁止自动 `DROP`/`TRUNCATE`，删表走 ADR 与人工审批。
4. 回滚后检查 `/health`、登录、资源列表/详情、支付回调与对象存储签名 URL。

## 6. C 端 H5（c-h5）

**前置检查**：`scripts/publish.sh --platform c-h5 --mode check`（检查 `common/env.ts` `ENV=prod`、品牌、H5 hash 路由、HBuilderX 5.39 CLI）。

**步骤**：
1. 将 `ZWXC-Star/common/env.ts` 的 `ENV` 确认为 `prod` 并提交（当前基线为 `dev`，未切换检查必失败）。
2. 确认 `DIST.host`/API 域名与 TLS 证书、公众号网页授权域名/回调一致。
3. `scripts/publish.sh --platform c-h5 --mode build`（或人工执行 `"$HBUILDERX_CLI" publish web --project "<repo>/ZWXC-Star"`）。
4. 校验产物完整与退出码 0，记录 SHA-256；人工发布静态目录并重载 Nginx。

**产物路径**：`ZWXC-Star/unpackage/dist/build/web/`（需存在 `index.html`；`unpackage/` 不入库）

**回滚步骤**：H5 静态目录切回上一版本并重载 Nginx；确认 hash 路由与 API 域名无缓存残留，走查首页/详情/登录回跳。

## 7. C 端微信小程序（c-mp-weixin）

**前置检查**：`scripts/publish.sh --platform c-mp-weixin --mode check`（检查 `ENV=prod`、品牌、`mp-weixin.appid` 合法、`urlCheck=true`、HBuilderX 5.39 CLI）。

**步骤**：
1. 确认 `ENV=prod`、`manifest.json` `mp-weixin.appid` 为真实 AppID、`urlCheck=true`。
2. 人工确认微信公众平台：request/uploadFile/downloadFile 合法域名、业务域名、隐私政策、用户协议、类目材料、支付回调域名；iOS 隐藏购买入口、Android 正常。
3. `scripts/publish.sh --platform c-mp-weixin --mode build`（或人工 `"$HBUILDERX_CLI" publish mp-weixin --project "<repo>/ZWXC-Star"`）。
4. 校验退出码 0 与 `project.config.json`；人工用微信开发者工具上传、提交审核、发布（脚本不执行上传/提审）。

**产物路径**：`ZWXC-Star/unpackage/dist/build/mp-weixin/`（需存在 `project.config.json`；`unpackage/` 不入库）

**回滚步骤**：微信公众平台将线上版本回退到上一已发布版本（或重新提交上一版本）；如服务端不兼容先回滚服务端；验证登录、浏览、支付入口隐藏/显示与下载。

## 8. Android 与鸿蒙 App

### 8.1 Android

**前置检查**：`scripts/publish.sh --platform android --mode check`（检查品牌/`ENV=prod`、HBuilderX 5.39、包名 `com.xingchen.weiku`、minSdk 23/targetSdk 36/ABI、权限、图标/启动图、`ANDROID_*` 签名变量与证书文件不在仓库内）。

**步骤**：
1. 运营补齐 Android 图标/启动图；确认包名与微信开放平台/支付商户绑定一致（上架后不可改）。
2. 通过 Vault/环境变量注入 `ANDROID_CERT_FILE`/`ANDROID_CERT_ALIAS`/`ANDROID_CERT_PASSWORD`/`ANDROID_STORE_PASSWORD`（不写仓库）。
3. 人工登录 DCloud 账号（`cli open`），按 `ZWXC-Star/docs/android-harmony-build.md` §4.2 人工执行资源编译与云打包（本脚本只检查并打印命令，不执行云打包）。
4. 用 `cli pack artifact` 下载 APK/AAB，归档并记录 SHA-256；真机矩阵按文档 §5 留证。

**产物路径**：资源产物以 HBuilderX CLI 实际输出为准（通常 `ZWXC-Star/unpackage/dist/build/app-android/`）；APK/AAB 归档至 `.tmp/p3-publish/out/android/` 并记录 SHA-256。

**回滚步骤**：保留上一版 APK/AAB；应用分发渠道撤回/下架新版本并回退上一版；若服务端改动不兼容，先回滚服务端再处理客户端。

### 8.2 鸿蒙

**前置检查**：`scripts/publish.sh --platform harmony --mode check`（检查品牌/`ENV=prod`、HBuilderX 5.39、DevEco Studio、bundleName `com.xingchen.weiku`、本地 `harmony-configs` 配置与 `INTERNET` 权限、`HARMONY_*` 签名变量与文件不在仓库内）。

**步骤**：
1. 打包机安装 HBuilderX 5.39 + DevEco Studio 5.x + 鸿蒙 SDK。
2. 通过 DevEco/HBuilderX 或 Vault 注入本地 `harmony-configs/build-profile.json5` 与 `entry/src/main/module.json5`（不入库）；确认 `bundleName` 与签名证书一致、含 `ohos.permission.INTERNET`。
3. 注入 `HARMONY_STORE_FILE`/`HARMONY_STORE_PASSWORD`/`HARMONY_KEY_ALIAS`/`HARMONY_KEY_PASSWORD`/`HARMONY_CERTPATH`/`HARMONY_PROFILE`，人工登录华为开发者账号。
4. 按 `ZWXC-Star/docs/android-harmony-build.md` §4.3 人工执行 `cli publish app-harmony` 与 `cli pack app-harmony`（本脚本只检查并打印命令）。
5. 归档 `.hap` 并记录 SHA-256；真机按文档 §5.3 留证；鸿蒙支付按 P2-08 先不展示可用购买入口。

**产物路径**：资源产物以 HBuilderX CLI 实际输出为准；`.hap` 归档至 `.tmp/p3-publish/out/harmony/` 并记录 SHA-256。

**回滚步骤**：保留上一版 HAP；华为应用市场撤回/下架新版本并回退上一版；若服务端不兼容先回滚服务端；记录回滚时间、影响范围与遗留问题。

## 9. 发布后回归（必做，留证据）

| # | 回归项 | 期望 | 证据 |
|---|---|---|---|
| R-01 | 支付金额不符 | 回调被拒，订单保持未支付，告警记录 | 日志、订单表 |
| R-02 | 同一 `transaction_id` 重复回调/并发回调 | 只履约 1 次，`payment_record` 与 `entitlement` 不重复 | 接口响应、表计数 |
| R-03 | 权益授予 | 同一权益唯一键拦截，只发 1 次；退款/下架写 `revoked` 保留记录 | 权益表 |
| R-04 | 登录 | 管理端 Session/CSRF/RBAC；C 端微信登录/JWT 正常 | 响应、截图 |
| R-05 | 上传与下载 | 签名直传、私有桶直访拒绝、短时签名下载有效、过期拒绝 | 上传回调日志、对象存储响应 |
| R-06 | C 端关键路径 | 首页/列表/详情/搜索/权益/下载或外链跳转；外链不进小程序；iOS 隐藏购买入口 | 截图、接口响应 |
| R-07 | 健康检查与日志 | `/health` 200；日志无密钥/token/完整手机号；磁盘/内存/备份监控正常 | 健康检查输出、日志抽样、监控截图 |
| R-08 | 4C4G 基线 | 内存 ≤3.2GB、swap ≤1GB、磁盘 ≤80%、API P95 达标（按 1B 验收口径） | 监控截图、压测记录 |

## 10. 当前外部条件与已知缺口（发布前必须补齐）

| 项 | 现状 | 所需外部条件 |
|---|---|---|
| 生产域名/TLS/小程序合法域名 | 未确认（O1） | 用户/业务确认域名归属，运维配置证书与合法域名 |
| 生产 `.env` 与全部凭据 | 未配置（本清单不代填） | 用户/运维按 Vault 注入 `server/.env`；COS、微信支付、支付宝、微信登录/公众号凭据 |
| COS 私有桶真实联调 | 未验证 | 生产 COS 桶 + CAM 子账号 + 真实私有桶联调证据 |
| PHP 8.2 / MySQL 8 运行态 | 当前检查环境无 php/composer | 具备 PHP 8.2 + MySQL 8 的预发/发布机复跑 `scripts/publish.sh --platform server --mode check` 与迁移 |
| HBuilderX 5.39 CLI | 当前环境缺失 | 安装 HBuilderX 5.39 并设置 `HBUILDERX_CLI`；`ENV=prod` 待前端切换提交 |
| 微信小程序 AppID/提审材料 | 未补齐 | 运营在微信公众平台配置 AppID、合法域名、隐私政策、用户协议、类目材料 |
| Android 签名证书与图标/启动图 | 未配置 | 运营/运维提供证书（仓库外）与四套图标/启动图；DCloud 账号登录 |
| 鸿蒙签名/DevEco/Harmony SDK | 未配置 | 打包机安装 HBuilderX 5.39 + DevEco Studio 5.x + 鸿蒙 SDK；Vault 注入 `HARMONY_*` 与本地 `harmony-configs` |
| App 支付 / 鸿蒙支付 SDK | 阶段 3 范围待验证 | 按 P2-07/P2-08 评审后再开启相应端购买入口 |
| 备份加密密钥保管 | 待确认 | 运维在 Vault 中独立保管备份密钥（不与备份同处） |
