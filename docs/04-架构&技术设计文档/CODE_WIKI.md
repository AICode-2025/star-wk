# 星辰微库 Code Wiki

> **适用读者**：接手本项目的后端 / 全栈 / 运维同学。
> 本文只描述当前实现与现行约定，不含变更历史。

> ⚠️ **AI 开工必读**：项目规则以根目录 [`AGENTS.md`](../../AGENTS.md) 为最高优先级。前端主线为 **uni-app x 蒸汽模式 + uni-ui-x + TypeScript + Pinia** 工程 `ZWXC-Star`（主包 + `pagesSub/{user,author,trade}` 分包；请求层注入 `X-App-Code`，不传 `tenant_id`）；`xcwk-server/wxapp` 是编译产物，只读参考，不得在其上改造。

---

## 目录

1. [项目总览](#1-项目总览)
2. [运行方式（环境 / 初始化 / 启动 / 部署）](#2-运行方式)
3. [目录结构](#3-目录结构)
4. [框架与请求生命周期](#4-框架与请求生命周期)
5. [API 应用（app/api）](#5-api-应用appapi)
6. [后台应用（app/admin）](#6-后台应用appadmin)
7. [端承载与 CMS 静态站](#7-端承载与-cms-静态站)
8. [CMS 应用、extend 工具库、小程序编译产物](#8-cms-应用extend-工具库小程序编译产物)
9. [数据库设计](#9-数据库设计)
10. [依赖关系](#10-依赖关系)
11. [配置手册](#11-配置手册)
12. [开发规范（新增接口 / 后台模块 / 建表）](#12-开发规范)
13. [已知限制与风险](#13-已知限制与风险)
14. [验证方式](#14-验证方式)
15. [附录：既有文档索引与术语](#15-附录)

---

## 1. 项目总览

### 1.1 一句话定位

本仓库是「**星辰微库知识付费 / 素材变现小程序**」的**自研后端工程 + 参考资产集合**：

- 业务主工程为 `xcwk-server`（ThinkPHP 6 多应用，明文、无加密、可自由修改）；
- 其数据结构与接口契约对齐「梦想贩卖机·变现宝（加密商业版）」；
- 前端主线为 uni-app x 多端工程 `ZWXC-Star`（微信小程序/App/H5/鸿蒙同代码库）；`xcwk-server/wxapp` 为编译产物（只读参考）。
- **端承载**：后端不提供 PHP 模板前台站；PC、H5、微信小程序、App、鸿蒙全部由 `ZWXC-Star` 一套代码承载（首页等页面自带 `isPc` 宽屏分支，通用外壳为 `components/pc-shell.uvue`）。

系统核心业务：**素材（图文/视频/音频/文档/网盘）发布与付费解锁、会员体系、积分签到、分销分润、提现、专题、任务/邀请解锁、后台运营管理**。

### 1.2 顶层目录与只读参考的职责

| 目录 | 职责 | 写入权限 | 说明 |
|---|---|---|---|
| `xcwk-server/` | **自研后端主工程** | 可写（稳定资产） | TP 6.0.16；应用为 `api`（接口）、`admin`（后台）、`index`（CMS 主题模板） |
| `临时文件/` | 唯一临时产物收容所（`tmp/参考源码/分析草稿/截图与导出件/试编译与临时数据库`） | 可写 | 文件直接放入用途目录，尽量不建二级子目录 |
| `临时文件/参考源码/xhcms2-framework/` | 明文框架基线（对照/取件用） | **只读基线，禁止改动** | Gitee `xhcms2`，TP6、`cd_` 前缀、无授权；**不是运行工程** |
| `临时文件/参考源码/梦想贩卖机最新升级版变现宝知识付费小程序独立版+前端/` | 加密商业版参考（后端 `sg_load` 加密、前端编译产物、`数据库/test.sql`） | **禁止修改，只读参考** | 契约/字段/表结构的原始来源 |

> 目录纪律的完整规则见 [`AGENTS.md`](../../AGENTS.md) 与 [`CLAUDE.md`](../../CLAUDE.md)。核心一条：**临时文件只能进 `临时文件/<子目录>`，项目根只放定稿交付件**。

### 1.3 临时区归档布局

`临时文件/` 按用途固定分为 5 个目录；文件直接放在用途目录下，文件名可带日期前缀，尽量不建二级子目录（`参考源码/` 保留原工程目录）。当前归档内容：

```
临时文件/
├─ tmp/                   一次性脚本与日志
│  ├─ import_menu_p4.php
│  ├─ import_my_style.php
│  └─ test_result.txt
├─ 参考源码/              第三方源码与基线（只读，保留原工程目录）
│  ├─ xhcms2-framework/
│  └─ 梦想贩卖机…+前端/
├─ 分析草稿/              分析草稿、过程文档
│  ├─ 验证报告.md
│  └─ 并行开发任务分工方案.md
├─ 截图与导出件/          截图、导出文件、数据库 dump
│  ├─ captcha_preview.png
│  ├─ captcha_sample1.png
│  └─ data.sql
└─ 试编译与临时数据库/    （当前为空）
```

> `参考源码/` 下的 `xhcms2-framework` 与 `梦想贩卖机…` 为只读基线，任何情况下不得写入或修改。

### 1.4 技术栈

| 层 | 技术 | 版本 / 说明 |
|---|---|---|
| 语言 | PHP | 实际运行 8.2.31（`.env` 无版本约束；`composer.json` 写 `>=7.1`） |
| 框架 | ThinkPHP | 6.0.16（`composer.json:20` 为准） |
| 模式 | 多应用 | `api` / `admin` / `index` |
| ORM | think-orm | 2.0.x；大量使用查询构造器 `Db::name()` |
| 鉴权 | JWT（firebase/php-jwt ^6.10） | HS256，claim 含 `uid/app_id/app_code/tenant_id`；见 `extend/utils/Jwt.php` |
| 模板 | think-template | 后台视图与 CMS 主题模板 |
| 后台前端 | Vue 2 + Element UI + axios | `public/assets/element`、`public/assets/js/axios.min.js` |
| 前端主线 | `ZWXC-Star`：uni-app x 蒸汽模式 | `.uvue` + TS + Pinia，vapor/VDOM 兼容 |
| 小程序编译产物（只读参考） | `xcwk-server/wxapp` | uView UI + lime-painter，403 个文件 |
| 数据库 | MySQL | 本机 8.4.9，兼容 5.7；库名 `bxb`，前缀 `cd_`，utf8mb4 / InnoDB |
| 支付 | 微信支付 V2（JSAPI/Native）+ V3 转账 | 原生 cURL 实现，无第三方 SDK |
| 存储 | 阿里云 OSS / 七牛 / 腾讯云 COS / 本地 | `config/my.php` 的 `oss_status` 切换 |
| Excel | PhpSpreadsheet | 后台导出、导入 |

### 1.5 系统架构

```
┌──────────────────────────── 客户端 ─────────────────────────────┐
│  ZWXC-Star（uni-app x 多端同码）              运营后台 (/admin)   │
│  微信小程序 / Android / iOS / H5 / PC / 鸿蒙   Vue2 + Element     │
└───────────────┬──────────────────────────────────┬──────────────┘
                │ POST /api/*                      │ /admin/*
                │ X-App-Code + JWT                 │ Session + RBAC
┌───────────────▼──────────────────────────────────▼──────────────┐
│                   ThinkPHP 6 多应用入口 public/index.php         │
│  app/api                  app/admin                 app/index     │
│  ├ Common 基类             ├ Admin 基类              └ CMS 主题模板 │
│  ├ JwtAuth 中间件          ├ AdminCrud 基类                       │
│  ├ AccessService           ├ 45 个 CRUD 控制器                    │
│  ├ WechatPayService        └ 系统 / 登录 / 总览 / CMS 静态化       │
│  └ 28 个业务控制器                                                │
├──────────────────────────────────────────────────────────────────────┤
│  extend/：utils\Jwt、utils\oss\*、utils\sms\*、org\*、xhadmin\*        │
│  vendor/：topthink/framework 6.0.16、think-orm、firebase/php-jwt …     │
├──────────────────────────────────────────────────────────────────────┤
│  MySQL `bxb`（前缀 cd_，约 47 张表）    public/uploads + 本地/云存储    │
└──────────────────────────────────────────────────────────────────────┘
```

请求链路（API）：

```
HTTP → public/index.php → think\App → 路由(app/api/route/route.php)
     → 中间件 JwtAuth(可选) → 控制器(app\api\controller\*)
     → Service(AccessService / WechatPayService) → Model / Db
     → json({status,msg,data}) → 小程序响应拦截器
```

---

## 2. 运行方式

### 2.1 环境要求

| 项 | 要求 | 本机现状（文档记录） |
|---|---|---|
| PHP | ≥ 8.1，扩展 `pdo_mysql`、`curl`、`mbstring`、`openssl`、`fileinfo`、`gd` | 8.2.31 |
| MySQL | ≥ 5.7，推荐 8.x | 8.4.9 |
| Composer | 非必须（`vendor/` 已随仓库提供） | — |
| 可写目录 | `runtime/`、`public/uploads/` | 需确认 |
| 依赖体积 | `vendor/` 约 57.6 MB | 无需重新安装 |

### 2.2 数据库初始化（新环境）

数据库脚本有明确顺序，**不要导入根目录的 `data.sql`**（那是框架旧 CMS 的演示库 `xhcms3`，与业务表无关）。

```powershell
# 1) 建库
mysql -h 127.0.0.1 -P 3306 -u root -p --default-character-set=utf8mb4 `
  -e "CREATE DATABASE IF NOT EXISTS bxb DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"

# 2) 业务核心表（34 张）
mysql -h 127.0.0.1 -P 3306 -u root -p --default-character-set=utf8mb4 bxb `
  -e "source xcwk-server/database/schema.sql"

# 3) 二期表（热词/文档图标/主题/小程序配置/升级记录/社群，6 张）
mysql ... bxb -e "source xcwk-server/database/schema_p2.sql"

# 4) 补齐原版存在但核心脚本未包含的表（file_cat / upload_config / template /
#    custom_style / mini_upload / sys_update / tenant，7 张）+ 上传配置种子
php database/patch_missing_tables.php

# 5) 后台菜单与授权节点
mysql ... bxb -e "source xcwk-server/database/menu_p2.sql"
mysql ... bxb -e "source xcwk-server/database/menu_p3.sql"
mysql ... bxb -e "source xcwk-server/database/menu_p4.sql"

# 6) 测试前重置数据（可选，保证可重复）
mysql ... bxb -e "source xcwk-server/database/test_reset.sql"
```

脚本清单：

| 文件 | 内容 |
|---|---|
| `database/schema.sql` | 34 张核心表 + 初始数据（后台账号、角色、菜单、会员等级） |
| `database/schema_p2.sql` | 6 张二期表 |
| `database/patch_missing_tables.php` | 补 7 张缺失表并植入上传配置 |
| `database/menu_p2.sql` / `menu_p3.sql` / `menu_p4.sql` | 后台菜单：数据总览 / 业务管理 12 项 / 复刻版全量菜单 |
| `database/test_reset.sql` | 测试数据重置 |
| `临时文件/tmp/` | 一次性导入脚本（import_menu_p4 / import_my_style） |
| `xcwk-server/data.sql` | **旧 CMS 演示数据，勿用于业务库** |

### 2.3 启动与停止

**推荐：双击 `xcwk-server/start.bat`**（自动定位 `php.exe`、推导 `extension_dir`、检查 8899 端口、加载 GD 扩展）。

```bat
php -d "extension_dir=<PHP目录>\ext" -d extension=gd -S 127.0.0.1:8899 -t public public/router.php
```

停止：双击 `stop.bat`。

命令行等价方式：

```powershell
cd xcwk-server
php think run -H 127.0.0.1 -p 8899
# 或
php -S 127.0.0.1:8899 -t public public/router.php
```

> 这是常驻进程，关窗口即停；生产环境请用 Nginx + PHP-FPM。

启动成功判据：

| 地址 | 预期 |
|---|---|
| `http://127.0.0.1:8899/admin/Login/index.html` | 后台登录页 200（实测 200；`/admin/Login/index` 同样可用） |
| `http://127.0.0.1:8899/api/Sucai/findList` | `{"status":200,...}`（POST + `X-App-Code: kb`） |
| `http://127.0.0.1:5173/` | `ZWXC-Star` H5 产物首页 200（本地静态预览，见 2.5） |

> 根路径 `/` 实测返回 JS 跳转到 `/admin/Login/index.html`（`config/app.php:19` 默认应用为 `admin`）。

默认后台账号：**`admin / 123456`**（`start.bat` 与 `DEV_GUIDE.md` 第 11 节一致；该文档第 8 节曾写 `admin123`，属过时描述）。密码算法：`MD5(明文 + config('my.password_secrect'))`。

### 2.4 生产部署

1. Web 根目录指向 `public/`；
2. Nginx 伪静态：`if (!-e $request_filename) { rewrite ^(.*)$ /index.php?s=/$1 last; }`；
3. `runtime/`、`public/uploads/` 可写；
4. `.env` 关闭 `APP_DEBUG`，并关闭 `config/app.php` 的 `show_error_msg`；
5. 修改 `config/my.php` 的 `jwt_secrect`、`password_secrect`；
6. 确认 `pay_mock` 各应用均为 `false` 并填写真实支付参数。

### 2.5 前端 `ZWXC-Star`：环境切换、三端编译与本地预览

**API 基址**：`ZWXC-Star/common/env.ts:9` 当前 `ENV = 'prod'`（发布态）→ `https://wk.zwxc.cc/api`（以 `DIST` 实际派生为准）；本地联调可切回 `'dev'`（`http://127.0.0.1:8899/api`），改回后发布前务必再切回 `'prod'`。

**编译（HBuilderX 5.39 CLI）**：

```powershell
& 'D:\HBuilderX\cli.exe' publish web --project 'ZWXC-Star'
& 'D:\HBuilderX\cli.exe' publish mp-weixin --project 'ZWXC-Star'   # 未传 --upload，仅本地编译
& 'D:\HBuilderX\cli.exe' publish app --type appResource --project 'ZWXC-Star'
```

| 端 | 产物路径（均在 `unpackage/`，已被 `.gitignore` 忽略） |
|---|---|
| Web | `ZWXC-Star/unpackage/dist/build/web` |
| 微信小程序 | `ZWXC-Star/unpackage/dist/build/mp-weixin` |
| App 资源 | `ZWXC-Star/unpackage/resources/app-android`、`app-ios`（另在 `dist/build/app-android`、`app-ios` 有构建中间产物） |

**本地 H5 预览**：`php -S 127.0.0.1:5173 -t ZWXC-Star/unpackage/dist/build/web`。重新编译后 hash chunk 会改名，若浏览器缓存旧 `index.html` 会出现动态导入 404；本地预览可让 `index.html` 禁缓存（本机曾用临时路由 `临时文件/tmp/20261213-preview-router.php`，属一次性辅助脚本，不是项目稳定资产）。

**已知编译告警**：App 端存在大量 `uni:app-uvue-css` ERROR 级提示（不阻断导出），主要是 `100vh/100%` 用于 `min-height`、`position: sticky`、`em` 边距、`inherit`、关系/属性选择器等 uvue 不支持项；清单见 `临时文件/tmp/20261213-hbx-app-dev.log`。

---

## 3. 目录结构

### 3.1 仓库根目录

```
项目根/
├─ xcwk-server/                后端主工程（见 3.2）
├─ ZWXC-Star/                  前端多端工程（uni-app x，见 2.5）
├─ deploy/                     发布脚本：pull.sh / 备份 / 健康检查 / 日志轮转
├─ 临时文件/                   唯一临时产物区（结构见 1.3）
│  ├─ tmp/
│  ├─ 参考源码/
│  ├─ 分析草稿/
│  ├─ 截图与导出件/
│  └─ 试编译与临时数据库/
├─ .trae/
│  ├─ rules/                   TRAE 规则入口
│  ├─ documents/               已批准的实施方案
│  └─ attachments/             用户上传附件（只读）
├─ AGENTS.md                   项目规则（最高优先级）
├─ CLAUDE.md                   规则简版入口
├─ 省TOKEN开发规则.md            TOKEN 规则定稿
├─ openapi.yaml                接口契约唯一事实源
└─ docs/                       项目文档（10 个固定分类）
   ├─ 01-项目规划文档/
   ├─ 02-进度&过程管理文档/     决策台账.md
   ├─ 03-需求&业务文档/
   ├─ 04-架构&技术设计文档/     CODE_WIKI.md（本文件）、参考源商业版-核心契约.md、参考源商业版-数据表结构.md
   ├─ 05-开发文档/              PROJECT_MAP.md
   ├─ 06-测试&验证标准文档/     项目核查综合报告、前后端联调报告
   ├─ 07-运维&上线交付文档/     上线配置清单.md
   ├─ 08-用户&运营文档/
   ├─ 09-资产&合规文档/         legacy-旧工程文档索引.md
   └─ 10-临时产物文档/
```

> 项目根只保留稳定资产与定稿交付件；框架基线与加密商业版参考已归入 `临时文件/参考源码/`，过程文档已归入 `临时文件/分析草稿/`。IDE / 截图工具可能在根目录自动生成 `.screenshots/` 缓存，属工具行为。

### 3.2 `xcwk-server/`（主工程）

```
xcwk-server/
├─ app/
│  ├─ BaseController.php        全局控制器基类（success/error/validate）
│  ├─ Request.php               自定义 Request（极薄）
│  ├─ ExceptionHandle.php       统一异常 → JSON（ValidateException=411 等）
│  ├─ common.php                全局函数（html_in/out、checkData、data_auth_sign、db()…）
│  ├─ middleware.php            全局中间件：仅 SessionInit
│  ├─ event.php / service.php / provider.php / AppService.php
│  ├─ api/                      ★ 小程序接口应用（见第 5 章）
│  │  ├─ controller/            28 个业务控制器 + Common/Base/Error/Jwt/Member
│  │  ├─ middleware/            JwtAuth / SmsAuth / CaptchaAuth
│  │  ├─ service/               AccessService / WechatPayService / MemberService
│  │  ├─ model/                 User / Sucai / SucaiCat / SucaiOrder / Vip / Member
│  │  ├─ config/middleware.php  中间件别名注册
│  │  └─ route/route.php        ★ 全部 API 路由（公开 / 需登录）
│  ├─ admin/                    ★ 运营后台（见第 6 章）
│  │  ├─ controller/            60 个控制器（45 个 extends AdminCrud）
│  │  ├─ middleware/            SetTable/UpTable/SetField/UpField/Delete*（可选模块）
│  │  ├─ model/ service/ validate/
│  │  ├─ route/route.php        仅 Extend/Field 动态建表相关路由
│  │  └─ view/                  Think 模板（Vue2 + Element + axios）
│  ├─ web/                      无（后端不提供模板前台站）
│  └─ index/                    CMS 前台主题模板（见第 7 章）
├─ config/
│  ├─ my.php                    ★ 业务总配置（密钥/支付/分销/积分/上传）
│  ├─ app.php / route.php / database.php / view.php / session.php / cache.php …
├─ database/                    业务表结构、菜单、初始化脚本
├─ extend/
│  ├─ utils/Jwt.php             JWT 工具（与 app/api/controller/Jwt.php 重复，后者为遗留）
│  ├─ utils/oss/{OssService,AliOssService,QnyOssService}.php
│  ├─ utils/sms/{AliSmsService,JisuSmsService,JuheSmsService}.php
│  ├─ org/{Category,Page,PageHtml,Pinyin}.php
│  ├─ listen/{DoLog,ExceptionLog,LoginLog}.php
│  └─ xhadmin/CommonService.php
├─ public/
│  ├─ index.php                 HTTP 唯一入口
│  ├─ router.php                PHP 内置服务器路由脚本
│  ├─ assets/                   element/vue/axios/editor 等后台静态资源
│  ├─ static/cms/               CMS 主题样式与封面图（手写源资产）
│  ├─ index.html                CMS 静态化首页产物（生成文件，不入库）
│  ├─ news/                     CMS 静态化栏目/详情产物（生成文件，不入库）
│  └─ uploads/                  上传目录（需可写）
├─ wxapp/                       微信小程序（uni-app 编译产物，403 文件）
├─ runtime/                     缓存/日志（需可写）
├─ vendor/                      Composer 依赖（TP 6.0.16）
├─ docs/                        接口契约、字段映射、接口覆盖表、CMS 主题方案与预览件
├─ .env                         数据库/时区配置
├─ composer.json / composer.lock
├─ start.bat / stop.bat
├─ DEV_GUIDE.md                 开发与部署说明（权威上手文档）
```

> 过程文档统一归档在 `临时文件/分析草稿/`，完整归档布局见 [1.3 临时区归档布局](#13-临时区归档布局)。

### 3.3 `临时文件/参考源码/xhcms2-framework/`

明文框架基线，用于对照取件（配置、通用工具、CMS、代码生成器）。**不是运行工程**，没有业务表与业务接口。主要目录：

```
临时文件/参考源码/xhcms2-framework/app/admin     框架原生 admin（含 Cms/Sys 生成器）
临时文件/参考源码/xhcms2-framework/app/api       仅示例 Member 接口
临时文件/参考源码/xhcms2-framework/app/index     旧 CMS 前台
临时文件/参考源码/xhcms2-framework/extend        通用扩展
```

### 3.4 `临时文件/参考源码/梦想贩卖机…/`（只读）

```
后端/   ThinkPHP 6.0.12，控制器与核心类被 SourceGuardian 加密（sg_load，≥134 文件）
前端/   wxapp（uni-app 编译产物）
数据库/ test.sql（52 张表，原版权威基线）
教程合集/、变现宝系统介绍.pdf
```

> 该目录仅用于补齐契约与表结构，不参与本工程构建。详细分析见 [`临时文件/分析草稿/变现宝二次开发分析报告.md`](../../临时文件/分析草稿/变现宝二次开发分析报告.md)（该文件名沿用参考源商业包名称）。

---

## 4. 框架与请求生命周期

### 4.1 入口与多应用

- HTTP 唯一入口：`public/index.php` → `vendor/autoload.php` → `(new App())->http->run()`。
- CLI 入口：`xcwk-server/think`（`php think run` 等）。
- `config/app.php`：`default_app = admin`，`with_route = true`，时区 `Asia/Shanghai`。
- URL 形如：
  - `/api/{Controller}/{action}` → `app/api/controller/{Controller}.php`
  - `/admin/{Controller}/{action}` → `app/admin/controller/{Controller}.php`
  - `/` → 默认应用 `admin`（未登录时由后台逻辑跳 `/admin/Login/index.html`）
  - `/index/...` → CMS 应用，仅由后台静态化调用，不对外提供页面路由

### 4.2 路由策略

| 配置 | 值 | 含义 |
|---|---|---|
| `config/route.php` → `url_route_must` | `false` | **默认 PATHINFO 自动路由**；未注册路由也能访问 |
| `pathinfo_depr` | `/` | `/A/b/c` 分段 |
| `url_html_suffix` | `html` | 可带 `.html` 后缀 |
| `default_controller` / `default_action` | `Index` / `index` | 缺省值 |

> 重要：自动路由**不会自动挂鉴权**。需要登录的接口必须在 `app/api/route/route.php` 显式注册并挂 `JwtAuth`。

### 4.3 中间件

| 层级 | 文件 | 内容 |
|---|---|---|
| 全局 | `app/middleware.php` | 仅 `think\middleware\SessionInit`（后台/Web 依赖 session） |
| api 别名 | `app/api/config/middleware.php` | `JwtAuth`、`SmsAuth`、`CaptchaAuth` |
| admin 别名/可选 | `app/admin/config/middleware.php` | 动态建表：`SetTable/UpTable/SetField/UpField/DeleteField/DeleteMenu` |
| 控制器内 | `Admin::initialize()` | 后台登录态 + RBAC 校验 |

### 4.4 控制器基类体系

```
think 框架
└─ app\BaseController (abstract)
   ├─ 提供 $request/$app/$view、validate()、success()、error()、getResponseType()
   ├─ app\admin\controller\Admin extends BaseController
   │   └─ initialize(): 校验 session('admin') + admin_sign；非超管查 cd_access
   │      ├─ app\admin\controller\AdminCrud extends Admin   ← 45 个业务 CRUD 的基类
   │      ├─ app\admin\controller\Login / Index / Base / Dashboard / Biz …
   │      └─ app\admin\controller\{Sucai,User,Vip,Order…} extends AdminCrud
   ├─ app\api\controller\Common (不继承 BaseController，自建轻量基类)
   │   ├─ 构造：读取 param/json body、注入 timestamp、读 successCode/errorCode
   │   ├─ setToken() / ajaxReturn() / ok() / optionalUid()
   │   ├─ 字段映射：mapSucai/mapSucaiList/mapVip/mapCat/mapTopic/mapDocIcon…
   │   └─ Base extends Common（上传/验证码）
   │      └─ Upload extends Base
   └─ app\web\controller\Base（不继承 BaseController，服务端渲染基类）
```

### 4.5 统一响应与错误码

API 返回结构：`{"status": <int>, "msg": "<string>", "data": <mixed>}`。

| status | 含义 | 产生位置 |
|---|---|---|
| `200` | 成功 | `ajaxReturn(config('my.successCode'), ...)` / `ok()` |
| `201` | 鉴权前置错误（缺 token / token 格式错误） | `config('my.errorCode')`、`JwtAuth` 无 token（`JwtAuth.php:20-23`） |
| `101` | 登录过期 | `JwtAuth`（exp < now） |
| `102` | token 失效 | `JwtAuth`（解析/验签失败） |
| `404` | 控制器/方法不存在 | `ExceptionHandle` |
| `411` | 参数/业务校验失败（`ValidateException`） | `ExceptionHandle.php:74-76` |
| `500` | 系统异常 | `ExceptionHandle` / `abort(config('my.error_log_code'))` |

> 前端契约要求 `status` 必须是**数字**（小程序用 `200 !== res.status` 严格比较），`Common::ajaxReturn()` 已强转 `(int)`。

---

## 5. API 应用（app/api）

### 5.1 分层与职责

| 层 | 目录 | 职责 |
|---|---|---|
| 路由 | `route/route.php` | 声明公开接口与需登录接口，挂 `JwtAuth` |
| 中间件 | `middleware/` | JWT 鉴权、短信验证码、图形验证码 |
| 控制器 | `controller/` | 参数校验、编排业务、输出字段映射 |
| 服务 | `service/` | 权益判定（AccessService）、支付（WechatPayService） |
| 模型 | `model/` | 表映射、关联、少量领域方法（`addScore`/`hasPaid`/`isVipValid`） |
| 公共基类 | `controller/Common.php` | 统一入参/出参/字段映射/可选鉴权 |

### 5.2 鉴权：JwtAuth + utils\Jwt

`app/api/middleware/JwtAuth.php::handle($request, \Closure $next)`

1. 从 `Authorization` 头取 token；
2. 无 token → `{status:201,msg:"token不能为空"}`；
3. 非三段式 → `{status:201,msg:"token格式错误"}`；
4. `Jwt::decode()->getClaim('exp') < time()` → `{status:101,msg:"登录过期…"}`；
5. `validate() && verify()` 通过 → **`$request->userInfo = uid`**（注意是 `userInfo`，不是 `uid`）；
6. 异常 → `{status:102,msg:"token失效"}`。

`extend/utils/Jwt.php`（单例，HS256）：

| 方法 | 说明 |
|---|---|
| `getInstance()` | 单例 |
| `setIss/setAud/setSecrect/setExpTime/setUid/setToken` | 链式配置 |
| `encode()` | 生成 token（含 `uid`、`iat`、`exp`） |
| `decode()` | 解析并取 `uid` |
| `validate()` | 校验 iss/aud/id |
| `verify()` | 校验签名 |

可选鉴权：`Common::optionalUid()` 在公开接口（如素材详情）中尝试解析 token，失败返回 `0`，用于「已登录用户判断是否已购」。

### 5.3 权益引擎：`app\api\service\AccessService`

所有「用户能否访问某素材」的判断**必须**走这里，禁止在控制器另写一套。

`AccessService::check(int $userId, array $sucai): array`
返回 `['access'=>bool, 'method'=>string, 'reason'=>string]`，判定顺序固定为：

1. `free`：价格=0、积分为 0、无会员等级、无视频/邀请/会员额度开关；
2. 未登录 → `deny('请先登录')`；
3. `paid`：`sucai_order.pay_status=1`；
4. `score`：`score_order.status=1`；
5. `topic`：素材所属专题已购（`topic_sucai` → `topic_order.pay_status=1`）；
6. `vip_unlock`：`vip_unlock` 有记录；
7. `vip_only`：素材 `vip_id>0` 且用户有效会员等级 ≥ 要求等级；
8. `vip_free`：`is_vip_unlock_open=1` 且当日额度未用完（`cd_vip.free_times`）；
9. `task`：激励视频任务 `task_record.status=1`；
10. `invite`：邀请助力人数 ≥ `sucai.invite_num`；
11. 否则 `deny('尚未解锁该内容')`。

`AccessService::methods(int $userId, array $sucai): array`
返回前端可渲染的解锁按钮列表：`wechat`(price) / `score`(score) / `video` / `invite`(invite_num) / `vip`。

### 5.4 支付封装：`app\api\service\WechatPayService`

| 方法 | 说明 |
|---|---|
| `jsapi(openid, outTradeNo, totalFee, body, notifyUrl='')` | V2 JSAPI 统一下单，返回 `timeStamp/nonceStr/package/signType/paySign` |
| `native(outTradeNo, totalFee, body, notifyUrl='')` | V2 Native 扫码，返回 `code_url` |
| `verifyNotify(string $xml)` | 解析并校验 V2 回调签名，失败抛异常 |
| `notifySuccess()` | 返回成功 XML |
| `transfer(openid, amount, outBillNo, desc)` | V3 商家转账到零钱（需 `api_v3_key` + 商户证书） |
| `isMock()` | 是否处于模拟支付模式 |
| 私有 | `unifiedOrder` / `sign`（V2 字典序+MD5 大写）/ `v3Authorization`（RSA-SHA256）/ `toXml` / `fromXml` / `request` |

配置来源：`config('my.wechart_pay')`；`pay_mock` 开启时跳过真实配置，返回结构正确的假参数。

### 5.5 控制器与接口清单

路由来源：`app/api/route/route.php`。**全部 POST**；现前端 `ZWXC-Star/common/request.ts` 注入 `X-App-Code`/`X-Client-Platform`，**不传 `tenant_id`**（旧 `wxapp` 编译产物才注入 `tenant_id`）。

#### 5.5.1 公开接口（无需 token，38 条路由，以 `route.php` 为准）

| 控制器 | 方法 | 用途 |
|---|---|---|
| User | `qrcodeLogin` | 小程序 code 换 openid，注册/登录并签发 JWT |
| User | `qrcodeBind` | 微信账号绑定到已有账号（用户名+密码） |
| User | `mockLogin` | 开发期一键拿 token（仅 mock 开启，见 `cd_config.pay_mock`） |
| User | `find` | 公开用户资料 |
| User | `getUserInfo` | 无 code 时用可选 token 取当前用户；有 code 时静默登录 |
| User | `updateQrcodeLoginStatus` / `updateQrcodeBindStatus` | 上报扫码状态（写 Cache 供 PC 轮询） |
| Sucai | `findList` | 素材列表（分类/类型/关键词/排序/分页） |
| Sucai | `find` | 素材详情 + 可见性判定 + 解锁方式（未解锁隐藏付费内容） |
| Sucai | `getIndexSuggestSucaiList` | 首页推荐 |
| Sucai | `fieldCountInc` | 浏览量/下载量自增 |
| SucaiCat | `find` / `findList` / `getCatTree` | 分类详情/列表/树 |
| SucaiTopic | `findList` / `find` / `findTopicSucaiList` | 专题列表/详情/专题素材 |
| Vip | `getVipList` / `find` / `getNextVip` / `getVipCardInfo` | 会员套餐 |
| SucaiReportType | `findAll` | 举报类型 |
| ViewLog | `add` | 浏览上报 |
| Swiper | `findList` | 轮播 |
| HotKeyword | `getTopHotKeyword` / `updateHotKeyword` | 热搜词 |
| DocIcon | `findList` | 文档类型图标 |
| MyStyle | `findDefault` | 主题配置 |
| MiniProgram | `getMiniprogramConfig` / `getMiniQrcode` / `getDetailMiniQrcode` | 小程序配置/码 |
| SucaiOrder | `notify` | 微信支付回调（公开，按订单号前缀分发） |

#### 5.5.2 需登录接口（挂 `JwtAuth`，63 条路由，以 `route.php` 为准）

| 业务域 | 控制器 | 方法 |
|---|---|---|
| 用户 | User | `refreshUserInfo`、`saveProfile`、`getUserMobile`、`isUsernameExist`、`upgradeUser`、`findSpreadUserList` |
| 创作者素材 | Sucai | `getMySucaiList`、`publishSucai`、`getAuthorSucaiList`、`getAuthorSucaiCount`、`getSubscribeSucaiList` |
| 素材订单 | SucaiOrder | `wechatPay`、`getSucaiStatus`、`getAuthorOrderCount`、`findList`、`findPurchasedList`、`mockPay` |
| 专题订单 | TopicOrder | `wechatPay`、`createTopicScoreOrder`、`find`、`getTopicOrderStatus`、`mockPay` |
| 统一订单状态 | Order | `queryStatus`（支付结果页轮询，按订单号前缀分派三类订单） |
| 会员订单/额度 | VipOrder、VipUnlock、Vip | `createVipOrder`、`wechatPayVip`、`mockPayVip`；`add`、`getTotalUnlock`、`getTodayUnlock`、`getVipUnlock`；`exchangeByCard` |
| 收藏/关注/举报 | UserFav、Subscribe、SucaiReport | `findList`、`addFav`、`deleteFav`、`find`；`findList`、`subscribe`、`cancel`、`getSubscribeIds`、`isSubscribe`；`add` |
| 积分 | ScoreRecord、ScoreOrder | `findList`、`getTodayScore`、`sign`；`createScoreOrder`、`findByUser` |
| 分销/提现/入驻 | RebateRecord、WithdrawApply、SpreadApply、AuthorApply | `findRebateRecordList`；`findList`、`withdraw`、`getAlreadyWithdraw`；`apply`、`findByUserId`；`apply`、`findByUserId` |
| 任务/邀请 | TaskRecord、InviteRecord | `createTaskRecord`、`getTaskRecord`、`finishVideoTask`、`getDayVideoFinishCount`；`createInviteRecord`、`getUserDayHelpCount` |
| 上传 | Upload | `upload`（继承 `Base::upload`） |

> `app/api/controller/Member.php`、`service/MemberService.php`、`controller/Jwt.php` 为框架遗留示例/重复实现，未在路由中暴露，可视为死代码。

### 5.6 核心业务流程

#### 5.6.1 登录

```
小程序 wx.login → code
  → POST /api/User/qrcodeLogin {code, nickname, headimg, sex, district, pid}
  → User::loginByCode() → codeToOpenid()（code2Session）
  → 查/建 cd_user（记录 pid 分销上级）
  → Common::setToken(uid) → JWT (30d)
  → 返回 {status:200, token, userinfo, data}
  → 前端存 token / userinfo
PC 扫码：web 端轮询 Cache `qr_login_{token}`，小程序上报 updateQrcodeLoginStatus
```

关键私有方法：`User::loginByCode()`、`codeToOpenid()`、`getAccessToken()`、`isVipValid()`。

#### 5.6.2 素材解锁与支付

```
POST /api/Sucai/find {sucai_id}
  → AccessService::check() / methods()
  → 未解锁：pay_content / sucai_pan / sucai_pan_code 置空
  → 返回 is_access / access_type / unlock_list / is_fav

POST /api/SucaiOrder/wechatPay {sucai_id}
  → AccessService::check() 已解锁则直接返回
  → 创建 cd_sucai_order（pay_status=0）
  → WechatPayService::jsapi() → 五参数 → wx.requestPayment
  → 微信回调 /api/SucaiOrder/notify → markPaid()
      ├─ 订单置已支付
      ├─ settleRebate() 分润
      └─ 支付奖励积分（cd_config.pay_score）
```

`SucaiOrder::notify()` 按订单号前缀路由：`V`→会员订单 `markPaidVip()`；`T`→专题订单；其他→素材订单 `markPaid()`。

#### 5.6.3 分润（`SucaiOrder::settleRebate`）

- 直推一级：`buyer.pid`，比例 `my.distri.first_per`（默认 10%）→ `rebate_type=1`
- 间接二级：`buyer.pid.pid`，比例 `my.distri.second_per`（默认 5%）→ `rebate_type=2`
- 创作者：`sucai.user_id`，比例默认 70%（`author_distri_rate` / `my.distri.author_per` 可覆盖）→ `rebate_type=3`
- 写 `cd_rebate_record` 并给 `cd_user.money` 加款
- 开关：`my.distri.is_open`

#### 5.6.4 会员开通（`VipOrder::markPaidVip`）

订单置已支付 → 取 `cd_vip` → 续期（已有效则从 `expiretime` 叠加，否则从当前时间）→ 写 `user.vip_id/expiretime` → 赠 `bonus_score` 积分。

#### 5.6.5 积分

- 签到：`ScoreRecord::sign()`，每日一次，积分值 `my.score.sign`（默认 10），写 `score_record.type=1`；
- 购买奖励：`type=2`（`cd_config.pay_score`）；
- 开通会员：`type=4`（`vip.bonus_score`）；
- 积分兑换素材：`ScoreOrder::createScoreOrder()`，`type=5`，写 `score_order.status=1`；
- 积分升级会员：`User::upgradeUser()`，`type=6`，写 `user_upgrade`；
- 统一入口：`app\api\model\User::addScore($userId,$score,$type,$remark,$sucaiId,$orderNo,$inviteUserId)`，事务内 `Db::raw('user_score + (x)')` + 写流水。

#### 5.6.6 提现（`WithdrawApply::withdraw`）

校验金额 ≥ `min_withdraw`(3) 且 ≤ `user.money` → 禁止重复待审 → 手续费 `withdraw_rate`(5%) → 事务内扣 `user.money` + 建 `withdraw_apply(pay_status=0)` → 后台审核；≥ `verify_money`(200) 需人工审核。

#### 5.6.7 任务与邀请

- 激励视频：`TaskRecord::finishVideoTask()`，每日上限 `cd_miniprogram.day_video_limit`（默认 2），写 `task_record.status=1`；
- 邀请助力：`InviteRecord::createInviteRecord()`，禁止自助力/重复助力，每日上限 `day_help_limit`（默认 20），助力数达标即解锁。

### 5.7 模型清单（app/api/model）

| 模型 | 表 | 主键 | 关键方法 |
|---|---|---|---|
| User | `cd_user` | user_id | `isVipValid()`、`addScore()` |
| Sucai | `cd_sucai` | sucai_id | `author()`、`cat()`、`isFree()` |
| SucaiCat | `cd_sucai_cat` | sucai_cat_id | `sucai()`、`tree()` |
| SucaiOrder | `cd_sucai_order` | sucai_order_id | `sucai()`、`user()`、`makeOrderNo()`、`hasPaid()` |
| Vip | `cd_vip` | vip_id | 基础映射 |
| Member | `cd_member`（框架示例） | member_id | 未路由，遗留 |

---

## 6. 后台应用（app/admin）

### 6.1 鉴权与 RBAC

`app/admin/controller/Admin.php::initialize()`：

1. `$admin = session('admin')`；`admin_sign` 与 `data_auth_sign($admin)` 比对，防篡改；
2. 未登录且非 `Login` 控制器 → 输出 JS 跳转登录页；
3. 非超级管理员（`role_id != 1`）→ 校验 `session('admin.nodes')` 是否包含当前 `app/controller/action`；
4. `event('DoLog')` 写操作日志；
5. 把 `cd_config` 读入 `config('xhadmin')`（站点配置）。

登录：`app/admin/controller/Login.php::checkLogin()`

- 查 `cd_admin_user` join `cd_role`，密码 `md5(明文 + password_secrect)`；
- 校验账号/角色状态；
- 载入 `cd_access` 权限节点到 session；
- 写登录日志 `event('LoginLog')`。

验证码：`Login::verify()` 把 `think-captcha` 返回的 base64 转 PNG 输出，同时把 key 存 session；`config('my.login_captcha')` 控制是否校验。

### 6.2 通用 CRUD 基类 `AdminCrud`

几乎所有业务后台控制器都继承它，只需配置属性即可获得完整 CRUD：

```php
protected $table = 'sucai';
protected $pk = 'sucai_id';
protected $searchFields = ['sucai_status', 'sucai_cat_id', ...]; // 精确搜索
protected $likeFields = ['title'];                               // 模糊搜索
protected $fieldMap = ['createtime' => 'create_time'];           // 视图字段 ↔ 真实字段
protected $alias = 't';
protected $listFields = 't.*,u.nickname,u.headimg';
protected $defaultOrder = 't.sucai_id desc';
protected $exportTitles = ['sucai_id' => '编号', ...];
```

提供动作：

| 方法 | 说明 |
|---|---|
| `index()` | GET 渲染视图；POST 返回列表 JSON |
| `indexData()` | 列表数据（子类可追加下拉选项） |
| `getUpdateInfo()` / `detail()` / `find()` | 详情 |
| `add()` / `update()` / `delete()` | 增删改 |
| `updateExt()` | 单字段更新（开关/排序） |
| `batupdate()` | 批量更新 |
| `dumpdata()` | 分页导出（前端循环拉取直到空） |
| `getFieldList()` | 表单下拉选项 |

内部机制：`toViewKeys()` / `toRealKeys()` 双向字段映射；`filterColumns()` 过滤表中不存在字段；`resolveOrder()` 解析前端排序。

### 6.3 控制器分组（60 个）

| 分组 | 控制器 |
|---|---|
| 基础设施 | `Admin`（基类）、`AdminCrud`（CRUD 基类）、`Login`、`Index`、`Base`、`Error` |
| 数据面板 | `Dashboard`、`Biz`、`TenantDataPanel`、`ZzSelftest` |
| 素材内容 | `Sucai`、`SucaiCat`、`SucaiType`、`SucaiTopic`、`TopicSucai`、`SucaiReport`、`SucaiReportType`、`File`、`FileCat`、`Template` |
| 交易订单 | `SucaiOrder`、`TopicOrder`、`VipOrder`、`ScoreOrder`、`WithdrawApply`、`RebateRecord` |
| 用户会员 | `User`、`Adminuser`、`Member`、`Vip`、`VipCard`、`VipUnlock`、`UserUpgrade`、`UserFav`、`Subscribe`、`ViewLog`、`ScoreRecord`、`TaskRecord`、`InviteRecord` |
| 分销/入驻 | `SpreadApply`、`AuthorApply` |
| 运营配置 | `Baseconfig`、`Swiper`、`HotKeyword`、`DocIcon`、`MyStyle`、`CustomStyle`、`MiniProgram`、`MiniUpload`、`SocialGroup`、`Uploadconfig`、`Template`、`SysUpdate` |
| 权限/系统 | `Role`、`Node`、`Log`、`Tenant`、`Extend`、`Field`、`FormData`、`Upload` |

其中 **45 个** `extends AdminCrud`：Adminuser、AuthorApply、Baseconfig、CustomStyle、DocIcon、File、FileCat、HotKeyword、InviteRecord、Log、MiniProgram、MyStyle、MiniUpload、Node、RebateRecord、Role、ScoreOrder、ScoreRecord、SocialGroup、SpreadApply、Subscribe、Sucai、SucaiCat、SucaiOrder、SucaiReport、SucaiReportType、SucaiTopic、SucaiType、Swiper、SysUpdate、TaskRecord、Template、Tenant、TopicOrder、TopicSucai、Uploadconfig、User、UserFav、UserUpgrade、ViewLog、Vip、VipCard、VipOrder、VipUnlock、WithdrawApply。

### 6.4 视图与前端技术

- 模板引擎：`think-template`，标签 `{` `}`，后缀 `.html`；
- 布局：`view/common/container.html`（主框架）、`left.html`（菜单）；
- 技术：Vue 2 + Element UI + axios（`axios.post(base_url + '/Sucai/index')`）；
- 菜单：`cd_node`（`is_menu=1` 显示；`pid` 组树；`val` 为 `admin/Controller/action`）；权限：`cd_access`。

### 6.5 数据总览

| 控制器 | 方法 | 说明 |
|---|---|---|
| `Dashboard` | `index` / `data` | 用户、素材、订单收入、待审申请等统计 JSON |
| `Index` | `index` / `main` / `normal` | 后台框架页 + 首页卡片与近 15 天趋势（`mainData`） |
| `Biz` | `index` / `lists` / `detail` / `setStatus` | 通用业务列表（12 张表白名单），支持关键词搜索与状态变更 |

`Biz` 白名单：user、sucai、sucai_cat、sucai_order、vip、vip_order、topic_order、withdraw_apply、rebate_record、spread_apply、author_apply、score_record。

---

## 7. 端承载与 CMS 静态站

### 7.1 端承载

- 后端不提供 PHP 模板前台站，`xcwk-server/app/` 只有 `api`、`admin`、`index` 三个应用。
- PC、H5、微信小程序、Android、iOS、鸿蒙全部由 `ZWXC-Star` 一套代码适配：页面内用 `isPc` 分支处理宽屏布局，通用 PC 外壳为 `ZWXC-Star/components/pc-shell.uvue`。
- 小程序上传走微信 CI（`xcwk-server/tools/miniprogram-ci`），项目目录为 `ZWXC-Star/unpackage/dist/build/mp-weixin`。

### 7.2 CMS 静态站

- 前台模板：`xcwk-server/app/index/config/view.php` + `app/index/view/index/{index,list,detail}.html`，主题名取 `xhadmin.default_themes`。
- 静态化入口：后台 `xcwk-server/app/admin/controller/Cms/DoHtml.php`（首页 / 栏目列表 / 详情），模板标签与数据聚合见 `extend/taglib/FragmentTag.php` 与 `app/admin/service/Cms/SiteService.php`。
- 产出位置：站点根 `public/index.html`、`public/news/*.html`；样式为 `public/static/cms/style.css`。
- 生成文件不入库；前端 `api/` 不调用 CMS 接口。

---

## 8. CMS 应用、extend 工具库、小程序编译产物

### 8.1 `app/index`（CMS 前台主题模板）

- 内容模型：`catagory` / `content` / `form` 等，沿用 xhcms 原生 CMS 表结构（`cd_catagory`、`cd_content`、`cd_frament`、`cd_position`）。
- 该应用只提供主题模板与标签渲染，由后台 `Cms\DoHtml` 调用生成静态页，不对外提供页面路由；访问根路径 `/` 进入 `admin`（`config/app.php` 的 `default_app = admin`）。
- 主题模板、样式与产出位置见 [7.2 CMS 静态站](#72-cms-静态站)。

### 8.2 `extend/` 工具库

| 目录/类 | 说明 |
|---|---|
| `utils/Jwt.php` | JWT 单例工具（HS256） |
| `utils/oss/OssService.php` | 存储门面：按 `oss_status` 分发到本地/阿里/七牛 |
| `utils/oss/AliOssService.php` / `QnyOssService.php` | 阿里云 OSS / 七牛实现 |
| `utils/sms/AliSmsService.php` / `JisuSmsService.php` / `JuheSmsService.php` | 短信三家实现 |
| `org/Category.php` | 无限分类树 |
| `org/Page.php` / `PageHtml.php` | 分页 / 静态化分页 |
| `org/Pinyin.php` | 汉字转拼音 |
| `taglib/FragmentTag.php` | CMS 模板标签 |
| `listen/DoLog.php` / `LoginLog.php` / `ExceptionLog.php` | 后台操作/登录/异常日志事件 |
| `xhadmin/CommonService.php` | 框架通用服务基类 |

### 8.3 `wxapp/` 微信小程序（编译产物）

```
wxapp/
├─ app.js / app.json / app.wxss
├─ siteinfo.js          ★ 换服务器只改这里：api_url / base_url / tenant_id
├─ project.config.json
├─ pages/               主包：author / common / index / my / resource / vip
├─ components/          自定义组件
├─ uni_modules/         uview-ui、lime-painter
├─ sucaiTopic/          分包：专题
├─ templete/            分包：模板详情
├─ userPage/            分包：我的收藏
└─ static/
```

- 本节描述的是微信小程序编译产物，仅作业务/契约参考；前端主线为 `ZWXC-Star`，见第 1 章与 `docs/05-开发文档/PROJECT_MAP.md`。
- 当前 `siteinfo.js` 指向 `http://127.0.0.1:8899/api`、`base_url=http://127.0.0.1:8899`、`tenant_id=1`；
- 请求封装在 `common/vendor.js`：统一 POST，自动注入 `tenant_id`，携带 `Authorization: token`（编译产物行为，与 `ZWXC-Star` 不同）；
- 响应约定：`status==200` 成功；`101` 提示登录过期并 3 秒后 `reLaunch` 首页；其余 toast `msg`；
- **这是编译产物，没有 `.vue` / `manifest.json` / `src/`**。深度改造请用 `ZWXC-Star` 工程；本节文件只读，不做二次开发。

---

## 9. 数据库设计

### 9.1 总览

- 库名：`bxb`；前缀：`cd_`；引擎 InnoDB；字符集 `utf8mb4`；金额统一 `decimal`；时间统一 int 时间戳。
- 业务表约 **47 张**：`schema.sql` 34 + `schema_p2.sql` 6 + `patch_missing_tables.php` 7。
- 物理外键未启用，关系全部为**逻辑外键**；每表保留 `tenant_id` 支持多租户（当前未强制全局过滤）。

### 9.2 表清单（按业务域）

| 业务域 | 表 |
|---|---|
| 用户与会员（13） | `user`、`vip`、`vip_order`、`vip_card`、`vip_unlock`、`user_upgrade`、`user_fav`、`author_apply`、`spread_apply`、`subscribe`、`score_record`、`score_order`、`tenant` |
| 内容素材（14） | `sucai`、`sucai_cat`、`sucai_type`、`sucai_topic`、`topic_sucai`、`sucai_report`、`sucai_report_type`、`task_record`、`invite_record`、`social_group`、`swiper`、`hot_keyword`、`doc_icon`、`view_log` |
| 订单与交易（6） | `sucai_order`、`topic_order`、`vip_order`、`score_order`、`rebate_record`、`withdraw_apply` |
| 运营配置（7） | `config`、`miniprogram`、`my_style`、`custom_style`、`upload_config`、`sys_update`、`template` |
| 文件（3） | `file`、`file_cat`、`mini_upload` |
| 权限与系统（6） | `admin_user`、`role`、`access`、`node`、`extend`、`log`（动态建表模块另需 `cd_field`，当前业务库未建） |

### 9.3 核心表字段说明

#### `cd_user`（用户主表）

| 字段 | 类型 | 说明 |
|---|---|---|
| `user_id` | int PK | 用户 ID |
| `openid` / `unionid` | varchar(64) | 微信标识；`openid` 唯一 |
| `nickname` / `headimg` | varchar | 昵称/头像 |
| `username` / `password` | varchar | 账号登录（Web/绑定用） |
| `mobilephone` / `realname` / `wechat` | varchar | 资料 |
| `alipay_account` / `alipay_qrcode` | varchar | 提现账户 |
| `vip_id` / `expiretime` | int | 会员等级与到期时间戳 |
| `user_score` | decimal(12,2) | 积分余额 |
| `money` | decimal(12,2) | 可提现余额 |
| `pid` | int | 上级推荐人（自关联分销链） |
| `is_spread` / `is_author` / `is_author_verify` / `is_virtual_author` | tinyint | 身份标记 |
| `status` | tinyint | 1 正常 / 0 禁用 |
| `tenant_id` / `create_time` / `update_time` | int | 多租户与时间 |

#### `cd_sucai`（素材主表，40 字段）

- 分类/类型：`sucai_cat_id`、`sucai_type_id`（1 图文 / 2 视频 / 3 音频 / 4 文档 / 5 网盘）
- 内容载体：`sucai_content`、`sucai_images`(JSON)、`sucai_video`、`sucai_audio`、`sucai_doc`、`sucai_pan`、`sucai_pan_code`
- 付费拆层：`free_content`、`pay_content`
- 试看：`trial_doc`、`trial_doc_page`、`audio_free_second`、`video_free_second`
- 价格：`sucai_price`、`sucai_virtual_price`（划线价）、`sucai_score`（积分价）
- 解锁开关：`is_open_video`、`is_open_invite` + `invite_num`、`is_vip_unlock_open`、`vip_id`（会员专属等级）
- 运营：`view_count`、`download_count`、`share_count`、`is_top`、`is_suggest`、`sucai_status`、`sucai_keyword`、`FULLTEXT(title,sucai_keyword)`

#### `cd_sucai_order` / `cd_topic_order` / `cd_vip_order`

| 表 | 订单号字段 | 前缀 | 金额字段 | 状态字段 |
|---|---|---|---|---|
| `cd_sucai_order` | `sucai_order_no`（唯一） | 纯时间戳+随机 | `price` | `pay_status` 0/1、`pay_type` 1微信 2支付宝 3积分 |
| `cd_topic_order` | `topic_order_no` | `T`（微信）/`TS`（积分） | `price` | `pay_status` |
| `cd_vip_order` | `vip_order_no` | `V` | `price` | `pay_status` |

> `SucaiOrder::notify()` 依赖前缀区分订单类型，新增订单类型时必须同步扩展该分发逻辑。

#### `cd_rebate_record`（分润）

`order_no`、`user_id`（受益人）、`rebate_user_id`（下单人）、`rebate_item`、`rebate_money`、`rebate_type`（1 直推 / 2 间接 / 3 创作者 / 4 创作者 VIP）、`sucai_id`、`tenant_id`、`create_time`。

#### `cd_withdraw_apply`（提现）

`withdraw_apply_no`、`user_id`、`apply_money`、`fee`、`real_money`、`pay_type`、`pay_status`（0 待审核 / 1 已发放 / 2 已拒绝）、`wx_realname`、`alipay_account`、`ali_realname`。

#### `cd_node` / `cd_access`（后台菜单与权限）

- `node`：`id`、`title`、`val`（`admin/Controller/action`）、`pid`、`sortid`、`status`、`is_menu`、`icon`
- `access`：`role_id` + `purviewval`（即 node.val）
- 授权按 `val`（授权键）而不是 `id`：`Base::getRoleMenus` 输出 `access=val`、`role/update.js` 用 `node-key="access"`，因此 `val` 全局唯一（容器用 `#<模块>` 占位也必须唯一，Node 控制器新增/修改时校验）；权限为登录快照（`Login.php:67-71` 写入 `session('admin.nodes')`），改节点或角色后需重新登录才生效。
- 菜单脚本：`menu_p2.sql`（数据总览）、`menu_p3.sql`（业务管理 12 项）、`menu_p4.sql`（复刻全量菜单与按钮级节点）

### 9.4 关系图（逻辑外键）

```
cd_tenant 1 ── tenant_id ──> 几乎所有业务表

cd_user 1 ── pid ──> cd_user（自关联，分销链）
cd_user 1 ── vip_id ──> cd_vip
cd_user 1 ──< cd_sucai_order / cd_topic_order / cd_vip_order / cd_score_order
             cd_rebate_record / cd_withdraw_apply / cd_user_fav / cd_subscribe
             cd_view_log / cd_task_record / cd_invite_record / cd_spread_apply
             cd_author_apply / cd_vip_unlock / cd_user_upgrade / cd_score_record

cd_sucai_cat 1 ──< cd_sucai >── 1 cd_sucai_type
cd_sucai 1 ──< cd_sucai_order / cd_score_order / cd_task_record / cd_invite_record
cd_sucai 1 ──< cd_topic_sucai >── 1 cd_sucai_topic
cd_sucai_topic 1 ──< cd_topic_order

cd_sucai_order.sucai_order_no ┈逻辑┈ cd_rebate_record.order_no
cd_admin_user ── role_id ──> cd_role ──< cd_access >── cd_node
```

### 9.5 枚举速查

| 枚举 | 取值 |
|---|---|
| `pay_type` | 1 微信 2 支付宝 3 积分 |
| `pay_status`（订单） | 0 待支付 1 已支付 |
| `pay_status`（提现） | 0 待审核 1 已发放 2 已拒绝 |
| `sucai_type_id` | 1 图文 2 视频 3 音频 4 文档 5 网盘 |
| `rebate_type` | 1 直推 2 间接 3 创作者 4 创作者 VIP |
| `score_record.type` | 1 签到 2 购买奖励 4 开通会员 5 积分兑换 6 积分升级（3 为历史保留） |
| `spread_apply.status` / `author_apply.status` | 0 待审 1 通过 2 拒绝 |
| `sucai_status` | 1 上架 0 下架 |

---

## 10. 依赖关系

### 10.1 Composer 依赖（`composer.json`）

| 包 | 版本约束 | 用途 |
|---|---|---|
| `topthink/framework` | `6.0.16`（`composer.json:20`） | 核心框架 |
| `topthink/think-orm` | `2.0.*-dev` | ORM |
| `topthink/think-multi-app` | `^1.0` | 多应用 |
| `topthink/think-template` / `think-view` | `^2.0` / `^1.0` | 模板与视图 |
| `topthink/think-captcha` | `^3.0` | 验证码（被改造为返回 `{key,img}`） |
| `topthink/think-image` | `^1.0.7` | 图片处理 |
| `aliyuncs/oss-sdk-php` | `^2.3` | 阿里云 OSS |
| `qiniu/php-sdk` | `^7.2` | 七牛 |
| `firebase/php-jwt` | `^6.10`（`composer.json:29`） | JWT |
| `phpoffice/phpspreadsheet` | `^1.4` | Excel |
| `symfony/var-dumper`（dev） | `^4.2` | 调试 |

> 依赖版本以 `composer.json` / `composer.lock` 为准。**不要执行 `composer update` 覆盖 vendor**，除非先验证 PHP 8.2 兼容性。

### 10.2 模块调用关系

```
app/api/controller/*
  ├─ Common (响应/映射/optionalUid)
  ├─ middleware/JwtAuth → extend/utils/Jwt → firebase/php-jwt
  ├─ service/AccessService → model/{User,SucaiOrder} + Db(sucai/score_order/topic/vip/task/invite)
  ├─ service/WechatPayService → 微信 V2/V3 HTTP API
  ├─ model/{User,Sucai,SucaiCat,SucaiOrder,Vip}
  └─ Db → MySQL(cd_*)

app/admin/controller/*
  ├─ Admin → session + cd_access + cd_node + cd_config
  ├─ AdminCrud → Db(任意业务表)
  ├─ service/*（框架 CRUD 生成器、Cms、Role/User/Node/Log）
  └─ view/*（Think 模板 + Vue2/Element/axios）

app/index/view/index/*（CMS 主题模板）
  └─ 由 app/admin/controller/Cms/DoHtml 调用，生成 public/index.html 与 public/news/*.html

public/index.php → think\App → 路由/中间件/控制器
config/my.php ← 被 API/后台/支付/上传共同读取
```

### 10.3 外部服务依赖

| 服务 | 用途 | 配置位置 | 当前状态 |
|---|---|---|---|
| 微信小程序 `code2Session` | 登录换 openid | `my.mini_program` | 未填 → 用 `mockLogin` 联调 |
| 微信支付 V2 JSAPI/Native | 下单、回调 | `my.wechart_pay` | 未填 → 用 mock 联调；`pay_mock` 默认 `false`，生产强制关闭 |
| 微信支付 V3 转账 | 提现打款 | `my.wechart_pay.api_v3_key/cert/key` | 未启用 |
| 微信小程序码 | 生成二维码 | `my.mini_program` | 待填 |
| 阿里云 OSS / 七牛 / 腾讯 COS | 文件存储 | `my.oss_*` | `oss_status=false`（本地） |
| 短信（聚合/极速/阿里） | 验证码/通知 | `my.*_sms_*` | 未填 |

---

## 11. 配置手册

### 11.1 `.env`

```ini
APP_DEBUG = true
[APP]
DEFAULT_TIMEZONE = Asia/Shanghai
[DATABASE]
TYPE = mysql
HOSTNAME = 127.0.0.1
DATABASE = bxb
USERNAME = root
PASSWORD = ******        ; 见本机 .env，勿在公开文档中留存明文
PREFIX = cd_
HOSTPORT = 3306
CHARSET = utf8mb4
DEBUG = true
[LANG]
default_lang = zh-cn
```

> ⚠️ `.env` 含明文数据库密码；生产环境需替换并禁止提交到公开仓库。

### 11.2 `config/my.php` 关键项

| 分组 | 键 | 默认值 | 说明 |
|---|---|---|---|
| 基础 | `upload_dir` / `upload_subdir` | `./uploads` / `Ym` | 本地上传路径 |
| 基础 | `nocheck` | 后台登录/验证码/上传等 9 条 | 后台免鉴权白名单 |
| 基础 | `password_secrect` | `CHANGE_ME_PASSWORD_SECRET` | 后台密码盐，**上线必须改** |
| 基础 | `login_captcha` | `false` | 后台登录验证码开关 |
| 返回码 | `successCode` / `errorCode` | `200` / `201` | 成功 / 业务错误 |
| 返回码 | `jwtExpireCode` / `jwtErrorCode` | `101` / `102` | 过期 / 失效 |
| JWT | `jwt_expire_time` | `86400*30` | 30 天 |
| JWT | `jwt_secrect` | `CHANGE_ME_JWT_SECRET_32CHARS` | **上线必须换随机值** |
| JWT | `jwt_iss` / `jwt_aud` | `client.xhadmin` / `server.xhadmin` | 签发者/受众 |
| 上传 | `api_upload_ext` / `api_upload_max` | 图片/视频/文档/压缩包；200MB | 类型与大小 |
| 上传 | `upload_hash_status` | `true` | MD5 去重 |
| 上传 | `api_upload_auth` | `true` | API 上传校验 token |
| 小程序 | `mini_program.app_id/secret` | 空 | 支付与登录 |
| 支付 | `wechart_pay.app_id/mch_id/key/api_v3_key/cert_path/key_path/notify_url` | 空 | 支付与转账 |
| 支付 | `pay_mock` | `false`（`config/my.php:120`；实际开关已迁 `cd_config`，按 app 区分） | 开发模拟支付；生产强制关闭 |
| 分销 | `distri.is_open` | `true` | 分润总开关 |
| 分销 | `distri.first_per` / `second_per` | `0.10` / `0.05` | 一级/二级比例 |
| 分销 | `withdraw_rate` / `min_withdraw` / `verify_money` | `0.05` / `3.00` / `200.00` | 提现规则 |
| 积分 | `score.sign/vip/invite/publish/publish_limit` | `10/100/30/30/3` | 积分规则 |
| 存储 | `oss_status` / `oss_default_type` | `false` / `qiniuyun` | 本地或云存储 |

### 11.3 上线前必改清单

- [ ] 确认 `pay_mock` 各应用均为 `false`（`config/my.php` 默认 `false`，实际开关在 `cd_config`）
- [ ] 填写 `wechart_pay` 全部参数（appid / mch_id / key / api_v3_key / 证书 / notify_url）
- [ ] 填写 `mini_program` appid / secret
- [ ] 更换 `jwt_secrect`、`password_secrect`（改盐后所有后台密码需重算）
- [ ] 修改后台默认账号密码
- [ ] 关闭 `APP_DEBUG`、`show_error_msg`、Html Trace
- [ ] 删除测试素材/分类/用户
- [ ] 确认依赖目录只有 `vendor/`，无遗留副本

---

## 12. 开发规范

### 12.1 新增 API 接口

1. **控制器**：`app/api/controller/Xxx.php extends Common`，公开方法即接口；
2. **取当前用户**：`$uid = (int) $this->request->userInfo;`
3. **输出**：优先 `$this->ok($data, $msg)`（保留 null/0/空串语义）或 `$this->ajaxReturn(...)`；
4. **路由**：在 `app/api/route/route.php` 的 `$public` 或 `$auth` 数组追加 `'Xxx/action'`；
   - 需登录必须进 `$auth`（挂 `JwtAuth`），否则自动路由**无鉴权**；
5. **模型**：`app/api/model/Xxx.php`，声明 `$name`（不带前缀）、`$pk`、`$autoWriteTimestamp=false`；
6. **权限判定**：素材可见性统一走 `AccessService::check()`，不要另写；
7. **字段命名**：对外保持原版小程序字段名（见 `docs/shared/字段映射表.md`），用 `Common::map*` 转换。

### 12.2 新增后台模块

1. 继承 `AdminCrud`，配置 `$table/$pk/$searchFields/$likeFields/$fieldMap/$exportTitles`；
2. 视图：`app/admin/view/{controller}/index.html`（可复制同类模块）；
3. 菜单：向 `cd_node` 插入主菜单与按钮节点（`val = admin/Controller/action`）；
4. 权限：非超管需在 `cd_access` 为角色授权对应 `val`。

### 12.3 新增数据表

- 前缀 `cd_`；表名单数蛇形；主键 `{实体}_id int unsigned AI`；
- 金额 `decimal(12,2)`；字符集 `utf8mb4`；引擎 InnoDB；保留 `tenant_id`、`create_time`、`update_time`；
- 高频字段建索引；订单号建唯一索引；
- 脚本放入 `database/`，命名 `schema_*.sql` 或 `menu_*.sql`，并在 `DEV_GUIDE.md` 登记。

### 12.4 字段映射约定

- API 对外使用**原版小程序字段名**（如 `sucai_images`、`vip_id`、`createtime`）；
- Web 视图同样使用原版字段名，由 `web\Base::mapSucaiRow()` 转换；
- 后台视图使用原版字段名，由 `AdminCrud::$fieldMap` 双向转换；
- 详细对照见 `xcwk-server/docs/shared/字段映射表.md`。

---

## 13. 已知限制与风险

| # | 项 | 说明 | 建议 |
|---|---|---|---|
| 1 | mock 支付路径 | 返回假支付参数，可 `mockPay` 解锁 | 生产强制关闭（`config/my.php` 默认 `false`，实际开关在 `cd_config`；建议补运行时断言，见复审报告 O-3） |
| 2 | 密钥为占位值 | `jwt_secrect` / `password_secrect` 是明文占位 | 换随机值并轮换 |
| 3 | 默认后台账号 | `admin / 123456` | 立即改密 |
| 4 | 多租户未强制隔离 | 保留 `tenant_id`，查询未全局过滤 | 后续加全局 scope |
| 5 | 后台编辑/新增表单 | 仅列表与状态更新，部分模块无表单页 | 按需补视图 |
| 6 | 文章模块数据 | `database/patch_cms_tables.sql` 已建表，但业务库无正式内容，前端不消费 | 需要文章能力时按 CMS 通道立项 |
| 7 | PC 端承载 | PC/H5 与其它端共用 `ZWXC-Star` 一套代码，无服务端模板站 | 宽屏样式统一走 `isPc` 分支与 `pc-shell.uvue` |
| 8 | 微信真实联调 | 支付/小程序码/短信均为空配置 | 上线前必做 |
| 9 | 前端主线已自研 | `ZWXC-Star`（uni-app x + TS + Pinia）已建成，旧 `wxapp` 仅只读参考 | 以 `ZWXC-Star` 为唯一前端主线 |
| 10 | 框架遗留死代码 | `api/Member*`、`api/Jwt.php`、旧 CMS `app/index` | 明确不路由即可，勿误用 |
| 11 | `error_reporting(0)` | `app/common.php` 第 16 行关闭错误显示，排障困难 | 开发期可临时打开 |
| 12 | 分润比例默认值 | 创作者默认 70%（`author_distri_rate` / `my.distri.author_per` 可覆盖） | 已可配置；后台界面调整另行排期 |
| 13 | 订单类型靠前缀 | `V`/`T`/其他 分发，扩展需同步改 notify | 建议改为字段标识 |

---

## 14. 验证方式

### 14.1 文件与语法

```powershell
php -v
php -l app\api\controller\SucaiOrder.php
Get-ChildItem -Recurse -Filter *.php app | ForEach-Object { php -l $_.FullName }
```

### 14.2 服务与接口

```powershell
# 启动
cd xcwk-server
php -S 127.0.0.1:8899 -t public public/router.php

# 公开接口
curl.exe -X POST http://127.0.0.1:8899/api/Sucai/findList -d "tenant_id=1"
curl.exe -X POST http://127.0.0.1:8899/api/Sucai/find -d "sucai_id=2001&tenant_id=1"
curl.exe -X POST http://127.0.0.1:8899/api/Vip/getVipList -d "tenant_id=1"

# 无 token 访问需登录接口 → 201
curl.exe -X POST http://127.0.0.1:8899/api/User/getUserInfo

# 开发期登录与模拟支付闭环
curl.exe -X POST http://127.0.0.1:8899/api/User/mockLogin
curl.exe -X POST http://127.0.0.1:8899/api/SucaiOrder/wechatPay -H "Authorization: <token>" -d "sucai_id=2001"
curl.exe -X POST http://127.0.0.1:8899/api/SucaiOrder/mockPay -H "Authorization: <token>" -d "order_no=<order_no>"
curl.exe -X POST http://127.0.0.1:8899/api/SucaiOrder/getSucaiStatus -H "Authorization: <token>" -d "sucai_id=2001"
```

### 14.3 后台与 H5 入口

```powershell
# 后台入口（默认账号 admin/123456，立即改密）
curl.exe -I http://127.0.0.1:8899/admin/Login/index.html              # 200 登录页
curl.exe -I http://127.0.0.1:8899/admin/Login/verify                    # 200 image/png

# ZWXC-Star H5 预览（uni-app x 编译产物）
curl.exe -I http://127.0.0.1:5173/                                     # 200 index.html
```

### 14.4 既有验证结论

`临时文件/分析草稿/验证报告.md` 记录：PHP 8.2.31 + MySQL 8.4.9 环境下，语法检查 + 公共接口 21 + 登录接口 50 + 边界 5 + 后台 4，共 **78 用例全部 PASS**。验证脚本位于系统临时目录（不在仓库内），可复现步骤见该报告第五节。

### 14.5 常见启动问题

| 现象 | 原因 | 处理 |
|---|---|---|
| `Paginator::offsetExists` 类型错误 | PHP 8.2 与旧 TP 6.0.x-dev 不兼容 | 已换 TP 6.0.16 vendor |
| `htmlspecialchars(): Passing null` | PHP 8.1+ 弃用告警被转异常 | 已修 `app/common.php::html_in()` |
| 后台登录白屏/500 | 缺 `cd_log` / `cd_node` / `cd_extend` 表 | 执行对应建表脚本 |
| 登录提示用户名密码错误 | 框架默认用 `cd_user` 存管理员，与业务用户表冲突 | 已改为 `cd_admin_user` |
| 验证码 500 | 未启用 GD 扩展 / captcha 返回数组 | 启动加 `-d extension=gd`；`Login::verify()` 已转 PNG |
| 8899 无监听 | 服务未启动 | 双击 `start.bat` |

---

## 15. 附录

### 15.1 既有文档索引

| 文档 | 内容 |
|---|---|
| [`AGENTS.md`](../../AGENTS.md) | 目录纪律（最高优先级工作区规范） |
| [`CLAUDE.md`](../../CLAUDE.md) | 同 AGENTS 的简版入口 |
| [`临时文件/分析草稿/变现宝二次开发分析报告.md`](../../临时文件/分析草稿/变现宝二次开发分析报告.md) | 加密商业版全量分析（架构/加密/API/DB/风险） |
| [`临时文件/分析草稿/业务开发蓝图-接口契约清单.md`](../../临时文件/分析草稿/业务开发蓝图-接口契约清单.md) | 接口契约全表（历史蓝图，真源为 `xcwk-server/docs/shared/接口契约.md`） |
| [`临时文件/分析草稿/路线A-明文框架复用对照报告.md`](../../临时文件/分析草稿/路线A-明文框架复用对照报告.md) | xhcms2 明文框架可复用性三级清单 |
| [`临时文件/分析草稿/全量自研可行性评估报告.md`](../../临时文件/分析草稿/全量自研可行性评估报告.md) | 自研路线可行性 |
| [`xcwk-server/DEV_GUIDE.md`](../../xcwk-server/DEV_GUIDE.md) | 开发、启动、支付配置、后台凭据、接口清单 |
| [`临时文件/分析草稿/验证报告.md`](../../临时文件/分析草稿/验证报告.md) | 78 用例验证结果与遗留项 |
| [`xcwk-server/docs/shared/接口契约.md`](../../xcwk-server/docs/shared/接口契约.md) | 前后端约定与分域接口表 |
| [`xcwk-server/docs/shared/字段映射表.md`](../../xcwk-server/docs/shared/字段映射表.md) | 现库字段 ↔ 原版字段 |
| [`xcwk-server/docs/shared/PENDING.md`](../../xcwk-server/docs/shared/PENDING.md) | 跨会话待办与缺口清单 |
| [`xcwk-server/docs/miniprogram-接口覆盖表.md`](../../xcwk-server/docs/miniprogram-接口覆盖表.md) | 小程序接口覆盖情况 |
| [`xcwk-server/docs/cms-主题方案-v2.html`](../../xcwk-server/docs/cms-主题方案-v2.html) | CMS 主题方案（A 星辰黄，单套自适应）与预览 |
| [`临时文件/分析草稿/并行开发任务分工方案.md`](../../临时文件/分析草稿/并行开发任务分工方案.md) | 多会话并行开发分工 |

### 15.2 术语表

| 术语 | 含义 |
|---|---|
| 素材（sucai） | 平台核心内容单元，支持图文/视频/音频/文档/网盘五类 |
| 解锁 | 用户获得付费内容访问权的统称，有免费/购买/积分/专题/会员额度/会员专属/任务/邀请 8 种路径 |
| 权益引擎 | `AccessService`，统一判定「能否看」 |
| 分润 | 订单支付后按分销关系给上级/创作者分佣 |
| 会员额度解锁 | 有效会员每日可用 `vip.free_times` 次免费解锁 |
| 专题 | 素材合集，可单独定价售卖（`sucai_topic` + `topic_sucai` + `topic_order`） |
| 创作者 | `user.is_author=1`，可发布素材并获取分成（默认 70%，可配置） |
| 推广员 | `user.is_spread=1`，可获得直推/间推分润 |
| mock 支付 | `pay_mock` 开启时的开发期模拟支付链路（默认 `false`，`cd_config` 按 app 区分，非 debug 强制关闭） |
| 多租户 | 所有表保留 `tenant_id`，当前单租户（默认 1） |

---

> **维护建议**：新增接口/表/后台模块后，同步更新本文件第 5、6、9、10 章；重大架构变更请同时更新 `DEV_GUIDE.md` 与根目录分析报告。
