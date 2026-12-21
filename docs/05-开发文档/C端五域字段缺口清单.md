# C 端五域字段缺口清单

> 对应契约：`openapi.yaml` 2.0.0、`contracts/admin.yaml` 2.0.0；决策依据见 `docs/02-进度&过程管理文档/决策台账.md` D-046、D-047。
> 范围：积分签到、推广返佣（含提现关联）、举报、作者入驻、作者发布。
> 处置口径仅三种：**补进契约**（契约已提供对应字段，前端改字段名/类型/单位）、**前端改展示**（契约不提供，前端调整展示或改调既有契约）、**删字段**（不再使用，前端移除）。
> 本清单每条均已给出明确处置（补进契约 / 前端改展示 / 删字段）。

## 0. D-047 后的现行口径（2.0.0）

- **分享链接与 `referral_ref`**：系统不使用邀请码；`invite_code` 已从登录/授权回调请求中删除。`GET /api/referral/summary` 返回发放侧 `referral_ref`（不透明 token，格式 `^[A-Za-z0-9_-]{22,64}$`，非 `user_id`、不可枚举）与 `share_url`（H5 分享链接 `https://wk.zwxc.cc/?ref=<referral_ref>`；小程序分享路径参数名同为 `ref`）。C 端从启动/分享链接 `?ref=` 读取后随 `/auth/wechat-login` 或 `/auth/h5/callback` 请求体 `referral_ref` 自动携带，用户无需输入；请求侧不限格式，非法/绑定失败静默忽略、登录照常成功；重复绑定幂等。
- **业务数值为 `null` 的展示**：签到积分、解锁上限、激励视频开关、推广佣金比例、作者分成比例等业务数值来自 `BusinessParams`（D-047），默认留空；C 端对应字段为 `null` 时前端显示「暂未开放」，不得显示 0 或写死兜底值；`POST /api/score/sign` 等缺参数路径返回 `422/42218`，不生成积分或资金流水。账务统计字段（如 `total_rebate_cents`、`withdrawable_cents`）无记录为 0，与业务数值 `null` 区分。
- **上传签名与校验和（2.0.0 破坏性变更）**：`UploadSignatureRequest.checksum_sha256` 为必填（缺失/格式非法 `422/40001`）；COS 直传请求头需携带 `x-cos-meta-sha256`（值同 `checksum_sha256`），`UploadSignatureData.headers` 已点名；上传回调校验 `storage_key`、大小与 SHA-256 后写 `upload_record(status=ready)`，资源 `assets[]` 只能引用 ready 记录（否则 `422/42204`）。C 端/管理端上传调用方必须补传。
- **`checksum_sha256` 与前端**：本清单五域页面若涉及上传/资源提交，必须按 2.0.0 传 `checksum_sha256`；`x-cos-meta-sha256` 由上传请求头携带，不在业务 JSON 中重复。

## 1. 积分签到

| 前端位置（文件:行号） | 前端字段 / 用法 | 契约字段（openapi 2.0.0） | 处置 | 说明 / 前端动作 |
|---|---|---|---|---|
| `ZWXC-Star/api/scoreRecord.ts:6-16` | `TodayScoreResult.todayScore` / `today_score` | `ScoreSummary.today_score` | 补进契约 | 统一读 `GET /api/score/summary` 的 `data.today_score`，删除双字段兜底 |
| `ZWXC-Star/api/scoreRecord.ts:8` | `todayUnlockSucaiRecord` | `ScoreSummary.today_unlock_count` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/api/scoreRecord.ts:9,12` | `todaySign` / `is_sign`（0/1） | `ScoreSummary.today_signed`（boolean） | 补进契约 | 前端改为布尔判断 |
| `ZWXC-Star/api/scoreRecord.ts:10,15` | `userScore` / `user_score` | `ScoreSummary.user_score`、`UserProfile.integral` | 补进契约 | 前端改字段名；`UserProfile.integral` 与 `user_score` 同源 |
| `ZWXC-Star/api/scoreRecord.ts:13` | `sign_score` | `ScoreSummary.sign_score`（可空） | 补进契约 | 前端改读概览接口，不再依赖 `theme.mpNum('sign_score')`；为 `null` 时显示「暂未开放」，不显示 0 |
| `ZWXC-Star/api/scoreRecord.ts:14` | `is_sign_video`（0/1） | `ScoreSummary.sign_video_required`（可空 boolean） | 补进契约 | 前端 1/0 改布尔；为 `null` 时按「暂未开放」处理签到入口，签到返回 `422/42218` |
| `ZWXC-Star/pages/sign/index.uvue:56,302-307` | `todayScore`、`r.todayScore ?? r.today_score`、`r.todayUnlockSucaiRecord`、`r.todaySign ?? r.is_sign`、`r.sign_score`、`r.is_sign_video` | `ScoreSummary` 对应字段 | 补进契约 | 页面改调 `GET /api/score/summary`，按契约字段直读 |
| `ZWXC-Star/pages/sign/index.uvue:67,69` | `userScore.signScore` | `ScoreSummary.sign_score` | 补进契约 | 前端改读契约字段 |
| `ZWXC-Star/pages/sign/index.uvue:81` | `userScore.vipScore`（`theme.mpNum('vip_score')`，行 287） | 无 | 前端改展示 | 会员奖励任务行不显示分值，仅保留「开通会员」入口；奖励分值不纳入五域契约 |
| `ZWXC-Star/pages/sign/index.uvue:95` | `userScore.inviteScore`（`theme.mpNum('invite_score')`，行 288） | 无 | 前端改展示 | 邀请奖励任务行不显示分值，入口跳转推广页；奖励分值不纳入五域契约 |
| `ZWXC-Star/pages/sign/index.uvue:109,112` | `userScore.sucaiScore`（行 289）、`userScore.sucaiLimit`（行 290） | `ScoreSummary.today_unlock_count` / `today_unlock_limit` | 补进契约 | `sucaiLimit` → `today_unlock_limit`；`sucaiScore` 不再展示单次分值，进度改为 `today_unlock_count/today_unlock_limit` |
| `ZWXC-Star/pages/sign/index.uvue:286-291` | `theme.mpNum('sign_score' / 'vip_score' / 'invite_score' / 'sucai_score' / 'sucai_score_limit' / 'is_sign_video')` | 其中 `sign_score`、`today_unlock_limit`、`sign_video_required` 由 `ScoreSummary` 提供；其余无 | 补进契约 + 前端改展示 | 签到相关三项改读契约；`vip_score`/`invite_score`/`sucai_score` 按上三行处置 |
| `ZWXC-Star/pages/sign/index.uvue:23-24,241-244` | `signDaysText` 恒为 `—`（后端无字段） | `ScoreSummary.sign_days` | 补进契约 | 前端改展示真实累计签到天数 |
| `ZWXC-Star/pages/sign/index.uvue:314`、`api/scoreRecord.ts:22-27` | `findScoreRecordList({page, limit})`，响应 `{data, total}` | `GET /api/score/records?page=&page_size=`，响应 `data.list/total/page/page_size` | 补进契约 | 前端 `limit` → `page_size`，`data` → `list` |
| `ZWXC-Star/pages/sign/index.uvue:382`、`api/scoreRecord.ts:30-32` | `signScore({is_video_finish})` → `{score}` | `POST /api/score/sign`，请求 `ScoreSignRequest`，响应 `ScoreSignData` | 补进契约 | 请求字段沿用；响应改读 `data.score/user_score/today_score/signed_date`；今日已签到按 `409/40902` 提示 |
| `ZWXC-Star/pages/sign/index.uvue:135,141,403-413`、`pagesSub/user/sign-detail.uvue:19-26,77-87` | `item.type` 数字 1–8、`item.score`、`item.remark`、`item.create_time`、按 type 5/6 决定是否加 `-` | `ScoreRecord.type`（`ScoreRecordType`）、`score`（带正负）、`remark`、`created_at` | 补进契约 | 前端类型映射改枚举；金额前缀改按 `score` 正负显示；`create_time` → `created_at`；`sucai_id` → `resource_id`、`order_no` 同名 |
| `ZWXC-Star/pagesSub/user/sign-detail.uvue:94-95` | `r.todayScore ?? r.today_score`、`r.userScore ?? r.user_score` | `ScoreSummary.today_score`、`user_score` | 补进契约 | 改调 `GET /api/score/summary` |
| `ZWXC-Star/pages/mine/index.uvue:397,438-440,544-546` | `getTodayScore()` 读 `userScore`、`user_score`、`integral` | `UserProfile.integral`、`ScoreSummary.user_score` | 补进契约 | 前端改用登录态 `UserProfile.integral`（或 `/score/summary`），删除 `getTodayScore` 调用 |
| `ZWXC-Star/pages/mine/index.uvue:451` | 注释「`/api/ScoreRecord/*` 新后端未上线（404）」 | 已由 `ScoreSummary`/`ScoreRecord` 契约覆盖 | 补进契约 | 后端实现后移除该注释与 404 兜底，恢复积分入口 |

## 2. 推广返佣（含提现关联）

| 前端位置（文件:行号） | 前端字段 / 用法 | 契约字段（openapi 2.0.0） | 处置 | 说明 / 前端动作 |
|---|---|---|---|---|
| `ZWXC-Star/api/spreadApply.ts:11-12`、`pagesSub/user/spread-apply.uvue` | `findSpreadApply()` 返回申请行本身或 `null`（不套 `data`） | `GET /api/referral/application`，`data` 为 `ReferralApplication` 或 `null` | 补进契约 | 前端改读统一响应 `data` |
| `ZWXC-Star/types/models.ts:136-143` | `ApplyRow.status` 0/1/2 | `ReferralApplication.status`（`pending/approved/rejected`） | 补进契约 | 前端映射枚举（旧 0 待审 → `pending`，1 通过 → `approved`，2 驳回 → `rejected`） |
| `ZWXC-Star/api/spreadApply.ts:6`、`pagesSub/user/spread-apply.uvue:14-22` | `realname`、`mobilephone`、`wechat` | `ReferralApplicationRequest` 同名字段 | 补进契约 | 字段名沿用；手机号按 `^1[3-9][0-9]{9}$` 前端预校验 |
| `ZWXC-Star/types/models.ts:141` | `ApplyRow.is_spread` | `UserProfile.is_promoter`、`ReferralApplication.is_promoter` | 补进契约 | 前端改读布尔字段 |
| `ZWXC-Star/pagesSub/user/spread-user.uvue:70-71,113-119`、`api/user.ts` | `nickname`、`headimg`、`create_time` | `ReferralUser.nickname`、`avatar`、`created_at` | 补进契约 | `headimg` → `avatar`、`create_time` → `created_at` |
| `ZWXC-Star/pagesSub/user/spread-user.uvue:90-91,136` | `user_type`（1 直推 / 2 下级）与「直推/下级」两个 tab | 契约仅返回一级直推，无 `user_type` 入参 | 删字段 | 删除 `user_type` 参数与「下级」tab，仅展示直推用户（D-046 不做多级分销） |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:96-97,159` | `rebate_type`（1 直推 / 2 被动）与两个 tab | `ReferralRebate.type` 仅 `direct` | 删字段 | 删除 `rebate_type` 入参与「被动」tab，仅展示直推佣金（D-046 不做多级分销） |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:135`、`api/rebateRecord.ts:5` | `rebate_record_id` | `ReferralRebate.rebate_id` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:130-131`、`api/rebateRecord.ts:9` | `user.nickname`、`user.headimg` | `ReferralRebate.buyer.nickname`、`buyer.avatar` | 补进契约 | 前端改嵌套路径与字段名 |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:132`、`api/rebateRecord.ts` | `rebate_item` | `ReferralRebate.item_title` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:133`、`api/rebateRecord.ts:8` | `rebate_time` / `create_time` | `ReferralRebate.created_at` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:140`、`api/rebateRecord.ts:6` | `rebate_money` / `money`（元字符串） | `ReferralRebate.amount_cents`（整数分） | 补进契约 | 前端按分转元展示，禁止浮点运算 |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:167` | `totalMoney` / `total_money`（元字符串） | `ReferralRebatePage.summary.total_rebate_cents` / `withdrawable_cents` | 补进契约 | 前端改读 `summary`，按分转元展示 |
| `ZWXC-Star/pagesSub/user/spread-rebate.uvue:159`、`api/rebateRecord.ts:13` | 响应 `{data, total, money}` | `ReferralRebatePage`：`list/total/page/page_size` + `summary` | 补进契约 | 前端 `data` → `list`；`money` 由 `summary` 替代 |
| `ZWXC-Star/pages/mine/index.uvue:50,536-537`、`api/user.ts` | `findSpreadUserList({page:1, limit:1})` 的 `total` → `spreadCount` | `ReferralSummary.referral_user_count` | 补进契约 | 前端改用 `GET /api/referral/summary` |
| `ZWXC-Star/pages/mine/index.uvue:54,539-541`、`api/rebateRecord.ts:13-17` | `findRebateRecordList({page:1, limit:1})` 的 `total_money` → `spreadMoney` | `ReferralSummary.total_rebate_cents` | 补进契约 | 前端改用 `GET /api/referral/summary`，按分转元 |
| `ZWXC-Star/pages/mine/index.uvue:465-469`、`api/user.ts` | `is_spread`（0/1） | `UserProfile.is_promoter`（boolean） | 补进契约 | 前端改读布尔字段 |
| `ZWXC-Star/api/withdrawApply.ts:5-10`、`types/models.ts:284-289` | `WithdrawApply/findList` 响应 `{data, total}`；`WithdrawItem.withdraw_apply_id/money/status/create_time` | 既有 `GET /api/withdrawals`：`WithdrawApply.withdraw_id/amount_cents/status/created_at` | 前端改展示 | 改调既有 `/withdrawals`；字段改名（`withdraw_apply_id`→`withdraw_id`、`money`→`amount_cents`、`create_time`→`created_at`），状态枚举按既有 `WithdrawStatus` |
| `ZWXC-Star/api/withdrawApply.ts:13-21` | `withdraw({apply_money, pay_type, wx_realname, alipay_account, ali_realname})` | 既有 `POST /api/withdrawals`（`amount_cents`、`account_type`、`account_no`、`account_name`） | 前端改展示 | 改调既有 `/withdrawals`；`apply_money`（元）→ `amount_cents`（分）、`pay_type` → `account_type`、`wx_realname/ali_realname` → `account_name`、`alipay_account` → `account_no` |
| `ZWXC-Star/api/withdrawApply.ts:23-26` | `getAlreadyWithdraw()` 标量（元） | `ReferralSummary.withdrawn_cents`、`pending_withdraw_cents`、`withdrawable_cents` | 补进契约 | 前端改用 `GET /api/referral/summary` 汇总字段，按分转元 |
| `ZWXC-Star/pagesSub/user/spread-*.uvue`、登录/授权流程 | 旧邀请码输入或 `invite_code` 字段 | `ReferralSummary.referral_ref`、`share_url`；`WechatLoginRequest` / `H5OauthCallbackRequest` 可选 `referral_ref` | 补进契约 | 系统不使用邀请码，`invite_code` 已删除（2.0.0）；推广页展示/复制 `share_url` 与 `referral_ref`（小程序分享路径参数 `ref`）；登录流程从 `?ref=` 读取后随请求体自动携带 `referral_ref`，不提供输入框、不判断格式、不因绑定失败报错 |
| 推广/作者/签到业务数值展示 | `commission_rate_bps`、`revenue_share_bps`、签到/解锁奖励分值等 | 对应字段类型为 `[integer, 'null']` 或 `[boolean, 'null']`（D-047） | 前端改展示 | 为 `null` 时显示「暂未开放」，不得显示 0 或本地写死；未配置时不生成对应积分/佣金/分成流水 |
| 上传/资源提交（五域页面涉及上传时） | 上传签名参数与校验和 | `UploadSignatureRequest.checksum_sha256`（必填）、`UploadSignatureData.headers`（含 `x-cos-meta-sha256`） | 补进契约 | 上传前必传 `checksum_sha256`；COS 直传请求头携带 `x-cos-meta-sha256`；缺失/格式非法返回 `422/40001` |

## 3. 举报

| 前端位置（文件:行号） | 前端字段 / 用法 | 契约字段（openapi 2.0.0） | 处置 | 说明 / 前端动作 |
|---|---|---|---|---|
| `ZWXC-Star/api/sucaiReportType.ts:4-8,12-13`、`pagesSub/user/report.uvue:12-14` | `sucai_report_type_id`、`sucai_report_type_name`、`name`；响应 `data` 直接是数组 | `ReportType.report_type_id`、`name`、`sort`；响应 `data.list` | 补进契约 | 前端改读 `data.list`；`sucai_report_type_id` → `report_type_id`；删除 `sucai_report_type_name` 兜底 |
| `ZWXC-Star/api/sucaiReport.ts:5`、`pagesSub/user/report.uvue:78-80` | `sucai_id`、`sucai_report_type_id`、`reason` | `ReportCreateRequest.resource_id`、`report_type_id`、`reason`（≤200） | 补进契约 | 前端改字段名；`reason` 长度上限一致（200） |
| `ZWXC-Star/pagesSub/user/report.uvue:90-93` | query 兼容 `sucai_id` 与 `id` 两种键 | 资源路由统一 `resource_id` | 前端改展示 | 页面入口 query 统一为 `resource_id`，保留旧 `id` 兼容读取仅限跳转适配 |
| （新增页面）举报记录列表 | 旧无接口与字段 | `GET /api/abuse-reports` 返回 `Report`：`report_id/resource_id/resource_title/report_type_id/report_type_name/reason/status/result_note/created_at/processed_at` | 补进契约 | 新增「我的举报记录」页按契约字段展示；状态用 `ReportStatus` 枚举 |
| 举报奖励（无现有字段） | 旧页面无奖励展示 | 契约不提供 | 删字段 | D-046 明确不做举报奖励，不新增奖励字段与入口 |

## 4. 作者入驻

| 前端位置（文件:行号） | 前端字段 / 用法 | 契约字段（openapi 2.0.0） | 处置 | 说明 / 前端动作 |
|---|---|---|---|---|
| `ZWXC-Star/api/authorApply.ts:11-12`、`pagesSub/user/author-apply.uvue` | `findAuthorApply()` 返回申请行本身或 `null`（不套 `data`） | `GET /api/author/application`，`data` 为 `AuthorApplication` 或 `null` | 补进契约 | 前端改读统一响应 `data` |
| `ZWXC-Star/types/models.ts:137` | `ApplyRow.status` 0/1/2 | `AuthorApplication.status`（`pending/approved/rejected`） | 补进契约 | 前端映射枚举 |
| `ZWXC-Star/api/authorApply.ts:6`、`pagesSub/user/author-apply.uvue` | `realname`、`mobilephone`、`wechat` | `AuthorApplicationRequest` 同名字段 | 补进契约 | 字段名沿用 |
| `ZWXC-Star/types/models.ts:142` | `ApplyRow.is_author` | `AuthorApplication.is_author`、`UserProfile.is_author` | 补进契约 | 前端改读布尔字段 |
| `ZWXC-Star/pagesSub/author/center.uvue:233` | `is_author`（0/1） | `UserProfile.is_author`、`AuthorOverview.is_author` | 补进契约 | 前端改布尔判断 |
| `ZWXC-Star/pagesSub/author/center.uvue:234`、`pagesSub/author/write.uvue:757-760` | `is_author_verify`（免审核标识） | 无 | 删字段 | D-046 取消免审核白名单，所有作者内容走发布审核；前端删除「免审核」徽标与 `isVerify` 分支 |
| `ZWXC-Star/pagesSub/author/center.uvue:291` | 配置 `author_income_intro` | 无 | 前端改展示 | 收益说明文案沿用既有配置接口；不纳入五域契约 |
| `ZWXC-Star/pagesSub/author/center.uvue:292` | 配置 `author_write_type`（可创作类型限制） | 无 | 前端改展示 | 移除按配置限制类型，创作类型按 `ResourceType` 全量开放 |
| `ZWXC-Star/pagesSub/author/write.uvue:666,673,815` | 配置 `author_protocol` 与 `protocolOn` | `AuthorResourceRequest.agreement_accepted`（必须 `true`） | 补进契约 + 前端改展示 | 协议文案沿用既有配置接口；提交时以 `agreement_accepted` 传布尔 |

## 5. 作者发布

| 前端位置（文件:行号） | 前端字段 / 用法 | 契约字段（openapi 2.0.0） | 处置 | 说明 / 前端动作 |
|---|---|---|---|---|
| `ZWXC-Star/api/sucai.ts:7-20`、`pagesSub/author/content.uvue:392-393` | `limit`、`sucai_cat_id`、`sucai_type_id`、`sucai_content`、`order`、`user_id` | `GET /api/author/resources` 查询：`page/page_size/category_id/type/keyword/sort` | 补进契约 | 前端改参数名；`limit` → `page_size`；`order` → `sort`（白名单 `created_at:desc|asc`、`updated_at:desc|asc`）；`user_id` 删字段（仅本人） |
| `ZWXC-Star/api/sucai.ts:22-28` | 响应 `{data, list, total, page, limit}` | `AuthorResourcePage`：`list/total/page/page_size` | 补进契约 | 前端统一读 `list` 与 `page_size` |
| `ZWXC-Star/pagesSub/author/write.uvue:834` | `sucai_type_id` 1 图文 / 2 视频 / 3 音频 / 4 文档 / 5 网盘 | `AuthorResourceRequest.type`（`ResourceType`） | 补进契约 | 前端映射：1→`image`、2→`video`、3→`audio`、4→`document`、5→`pan` |
| `ZWXC-Star/pagesSub/author/write.uvue:835`、`content.uvue:383,467,516` | `sucai_cat_id`、`sucai_cat_name` | `category_id`、`category_name` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:836,688` | `sucai_content` | `summary` | 补进契约 | 前端改字段名（服务端上限 1000 字，前端保持 300 字提示） |
| `ZWXC-Star/pagesSub/author/write.uvue:837,696` | `sucai_price`（元） | `price_cents`（整数分） | 补进契约 | 前端按分提交与回填，禁止浮点 |
| `ZWXC-Star/pagesSub/author/write.uvue:838,710` | `sucai_images`（对象数组/JSON 字符串） | `images`（字符串数组，≤9） | 补进契约 | 前端提交与回填改为字符串数组 |
| `ZWXC-Star/pagesSub/author/write.uvue:839,690` | `sucai_video` | `video_url` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:840,691` | `sucai_audio` | `audio_url` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:841,692` | `sucai_doc` | `doc_url` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:693` | `trial_doc` | `trial_doc_url` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:842,694` | `sucai_pan` | `pan_url` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:843,695` | `sucai_pan_code` | `pan_code` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/write.uvue:698,700,839-843` | `video_download`、`audio_download`（0/1） | `video_download`、`audio_download`（boolean） | 补进契约 | 前端 0/1 改布尔 |
| `ZWXC-Star/pagesSub/author/write.uvue:702,704` | `video_free_second`、`audio_free_second` | `video_free_seconds`、`audio_free_seconds` | 补进契约 | 前端改字段名（0–3600） |
| `ZWXC-Star/pagesSub/author/write.uvue:173,379,689,789-797` | `docTitle` / `sucai_doc_title` | `title` | 删字段 | 契约不单设文档标题，前端文档标题输入写入 `title`，删除 `docTitle` 独立字段 |
| `ZWXC-Star/pagesSub/author/write.uvue:255,397,815` | `protocolOn`（前端勾选） | `agreement_accepted`（必须 `true`） | 补进契约 | 前端提交时传布尔；未勾选前端拦截，服务端 `422/40001` 兜底 |
| `ZWXC-Star/pagesSub/author/write.uvue:848`、`api/sucai.ts` | `publishSucai(data)` 一次提交即发布 | `POST /api/author/resources`（草稿）+ `POST /api/author/resources/{resource_id}/submit` | 补进契约 | 前端改两步流程；成功提示改为「已提交，等待审核」 |
| `ZWXC-Star/pagesSub/author/content.uvue:41-47` | `view_count`、`download_count`、`share_count` | `AuthorResource.view_count`、`download_count` | 补进契约 + 删字段 | `view_count`/`download_count` 补进契约（首版可为 0）；`share_count` 删字段，前端移除分享次数展示 |
| `ZWXC-Star/pagesSub/author/content.uvue:52-53` | `sucai_status === 1 ? 已发布 : 审核中` | `AuthorResource.status`（`AuthorResourceStatus`） | 补进契约 | 前端按枚举展示：草稿/待审核/已发布/已驳回/已下线 |
| `ZWXC-Star/pagesSub/author/content.uvue:205-206` | 排序项「下载次数」「分享次数」 | `sort` 白名单仅 `created_at`/`updated_at` | 前端改展示 | 移除下载次数与分享次数排序，仅保留发布时间与更新时间 |
| `ZWXC-Star/pagesSub/author/content.uvue:243-246` | `sucai_content`（列表缺失时回落标题） | `AuthorResource.summary` | 补进契约 | 前端改读 `summary` |
| `ZWXC-Star/pagesSub/author/content.uvue:276` | `rebaterecord_sum` | `AuthorResource.rebate_total_cents` | 补进契约 | 前端按分转元展示 |
| `ZWXC-Star/pagesSub/author/content.uvue:324` | `item.sucai_id` | `AuthorResource.resource_id` | 补进契约 | 前端改字段名与详情跳转参数 `resource_id` |
| `ZWXC-Star/pagesSub/author/content.uvue:354` | `findCatList({limit:100, sucai_cat_status:1})` | 既有 `GET /api/categories/tree` | 前端改展示 | 改调既有分类树契约，五域不重复提供分类接口 |
| `ZWXC-Star/pagesSub/author/content.uvue:392-393` | `user_id` 入参 | 契约仅本人，无 `user_id` 入参 | 删字段 | 前端移除 `user_id` 参数 |
| `ZWXC-Star/pagesSub/author/content.uvue` 作者信息卡 | `item.user.nickname` / `headimg` 等作者对象 | 无 | 前端改展示 | 我的内容页为本人内容，作者信息用当前登录用户；契约不返回 author 对象 |
| `ZWXC-Star/pagesSub/author/center.uvue:239`、`api/sucai.ts` | `findList({user_id, page:1, limit:1})` 的 `total` 作为内容数 | `AuthorOverview.content_count` | 补进契约 | 前端改用 `GET /api/author/overview` |
| `ZWXC-Star/pagesSub/author/center.uvue:250`、`api/rebateRecord.ts` | `findRebateRecordList({rebate_type:3})` 的 `totalMoney` | `AuthorOverview.income_total_cents`、`GET /api/author/orders` | 补进契约 | 前端改用作者概览与作者订单接口 |
| `ZWXC-Star/pagesSub/author/order.uvue:107` | `findRebateRecordList({rebate_type:3})` | `GET /api/author/orders` | 补进契约 | 前端改接口与响应结构 |
| `ZWXC-Star/pagesSub/author/order.uvue:115` | `sucai_id` | `AuthorOrder.resource_id` | 补进契约 | 前端改字段名 |
| `ZWXC-Star/pagesSub/author/order.uvue:10,107` | `order_no`、`rebate_item`、`rebate_money`、`create_time`、`totalMoney`、`total` | `AuthorOrder.order_no`、`resource_title`、`rebate_amount_cents`、`created_at`；`summary.total_rebate_cents`/`order_count`/`total_amount_cents` | 补进契约 | 前端改字段名与汇总读取，按分转元 |
| `ZWXC-Star/api/sucaiOrder.ts:19-20` | `getAuthorOrderCount()` 标量 | `AuthorOverview.order_count` | 补进契约 | 前端改用 `GET /api/author/overview` |
| `ZWXC-Star/api/sucaiOrder.ts:14-16` | `getSucaiStatus()`：`pay_status`、`is_unlock`、`access_type`、`tips` | 无（五域不提供） | 前端改展示 | 作者订单页不展示购买/解锁状态；资源解锁状态复用既有 `GET /api/resources/{resource_id}` 契约字段 |
| `ZWXC-Star/api/sucaiOrder.ts:7-11` | `createSucaiOrder(sucaiId)`（旧支付下单） | 既有订单契约 `/api/orders` | 前端改展示 | 下单走既有订单契约，五域不新增下单端点 |
| `ZWXC-Star/pagesSub/author/write.uvue` 文档图标 | 文档图标配置/扩展名映射 | 无 | 前端改展示 | 按扩展名前端映射或沿用既有配置接口，五域契约不提供图标字段 |

## 6. 公共用户资料（五域页面共用）

| 前端位置（文件:行号） | 前端字段 / 用法 | 契约字段（openapi 2.0.0） | 处置 | 说明 / 前端动作 |
|---|---|---|---|---|
| `ZWXC-Star/pages/mine/index.uvue:440`、`pages/sign/index.uvue:386` | `integral`（用户资料积分） | `UserProfile.integral` | 补进契约 | 前端直接读 `UserProfile.integral` |
| `ZWXC-Star/pages/mine/index.uvue:465`、`pagesSub/author/center.uvue:233`、`pagesSub/author/write.uvue:759` | `is_author`（0/1） | `UserProfile.is_author`（boolean） | 补进契约 | 前端改布尔判断 |
| `ZWXC-Star/pages/mine/index.uvue:469` | `is_spread`（0/1） | `UserProfile.is_promoter`（boolean） | 补进契约 | 前端改布尔判断 |
| `ZWXC-Star/pagesSub/author/center.uvue:234`、`pagesSub/author/write.uvue:760` | `is_author_verify` | 无 | 删字段 | 取消免审核白名单，前端删除相关徽标与分支 |
| `ZWXC-Star/pages/mine/index.uvue:35`、`pagesSub/author/center.uvue` | `vip_id`、`expiretime` 等会员字段 | 五域契约不提供 | 前端改展示 | 不纳入五域；会员状态改读既有会员/登录契约字段，未提供时隐藏会员徽标 |
| `ZWXC-Star/pagesSub/author/center.uvue` 头部 | `sex`、`user_sign`、`user_background` 等用户资料 | 五域契约不提供 | 前端改展示 | 不纳入五域；沿用既有用户资料接口，未返回时使用默认头像/空签名 |

## 7. 汇总

- 表内共 98 行（2026-12-21 按表内「处置」列逐行统计，不统计「说明」列关键词；含 2.0.0/D-047 新增行）：
  - 含「补进契约」处置 **75 行**：积分签到 17、推广返佣 18、举报 3、作者入驻 6、作者发布 28、公共资料 3；均由 `openapi.yaml` 2.0.0 对应 schema 承载。
  - 含「前端改展示」处置 **18 行**：积分签到 3、推广返佣 3、举报 1、作者入驻 3、作者发布 6、公共资料 2；包括会员/邀请/解锁奖励分值、业务数值 `null` 显示「暂未开放」、`author_income_intro`、`author_write_type`、`author_protocol` 文案、提现页改调既有 `/withdrawals`、分类树改调既有 `/categories/tree`、文档图标映射、作者内容页作者信息、`getSucaiStatus` 解锁状态、旧下单改走 `/orders`、会员/签名资料字段。
  - 含「删字段」处置 **8 行**：多级分销 `user_type`/`rebate_type=2` 及「下级/被动」tab、`is_author_verify`、`share_count` 与分享次数排序、`docTitle`/`sucai_doc_title`、`user_id` 列表入参、举报奖励字段。
  - 组合行 **3 行**（同一行处置列同时含两种处置），因此分项合计 101 = 98 + 3（75 + 18 + 8 = 101，组合行被重复计入一次）。
