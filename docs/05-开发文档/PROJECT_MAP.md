# 星辰微库 项目指针地图（PROJECT_MAP）

> 用途：AI 会话快速定位，只放 `路径:行号`；细节按节查 `docs/04-架构&技术设计文档/CODE_WIKI.md`。
> 顺序：先查本表 → 再 Grep 符号 → 只读命中行段（单次 ≤200 行）。
> 行号会随代码漂移，失效时用 Grep 重新定位该符号，不要整文件通读。

## 入口 / 路由 / 配置
- 应用入口：`xcwk-server/public/index.php:1`
- API 路由-公开：`xcwk-server/app/api/route/route.php:8`
- API 路由-需登录（JwtAuth）：`xcwk-server/app/api/route/route.php:78`
- 鉴权中间件：`xcwk-server/app/api/middleware/JwtAuth.php:16`
- JWT 工具：`xcwk-server/extend/utils/Jwt.php:14`
- 统一响应：`xcwk-server/app/api/controller/Common.php:71`
- 业务配置：`xcwk-server/config/my.php:34`（JWT 有效期 30 天）、`:99`（pay_mock）、`:101`（分销/提现）
- 默认应用：`xcwk-server/config/app.php:19`（`default_app = admin`）
- 启动脚本：`xcwk-server/start.bat:1`

## 登录 / 用户
- 扫码登录：`xcwk-server/app/api/controller/User.php:32`
- 登录换 token：`xcwk-server/app/api/controller/User.php:467`
- 刷新用户：`xcwk-server/app/api/controller/User.php:194`
- 资料保存：`xcwk-server/app/api/controller/User.php:215`
- 会员升级：`xcwk-server/app/api/controller/User.php:371`

## 内容 / 素材
- 素材列表：`xcwk-server/app/api/controller/Sucai.php:35`
- 素材详情：`xcwk-server/app/api/controller/Sucai.php:72`
- 素材发布：`xcwk-server/app/api/controller/Sucai.php:223`
- 权益判定：`xcwk-server/app/api/service/AccessService.php:21`

## 订单 / 支付
- 素材支付下单：`xcwk-server/app/api/controller/SucaiOrder.php:22`
- 支付回调：`xcwk-server/app/api/controller/SucaiOrder.php:137`
- 支付成功入账：`xcwk-server/app/api/controller/SucaiOrder.php:217`
- 微信支付封装：`xcwk-server/app/api/service/WechatPayService.php:16`
- 会员订单/支付：`xcwk-server/app/api/controller/VipOrder.php:18`、`:47`
- 会员解锁：`xcwk-server/app/api/controller/VipUnlock.php:16`

## 分润 / 积分 / 提现
- 分润结算：`xcwk-server/app/api/controller/SucaiOrder.php:249`
- 分润记录：`xcwk-server/app/api/controller/RebateRecord.php:14`
- 积分记录/签到：`xcwk-server/app/api/controller/ScoreRecord.php:15`、`:62`
- 提现申请/记录：`xcwk-server/app/api/controller/WithdrawApply.php:30`、`:15`
- 推广申请：`xcwk-server/app/api/controller/SpreadApply.php:15`
- 作者申请：`xcwk-server/app/api/controller/AuthorApply.php:15`

## 后台 / 授权 / CMS
- 后台登录：`xcwk-server/app/admin/controller/Login.php:18`（权限快照在 `:67-71`）
- 授权树键：`xcwk-server/app/admin/controller/Node.php:85`（`val` 唯一校验）、`app/admin/controller/Base.php:111`、`:264`
- 角色授权保存：`xcwk-server/app/admin/controller/Base.php:96-101`
- CMS 静态化：`xcwk-server/app/admin/controller/Cms/DoHtml.php:17`
- CMS 保存即同步生成（失败只告警）：`xcwk-server/app/admin/service/Cms/HtmlService.php:36`（syncContent）、`:168`（buildClassList）、`:238`（buildContentDetail）
- CMS 生成阈值：`xcwk-server/config/my.php:29`（`my.cms.auto_gen_max_pages` / `lock_wait`）
- CMS 数据聚合：`xcwk-server/app/admin/service/Cms/SiteService.php:1`
- CMS 模板标签：`xcwk-server/extend/taglib/FragmentTag.php:1`
- CMS 主题模板：`xcwk-server/app/index/view/index/index.html:1`、`list.html:1`、`detail.html:1`
- CMS 主题样式：`xcwk-server/public/static/cms/style.css:1`
- 菜单与迁移：`xcwk-server/database/menu_p4.sql:1`、`deploy/pull.sh:171`（`MIGRATE_FILES`）

## 前端（ZWXC-Star）
- 环境与基址：`ZWXC-Star/common/env.ts:9`（`ENV`）、`:19`（`DIST`）
- 请求层：`ZWXC-Star/common/request.ts:44-48`（请求头与鉴权）、`:92`（上传）
- 端标识：`ZWXC-Star/platform/env.ts:16`
- 支付封装：`ZWXC-Star/platform/pay.ts:1`
- tabBar：`ZWXC-Star/pages.json:55-65`（原生 list）、`ZWXC-Star/components/app-tabbar/app-tabbar.uvue:51`（`navList`）
- PC 外壳：`ZWXC-Star/components/pc-shell.uvue:76`

## 数据表 / 文档
- 表结构：`xcwk-server/database/schema.sql:18`（user）、`:171`（sucai）、`:225`（sucai_order）、`:297`（score_record）、`:332`（rebate_record）、`:351`（withdraw_apply）
- 端承载：后端无 PHP 模板前台站，`xcwk-server/app/` 只有 `api` / `admin` / `index`；全部端由 `ZWXC-Star` 承载（见 D-004）
- 接口契约：`xcwk-server/docs/shared/接口契约.md:1`
- CODE_WIKI：总览 `docs/04-架构&技术设计文档/CODE_WIKI.md:30`、运行 `:133`、结构 `:252`、API `:434`、后台 `:635`、端承载与 CMS 静态站 `:721`、数据库 `:785`、配置 `:952`、验证 `:1070`
