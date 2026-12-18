# Android / 鸿蒙构建准备与真机验收清单

> 范围：阶段 3 `p3_android` 切片（仅前端 `ZWXC-Star/`）。
> 基线：`origin/stage2/integration` `568245e`；工作分支 `feat/p3-android`。
> 当前环境：**无 HBuilderX 5.39 / HBuilderX CLI / DevEco Studio / 签名证书 / DCloud 账号**，因此 **构建未执行**；本文件给出已完成的静态核对、可执行构建步骤与待补证据。

## 1. 配置核对结果（`ZWXC-Star/manifest.json`）

| 项 | 现值 / 位置 | 说明 |
|---|---|---|
| 品牌与版本 | `name=星辰微库`、`versionName=1.0.0`、`versionCode=100` | 与 `pages.json` `navigationBarTitleText` 一致；`versionCode` 已由字符串 `"100"` 修正为整数 `100`（uni-app x 要求 integer，升级时需递增） |
| Android 包名占位 | `app.distribute.android.packagename=com.xingchen.weiku` | 2026-12-10 决策值；上架前须与微信开放平台、微信/支付宝商户绑定核对，上架后不可再改 |
| Android SDK 版本 | `app-android.distribute.minSdkVersion=23`、`targetSdkVersion=36` | 对齐 uni-app x 蒸汽模式默认基线（min 23 / target 36）；如需适配特定应用市场，打包前评审后调整并回写本表 |
| Android ABI | `app-android.distribute.abiFilters=["arm64-v8a"]` | 与蒸汽模式默认一致；暂不打包 32 位/x86 |
| Android 权限 | `app-android.distribute.permissions`：`INTERNET`、`ACCESS_NETWORK_STATE` | 仅补齐网络必需权限；未添加存储/相机/定位/电话等敏感权限（`chooseImage`/`chooseFile` 走系统 Picker，下载落应用临时目录后 `openDocument`） |
| Android 图标/启动图 | `app-android.distribute.icons`、`splashScreens` 为空占位 | 属运营素材，按 `docs/07-运维&上线交付文档/上线配置清单.md` 人工补齐 |
| 鸿蒙包名占位 | `app-harmony.distribute.bundleName=com.xingchen.weiku` | 与 Android 包名保持一致；须与华为签名证书申请的 `bundleName` 一致 |
| 鸿蒙设备/架构 | `deviceTypes`、`deviceArchs=["arm64-v8a"]` | 保留现有配置；以 HBuilderX 5.39 可视化界面 / 鸿蒙打包校验为准，如需裁剪在打包前评审 |
| 鸿蒙权限 | 本地 `harmony-configs/entry/src/main/module.json5` 的 `requestPermissions` | 不入库、由本地工程生成；需确认含 `ohos.permission.INTERNET`（如用到网络状态检测再补 `ohos.permission.GET_NETWORK_INFO`） |
| 鸿蒙签名 | 本地 `harmony-configs/build-profile.json5` 的 `app.signingConfigs` | 由 DevEco Studio / HBuilderX 生成或从 Vault 注入，**不入库**（已由 `ZWXC-Star/.gitignore` 忽略） |
| 小程序 / H5 | `mp-weixin`、`h5`、`web` 配置未改动 | `mp-weixin.appid` 仍为 `null`，属 1B 上线门禁（P1B-26），本切片不改 |

### 1.1 签名配置占位（只写键名，不写值）

证书、密码、别名**不得**写入 `manifest.json`、仓库、文档或日志；只允许放环境变量 / Vault / 本机受保护目录。构建时按以下占位由 CI 或 HBuilderX 打包界面注入：

| 端 | 占位（环境变量 / Vault 键名） | 说明 |
|---|---|---|
| Android | `ANDROID_CERT_FILE`、`ANDROID_CERT_ALIAS`、`ANDROID_CERT_PASSWORD`、`ANDROID_STORE_PASSWORD` | 对应 `cli pack` 的 `--android.certfile` / `--android.certalias` / `--android.certpassword` / `--android.storepassword`；文件放仓库外或 Vault 临时挂载 |
| 鸿蒙 | `HARMONY_STORE_FILE`、`HARMONY_STORE_PASSWORD`、`HARMONY_KEY_ALIAS`、`HARMONY_KEY_PASSWORD`、`HARMONY_CERTPATH`、`HARMONY_PROFILE` | 对应 `harmony-configs/build-profile.json5` 中 `app.signingConfigs[].material` 字段；本地生成或从 Vault 注入，禁止提交 |

- 当前值：全部未配置（本环境无凭据）；`manifest.json` 仅保留注释占位，无任何密钥字段。
- 发布前检查：`git grep -nIE 'BEGIN .*PRIVATE KEY|storePassword\s*:|certPassword\s*:|keyPassword\s*:' -- ZWXC-Star ':!ZWXC-Star/docs'` 必须无命中；确认 `harmony-configs/build-profile.json5` 未入库。

## 2. 端差异与条件编译核对（`platform/`、`common/`、`App.uvue`）

| 文件 | 条件编译 / 端分支 | 结论 |
|---|---|---|
| `platform/env.ts` | `clientPlatform()`：`APP-ANDROID→android`、`APP-HARMONY→harmony`、`APP-IOS→ios`、`MP-WEIXIN`、`H5`；`clientOs()`：App 端 `ios/android/other`（Harmony 落 `other`，符合 `openapi.yaml` `X-Client-OS` 枚举） | 通过；Android/鸿蒙上报头正确，未改动小程序/H5 分支 |
| `platform/pay.ts` | `pay()`：`MP-WEIXIN`→JSAPI、`APP-ANDROID \|\| APP-IOS`→`appPay`、`APP-HARMONY`→显式返回「鸿蒙端暂不支持支付」（待决 P2-08，鸿蒙支付 SDK 待验证）、`H5`→`h5Pay`，其余回落提示 | 通过；新增 `APP-HARMONY` 显式分支，不改变 Android/iOS/小程序/H5 行为；`requestWechatPayment` 仍仅 `MP-WEIXIN` |
| `platform/download.ts` | `H5` / `MP-WEIXIN` / `APP-ANDROID \|\| APP-IOS \|\| APP-HARMONY` | 通过；鸿蒙走 App 下载/复制链接兜底 |
| `platform/auth.ts` | 仅 `MP-WEIXIN` 可微信登录，其余端提示不支持 | 符合阶段 1B/2 口径；App 微信登录不在本切片范围 |
| `platform/share.ts`、`cs.ts`、`push.ts`、`update.ts` | 无平台条件编译，空实现占位 | 无影响 |
| `App.uvue` | `APP-ANDROID \|\| APP-HARMONY` 注册 `onLastPageBackPress` / `onExit`（uni-app x 支持：`onLastPageBackPress` 鸿蒙 4.71+、`onExit` 鸿蒙 4.72+，HBuilderX 5.39 满足）；样式 `MP-WEIXIN` / `#ifndef MP-WEIXIN` 仅区分小程序字体与本地字体 | 通过；不影响小程序/H5 |
| `common/router.ts` | `#ifdef APP \|\| MP-WEIXIN \|\| H5` 注册路由守卫；`APP` 在 uni-app x 覆盖 Android/iOS/鸿蒙，`H5` 内记录回跳 | 通过；鸿蒙会启用登录守卫 |
| `common/request.ts`、`storage.ts`、`usePc.ts` | 仅 `H5` 条件块（回跳记录 / `window` / resize）；其余端走通用 `uni` API | 通过；Android/鸿蒙不受 H5 逻辑影响 |
| `pages/`、`pagesSub/` | 无任何 `#ifdef` / `#ifndef` | 通过（符合 AGENTS 6.1-3） |

支持的条件编译平台白名单：`APP`、`APP-ANDROID`、`APP-IOS`、`APP-HARMONY`、`MP-WEIXIN`、`H5`；未使用 `APP-PLUS`、`MP-HARMONY` 等其它标识。

## 3. 静态检查（本次已执行，退出码 0）

在仓库根执行（临时脚本放在 `.tmp/p3-android/check.py`，未入库）：

```bash
# 1) JSON / JSONC 解析 + manifest 字段断言（Android SDK/权限、Harmony bundleName、无密钥字段）
python3 .tmp/p3-android/check.py
# 2) 条件编译配对与平台白名单、pages/ 禁止 #ifdef、密钥扫描、敏感文件扫描
#    均包含在上条脚本中；输出见下
```

本次输出摘要：

```text
JSON_OK manifest.json
JSON_OK pages.json
JSON_OK package.json
JSON_OK package-lock.json
MANIFEST_OK android_sdk=23/36 abi=arm64-v8a perms=2 harmony_bundle=com.xingchen.weiku
COND_OK files=139 directives=62 platforms=['APP', 'APP-ANDROID', 'APP-HARMONY', 'APP-IOS', 'H5', 'MP-WEIXIN']
SECRET_SCAN OK hits=0
SENSITIVE_FILES OK none
ALL_STATIC_CHECKS_PASS
EXIT=0
```

补充的最小复核命令（可独立执行）：

```bash
# 条件编译配对与清单
grep -rnE '#(ifdef|ifndef|endif)' ZWXC-Star --include='*.ts' --include='*.uvue' | wc -l
# pages/ 不得出现条件编译
grep -rnE '#(ifdef|ifndef)' ZWXC-Star/pages ZWXC-Star/pagesSub --include='*.uvue' --include='*.ts' || echo 'OK: no ifdef in pages'
# 敏感文件与密钥扫描
git ls-files ZWXC-Star | grep -iE '\.(keystore|jks|p12|pfx|pem|key|p7b|cer|crt)$|(^|/)\.env$' || echo 'OK: no sensitive files tracked'
git grep -nIE 'BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY|(storePassword|certPassword|keyPassword|appsecret)\s*[:=]' -- ZWXC-Star ':!ZWXC-Star/docs' || echo 'OK: no secret patterns'
```

> 未执行项：HBuilderX 三端编译（`publish web` / `publish mp-weixin` / `publish app`）与真机运行因环境无 HBuilderX，均未执行；本切片不声称编译通过。

## 4. 构建步骤清单

> 以下命令在具备 HBuilderX 5.39 的本地/CI 机器执行，`<repo>` 为仓库根绝对路径；产物 `unpackage/`、`harmony-configs/build-profile.json5`、证书文件均不入库。
> CLI 入口：macOS `/Applications/HBuilderX.app/Contents/MacOS/cli` / Windows `HBuilderX安装目录\cli.exe`（以实际安装路径与 `cli --help` 为准）。

### 4.1 构建前置条件

1. HBuilderX **5.39** 与 CLI 可用：`cli ver` 退出码 0；需要云打包时先 `cli open` 并登录 DCloud 账号。
2. 发布前将 `ZWXC-Star/common/env.ts` 的 `ENV` 由 `dev` 切为 `prod`（P1A-48 / P1B-26 门禁，本切片未改），并确认接口域名 `https://wk.zwxc.cc/api` 可达。
3. 包名确认：`com.xingchen.weiku` 与微信开放平台、支付商户绑定一致；鸿蒙 `bundleName` 与签名证书一致。
4. Android 自有证书与密码、别名由 Vault/环境变量注入；鸿蒙由 Vault 注入 `harmony-configs/build-profile.json5` 及证书文件（均不在仓库内明文保存）。
5. Android 图标/启动图、鸿蒙图标等运营素材已补齐。

### 4.2 Android

```bash
# 1) 运行静态检查（见第 3 节，退出码 0）

# 2) 生成 App 本地打包资源（uni-app x CLI；若 5.39 仅支持旧子命令则退回 publish app --type appResource）
cli publish app-android --type appResource --project "<repo>/ZWXC-Star"

# 3) 云打包 APK/AAB（自有证书；密码从环境变量读取，不在命令历史/日志中回显）
cli pack --project "<repo>/ZWXC-Star" --platform android \
  --android.packagename com.xingchen.weiku \
  --android.androidpacktype 0 \
  --android.certalias "$ANDROID_CERT_ALIAS" \
  --android.certfile "$ANDROID_CERT_FILE" \
  --android.certpassword "$ANDROID_CERT_PASSWORD" \
  --android.storepassword "$ANDROID_STORE_PASSWORD"

# 4) 查询状态 / 下载产物（ticket 以 pack 输出为准）
cli pack status --project "<repo>/ZWXC-Star"
cli pack artifact --project "<repo>/ZWXC-Star" --ticket "<ticket>"
```

验收证据：`cli ver`、`publish` 与 `pack` 退出码、打包日志、APK/AAB 文件名与 SHA-256、签名校验（`apksigner verify --print-certs` 或 HBuilderX 打包日志）。

### 4.3 鸿蒙

```bash
# 1) 生成本地打包 App 资源
cli publish app-harmony --type appResource --project "<repo>/ZWXC-Star"

# 2) 本地打包（需同时具备 HBuilderX 5.39 + DevEco Studio 5.x + 鸿蒙 SDK；先确认 harmony-configs 签名配置已注入）
cli pack app-harmony --project "<repo>/ZWXC-Star"
```

本地 `harmony-configs/` 准备要点（由 DevEco/HBuilderX 生成或 Vault 注入，不入库）：

- `harmony-configs/entry/src/main/module.json5`：`module.requestPermissions` 至少包含 `ohos.permission.INTERNET`；如用到网络状态检测再补 `ohos.permission.GET_NETWORK_INFO`。不要覆盖 HBuilderX 自动生成的其它默认配置，合并后核对。
- `harmony-configs/build-profile.json5`：`app.signingConfigs` 使用 `HARMONY_*` 环境变量对应证书/描述文件，`bundleName` 必须为 `com.xingchen.weiku`（与证书一致），否则报「配置的 bundleName 与签名证书不符」。
- `harmony-configs/AppScope/app.json5`：如存在，`app.bundleName` 保持与 `manifest.json` 一致；HBuilderX 4.31+ 以 `manifest.json` 的鸿蒙包名优先。

验收证据：命令退出码、`.hap` 产物路径与 SHA-256、签名校验结果（DevEco `signing`/打包日志）、真机安装截图。

### 4.4 H5 / 小程序回归（确认 Android/鸿蒙改动不破坏其它端）

```bash
cli publish web --project "<repo>/ZWXC-Star"
cli publish mp-weixin --project "<repo>/ZWXC-Star"
# 旧版 CLI 兼容写法：cli publish web --project "<repo>/ZWXC-Star" 等以 cli --help 为准
```

期望：两条命令退出码 0；`unpackage/dist/build/web/index.html`、`unpackage/dist/build/mp-weixin/project.config.json` 存在；H5 公众号授权回跳、小程序微信登录/支付入口（iOS 隐藏、Android 显示）静态代码路径未被改动。

## 5. 真机验收清单（未执行，待具备设备后逐项留证）

记录模板：设备型号 / 系统版本 / 端（Android APK 或鸿蒙 HAP）/ 构建方式（release）/ 产物 SHA-256 / 操作路径 / 期望 / 证据（截图或日志）/ 结论。

### 5.1 通用（Android 与鸿蒙）

| # | 操作/输入 | 期望结果 | 证据 |
|---|---|---|---|
| G-01 | 安装 release 包并首次启动 | 正常进入首页；无闪退、无白屏；标题/品牌为「星辰微库」 | 截图、`logcat`/HiLog |
| G-02 | 抓包检查请求头 | `X-Client-Platform` 为 `android` / `harmony`；`X-Client-OS` 为 `android` / `other`；`X-App-Code=kb`；无 `tenant_id`；有 `Authorization`（登录后） | 抓包/服务端日志 |
| G-03 | 游客浏览首页、专题、搜索、资源详情 | 列表/详情正常渲染；不再请求 `127.0.0.1` | 截图、请求日志 |
| G-04 | 未登录点击需登录入口 | 被路由守卫拦截并跳登录页；不清空无关本地数据 | 截图 |
| G-05 | 已登录唯一下载免费 hosted 资源（如可测） | 调 `download-url` 后打开文档或提示复制短时链接；不崩溃；过期链接提示重新下载 | 截图、下载日志 |
| G-06 | 弱网/断网访问 | 有网络异常提示；不重复下单/重复请求 | 录屏、日志 |
| G-07 | 权限核对 | 首次启动不弹存储/相机/定位/电话权限；仅网络权限 | 系统权限列表截图 |
| G-08 | 支付入口 | 当前后端契约阶段 2 仍对 App 隐藏购买入口；页面不显示不可用购买按钮，直接调用支付返回明确「暂不支持」提示 | 截图、toast/日志 |

### 5.2 Android 专项

| # | 操作/输入 | 期望结果 | 证据 |
|---|---|---|---|
| A-01 | 首页按返回键一次 | 提示「再按一次退出应用」；2 秒内再按退出应用 | 录屏/日志 |
| A-02 | 连续返回超过 2 秒 | 再次提示，不退出 | 录屏 |
| A-03 | 下载后打开文档（若格式支持） | `openDocument` 系统查看器打开；不支持的格式弹「复制链接」兜底 | 截图 |
| A-04 | 冷启动/热启动切换页面 | 状态保持；无 ANR/闪退 | `logcat` |
| A-05 | 检查安装包信息 | 包名 `com.xingchen.weiku`；`minSdk=23`、`targetSdk=36`；仅 `arm64-v8a`；签名证书指纹与发布证书一致 | `aapt dump badging`、`apksigner` |

### 5.3 鸿蒙专项

| # | 操作/输入 | 期望结果 | 证据 |
|---|---|---|---|
| H-01 | 安装 `.hap` 并启动 | 正常进入首页；无闪退 | 截图、HiLog |
| H-02 | 网络请求 | 首页/详情接口成功（验证 `ohos.permission.INTERNET` 生效） | 抓包/日志 |
| H-03 | 返回手势 / 退出 | 行为与 Android 返回键一致或符合预期（`onLastPageBackPress` 鸿蒙 4.71+）；退出无异常 | 录屏/日志 |
| H-04 | 下载/打开文件 | `downloadFile` + `openDocument` 可用或回落复制链接提示；不崩溃 | 截图 |
| H-05 | 支付入口 | 按 P2-08 「鸿蒙先保 Android」：不展示可用购买入口；支付调用返回明确不支持提示 | 截图、日志 |
| H-06 | 检查安装包信息 | `bundleName=com.xingchen.weiku`；签名与发布证书/描述文件一致；设备类型符合预期 | 打包日志、签名校验 |

## 6. 未完成项与所需外部条件 / 凭据

| 项 | 状态 | 所需条件 |
|---|---|---|
| HBuilderX 三端编译（web / mp-weixin / app） | **构建未执行** | HBuilderX 5.39 + CLI（本环境缺失） |
| Android 资源编译与 APK/AAB 云打包 | **构建未执行** | HBuilderX 5.39 CLI、DCloud 账号登录、`ANDROID_*` 证书/别名/密码（Vault）、最终包名确认、运营图标/启动图 |
| 鸿蒙资源编译与 `.hap` 本地打包 | **构建未执行** | HBuilderX 5.39 + DevEco Studio 5.x + 鸿蒙 SDK、`HARMONY_*` 发布证书/描述文件/密码（Vault）、`harmony-configs` 本地注入、华为开发者账号 |
| 真机矩阵（Android / 鸿蒙） | 未执行 | 至少各 1 台 release 真机（建议 Android ≥2 台），按第 5 节留证 |
| App 登录 / App 支付业务 | 不在本切片 | 待阶段 3 后端契约与实现（`openapi.yaml` App 支付接口）；鸿蒙支付 SDK 可用性待验证（P2-08） |
| 发布配置 | 未改（保持 `dev`） | 正式构建前切 `ZWXC-Star/common/env.ts:10` 为 `prod`；`mp-weixin.appid` 按 1B 门禁另行配置 |
