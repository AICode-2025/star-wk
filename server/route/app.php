<?php
declare(strict_types=1);

use think\facade\Route;

Route::get('health', '\app\controller\Health@index');
Route::get('api/ping', '\app\api\controller\Ping@index');
Route::get('adminapi/ping', '\app\admin\controller\Ping@index');

// C 端公共读接口（公开只读，无登录要求；声明 429 的路由统一挂限流）
Route::get('api/resources', '\app\api\controller\Resource@index')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/resources/<resource_id>/download-url', '\app\api\controller\Resource@downloadUrl')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/resources/<resource_id>/link-url', '\app\api\controller\Resource@linkUrl')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/link/<resource_id>', '\app\api\controller\Link@follow')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/resources/<resource_id>', '\app\api\controller\Resource@show')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/downloads/local', '\app\api\controller\Download@local')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/search', '\app\api\controller\Search@index')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/categories/tree', '\app\api\controller\Category@tree')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/tags', '\app\api\controller\Tag@index')
    ->middleware(\app\middleware\ApiRateLimit::class);
// C 端资讯与周报（公开只读，仅 published）
Route::get('api/articles', '\app\api\controller\Article@index')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/articles/<article_id>', '\app\api\controller\Article@show')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/weeklies', '\app\api\controller\Article@weeklies')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/weeklies/<article_id>', '\app\api\controller\Article@weeklyShow')
    ->middleware(\app\middleware\ApiRateLimit::class);
// C 端专题合集（公开只读，仅 published 且当前端可见）
Route::get('api/topics', '\app\api\controller\Topic@index')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/topics/<topic_id>/items', '\app\api\controller\Topic@items')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/topics/<topic_id>', '\app\api\controller\Topic@show')
    ->middleware(\app\middleware\ApiRateLimit::class);

// C 端公开接口：微信登录（IP+用户限流 429/42901）、会员计划列表
Route::post('api/auth/wechat-login', '\app\api\controller\Auth@wechatLogin')
    ->middleware(\app\middleware\ApiRateLimit::class);
// H5 微信网页授权登录（公开，一次性 state；失败 422/42211，上游异常 500/50002）
Route::get('api/auth/h5/authorize', '\app\api\controller\Auth@h5Authorize')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::post('api/auth/h5/callback', '\app\api\controller\Auth@h5Callback')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::get('api/membership-plans', '\app\api\controller\MembershipPlan@index')
    ->middleware(\app\middleware\ApiRateLimit::class);

// C 端需登录接口（限流 -> JWT：Authorization: <token>）
Route::get('api/auth/me', '\app\api\controller\Auth@me')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/auth/logout', '\app\api\controller\Auth@logout')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/orders', '\app\api\controller\Order@create')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::get('api/orders', '\app\api\controller\Order@index')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::get('api/orders/<order_id>/status', '\app\api\controller\Order@status')
    ->pattern(['order_id' => '\d+'])
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/orders/<order_id>/query', '\app\api\controller\Order@query')
    ->pattern(['order_id' => '\d+'])
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::get('api/orders/<order_id>', '\app\api\controller\Order@show')
    ->pattern(['order_id' => '\d+'])
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
// 提现申请/我的提现（限流 -> JWT；契约 /withdrawals 声明 429/42901）
Route::post('api/withdrawals', '\app\api\controller\Withdraw@create')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::get('api/withdrawals', '\app\api\controller\Withdraw@index')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
// 版权/侵权投诉公开入口（匿名可提交；IP 限流 429/42901，不挂 JWT）
Route::post('api/copyright/complaints', '\app\api\controller\Copyright@create')
    ->middleware(\app\middleware\ApiRateLimit::class);
// 流量来源归因：匿名访问上报（公开 + IP 限流）与登录后绑定（限流 + JWT）
Route::post('api/attribution/visits', '\app\api\controller\Attribution@reportVisit')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::post('api/attribution/bind', '\app\api\controller\Attribution@bind')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
// C 端广告位：公开只读配置 + 事件上报（可选 JWT；事件上报在 AdService 内按 user_id/device_id/IP 限流）
Route::get('api/ads/config', '\app\api\controller\Ad@config')
    ->middleware(\app\middleware\ApiRateLimit::class);
Route::post('api/ads/events', '\app\api\controller\Ad@reportEvent');
Route::post('api/payments/jsapi/prepay', '\app\api\controller\Payment@prepay')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
// H5 微信支付（公众号 JSAPI / MWEB）与支付宝 WAP 预支付
Route::post('api/payments/wechat/h5/prepay', '\app\api\controller\Payment@wechatH5Prepay')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/payments/alipay/wap/prepay', '\app\api\controller\Payment@alipayWapPrepay')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/payments/alipay/query', '\app\api\controller\Payment@alipayQuery')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);

// C 端收藏（JWT，仅本人；openapi.yaml，/favorites 2 path / 4 op）
Route::get('api/favorites', '\app\api\controller\Favorite@index')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/favorites', '\app\api\controller\Favorite@create')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::delete('api/favorites', '\app\api\controller\Favorite@clear')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::delete('api/favorites/<favorite_id>', '\app\api\controller\Favorite@remove')
    ->pattern(['favorite_id' => '[^/]+'])
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);

// C 端浏览历史（JWT，仅本人；openapi.yaml，/view-histories 2 path / 4 op）
Route::get('api/view-histories', '\app\api\controller\ViewHistory@index')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/view-histories', '\app\api\controller\ViewHistory@create')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::delete('api/view-histories', '\app\api\controller\ViewHistory@clear')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::delete('api/view-histories/<history_id>', '\app\api\controller\ViewHistory@remove')
    ->pattern(['history_id' => '[^/]+'])
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);

// C 端下载记录（JWT，仅本人；openapi.yaml，/download-records 2 path / 3 op）
Route::get('api/download-records', '\app\api\controller\DownloadRecord@index')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::delete('api/download-records', '\app\api\controller\DownloadRecord@clear')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::delete('api/download-records/<record_id>', '\app\api\controller\DownloadRecord@remove')
    ->pattern(['record_id' => '[^/]+'])
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);

// C 端积分签到（JWT，仅本人；openapi.yaml 2.0.0，/score 3 path / 3 op）
Route::get('api/score/summary', '\app\api\controller\Score@summary')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::post('api/score/sign', '\app\api\controller\Score@sign')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);
Route::get('api/score/records', '\app\api\controller\Score@records')
    ->middleware([\app\middleware\ApiRateLimit::class, \app\middleware\ApiAuth::class]);

// 微信支付 API v3 回调（公开路由，外部协议，不走 JWT / 统一 Envelope）
Route::post('api/payments/wechat/notify', '\app\api\controller\Payment@wechatNotify');
// 支付宝异步通知（公开路由，application/x-www-form-urlencoded，纯文本 success/fail）
Route::post('api/payments/alipay/notify', '\app\api\controller\Payment@alipayNotify');

// 管理端登录（公开，不需要 Session/CSRF；IP 维度限流 429/42901，阈值比 api_default 更严）
Route::post('adminapi/auth/login', '\app\admin\controller\Auth@login')
    ->middleware(\app\middleware\ApiRateLimit::class);

// 管理端受保护接口：Session -> CSRF -> 权限
Route::group('adminapi', function () {
    Route::post('auth/logout', '\app\admin\controller\Auth@logout');
    Route::get('auth/me', '\app\admin\controller\Auth@me');

    Route::get('admins', '\app\admin\controller\Admin@index');
    Route::post('admins', '\app\admin\controller\Admin@create');
    Route::rule('admins/<admin_id>', '\app\admin\controller\Admin@update', 'PATCH')->pattern(['admin_id' => '\d+']);

    Route::get('roles', '\app\admin\controller\Role@index');
    Route::post('roles', '\app\admin\controller\Role@create');
    Route::rule('roles/<role_id>', '\app\admin\controller\Role@update', 'PATCH')->pattern(['role_id' => '\d+']);

    Route::get('audit-logs', '\app\admin\controller\AuditLog@index');

    // 资源 CRUD、发布与下架
    Route::get('resources', '\app\admin\controller\Resource@index');
    Route::post('resources', '\app\admin\controller\Resource@create');
    Route::get('resources/<resource_id>', '\app\admin\controller\Resource@show')->pattern(['resource_id' => '\d+']);
    Route::rule('resources/<resource_id>', '\app\admin\controller\Resource@update', 'PATCH')->pattern(['resource_id' => '\d+']);
    Route::delete('resources/<resource_id>', '\app\admin\controller\Resource@delete')->pattern(['resource_id' => '\d+']);
    Route::get('resources/<resource_id>/download-url', '\app\admin\controller\Resource@downloadUrl')->pattern(['resource_id' => '\d+']);
    Route::get('resources/<resource_id>/link-redirect-url', '\app\admin\controller\Resource@linkRedirectUrl')->pattern(['resource_id' => '\d+']);
    Route::post('resources/<resource_id>/publish', '\app\admin\controller\Resource@publish')->pattern(['resource_id' => '\d+']);
    Route::post('resources/<resource_id>/offline', '\app\admin\controller\Resource@offline')->pattern(['resource_id' => '\d+']);
    Route::post('resources/<resource_id>/takedown-pending', '\app\admin\controller\Resource@takedownPending')->pattern(['resource_id' => '\d+']);
    Route::post('resources/<resource_id>/takedown', '\app\admin\controller\Resource@takedown')->pattern(['resource_id' => '\d+']);
    Route::post('resources/batch-pricing', '\app\admin\controller\Resource@batchPricing');

    // 批量任务查询与失败项重试
    Route::get('batch-jobs', '\app\admin\controller\BatchJob@index');
    Route::get('batch-jobs/<job_id>', '\app\admin\controller\BatchJob@show')->pattern(['job_id' => '\d+']);
    Route::post('batch-jobs/<job_id>/retry-failed', '\app\admin\controller\BatchJob@retryFailed')->pattern(['job_id' => '\d+']);

    // 内容手动发布任务（素材/资讯/周报批量发布与下线；按 content_type 条件校验发布权限）
    Route::get('publish-jobs', '\app\admin\controller\PublishJob@index');
    Route::post('publish-jobs', '\app\admin\controller\PublishJob@store');
    Route::get('publish-jobs/<job_id>', '\app\admin\controller\PublishJob@show')->pattern(['job_id' => '\d+']);
    Route::post('publish-jobs/<job_id>/retry-failed', '\app\admin\controller\PublishJob@retryFailed')->pattern(['job_id' => '\d+']);

    // 资源导入（resource.import；复用 job/job_item）
    Route::get('imports', '\app\admin\controller\Import@index');
    Route::post('imports', '\app\admin\controller\Import@create');
    Route::get('imports/backlog', '\app\admin\controller\Import@backlog');
    Route::get('imports/<job_id>', '\app\admin\controller\Import@show')->pattern(['job_id' => '\d+']);
    Route::get('imports/<job_id>/items', '\app\admin\controller\Import@items')->pattern(['job_id' => '\d+']);
    Route::post('imports/<job_id>/retry-failed', '\app\admin\controller\Import@retryFailed')->pattern(['job_id' => '\d+']);
    Route::post('imports/<job_id>/cancel', '\app\admin\controller\Import@cancel')->pattern(['job_id' => '\d+']);

    // 分类（含树形扩展接口）与标签
    Route::get('categories/tree', '\app\admin\controller\Category@tree');
    Route::get('categories', '\app\admin\controller\Category@index');
    Route::post('categories', '\app\admin\controller\Category@create');
    Route::rule('categories/<category_id>', '\app\admin\controller\Category@update', 'PATCH')->pattern(['category_id' => '\d+']);
    Route::delete('categories/<category_id>', '\app\admin\controller\Category@delete')->pattern(['category_id' => '\d+']);

    Route::get('tags', '\app\admin\controller\Tag@index');
    Route::post('tags', '\app\admin\controller\Tag@create');
    Route::rule('tags/<tag_id>', '\app\admin\controller\Tag@update', 'PATCH')->pattern(['tag_id' => '\d+']);
    Route::delete('tags/<tag_id>', '\app\admin\controller\Tag@delete')->pattern(['tag_id' => '\d+']);

    // 权益查询、后台授予与撤销
    Route::get('entitlements', '\app\admin\controller\Entitlement@index');
    Route::post('entitlements', '\app\admin\controller\Entitlement@create');
    Route::post('entitlements/<entitlement_id>/revoke', '\app\admin\controller\Entitlement@revoke')->pattern(['entitlement_id' => '\d+']);

    // 发布任务列表与单端重试
    Route::get('publish-tasks', '\app\admin\controller\PublishTask@index');
    Route::post('publish-tasks/<task_id>/retry', '\app\admin\controller\PublishTask@retry')->pattern(['task_id' => '\d+']);

    // 上传签名、本地 mock 直传（仅 local 环境）与回调
    Route::post('uploads/signature', '\app\admin\controller\Upload@signature');
    Route::post('uploads/callback', '\app\admin\controller\Upload@callback');
    Route::rule('uploads/local', '\app\admin\controller\Upload@local', 'PUT');

    // 会员计划 CRUD（membership_plan.manage）
    Route::get('membership-plans', '\app\admin\controller\MembershipPlan@index');
    Route::post('membership-plans', '\app\admin\controller\MembershipPlan@create');
    Route::get('membership-plans/<plan_id>', '\app\admin\controller\MembershipPlan@show')->pattern(['plan_id' => '\d+']);
    Route::rule('membership-plans/<plan_id>', '\app\admin\controller\MembershipPlan@update', 'PATCH')->pattern(['plan_id' => '\d+']);
    Route::delete('membership-plans/<plan_id>', '\app\admin\controller\MembershipPlan@delete')->pattern(['plan_id' => '\d+']);

    // 会员设置（setting.manage）：GET/PATCH /settings/membership
    Route::get('settings/membership', '\app\admin\controller\Setting@getMembershipSettings');
    Route::rule('settings/membership', '\app\admin\controller\Setting@updateMembershipSettings', 'PATCH');
    // 已废弃：历史兼容开关（不再影响访问判定/权益授予）
    Route::get('settings/membership-unlocks-all', '\app\admin\controller\Setting@getMembershipUnlocksAll');
    Route::rule('settings/membership-unlocks-all', '\app\admin\controller\Setting@updateMembershipUnlocksAll', 'PATCH');

    // 外链巡检任务/详情/失败项重试（link.manage）
    Route::get('link-checks', '\app\admin\controller\LinkCheck@index');
    Route::post('link-checks', '\app\admin\controller\LinkCheck@create');
    Route::get('link-checks/<job_id>', '\app\admin\controller\LinkCheck@detail')->pattern(['job_id' => '\d+']);
    Route::post('link-checks/<job_id>/retry-failed', '\app\admin\controller\LinkCheck@retryFailed')->pattern(['job_id' => '\d+']);

    // 外链域名白名单（link.manage）
    Route::get('settings/link-domain-whitelist', '\app\admin\controller\Setting@getLinkDomainWhitelist');
    Route::rule('settings/link-domain-whitelist', '\app\admin\controller\Setting@updateLinkDomainWhitelist', 'PATCH');

    // 广告位配置（setting.manage，复用 setting.key=ad_slots）
    Route::get('settings/ad-slots', '\app\admin\controller\Setting@getAdSlotSetting');
    Route::rule('settings/ad-slots', '\app\admin\controller\Setting@updateAdSlotSetting', 'PATCH');

    // 网盘链接失效检测（link.manage；结果路由先于 job_id 详情）
    Route::get('netdisk-checks', '\app\admin\controller\NetdiskCheck@index');
    Route::post('netdisk-checks', '\app\admin\controller\NetdiskCheck@create');
    Route::get('netdisk-checks/results', '\app\admin\controller\NetdiskCheck@results');
    Route::get('netdisk-checks/<job_id>', '\app\admin\controller\NetdiskCheck@detail')->pattern(['job_id' => '\d+']);
    Route::post('netdisk-checks/results/<result_id>/recheck', '\app\admin\controller\NetdiskCheck@recheck')->pattern(['result_id' => '\d+']);
    Route::post('netdisk-checks/results/<result_id>/mark', '\app\admin\controller\NetdiskCheck@mark')->pattern(['result_id' => '\d+']);

    // 订单列表/详情/关闭/人工退款登记与确认
    Route::get('orders', '\app\admin\controller\Order@index');
    Route::get('orders/<order_id>', '\app\admin\controller\Order@show')->pattern(['order_id' => '\d+']);
    Route::post('orders/<order_id>/close', '\app\admin\controller\Order@close')->pattern(['order_id' => '\d+']);
    Route::post('orders/<order_id>/refund', '\app\admin\controller\Order@refundApply')->pattern(['order_id' => '\d+']);
    Route::post('refund-records/<refund_id>/complete', '\app\admin\controller\Order@refundComplete')->pattern(['refund_id' => '\d+']);

    // 支付配置（仅超管 setting.payment；密钥/证书只写不读）
    Route::get('payment-configs', '\app\admin\controller\PaymentConfig@index');
    Route::post('payment-configs', '\app\admin\controller\PaymentConfig@create');
    Route::get('payment-configs/<config_id>', '\app\admin\controller\PaymentConfig@show')->pattern(['config_id' => '\d+']);
    Route::rule('payment-configs/<config_id>', '\app\admin\controller\PaymentConfig@update', 'PATCH')->pattern(['config_id' => '\d+']);
    Route::post('payment-configs/<config_id>/test', '\app\admin\controller\PaymentConfig@test')->pattern(['config_id' => '\d+']);

    // 日对账任务（reconcile.manage）：列表/详情/手动触发
    Route::get('reconcile-tasks', '\app\admin\controller\ReconcileTask@index');
    Route::post('reconcile-tasks', '\app\admin\controller\ReconcileTask@create');
    Route::get('reconcile-tasks/<task_id>', '\app\admin\controller\ReconcileTask@show')->pattern(['task_id' => '\d+']);

    // 每日对账差异（reconcile.manage）
    Route::get('reconcile-diffs', '\app\admin\controller\ReconcileDiff@index');
    Route::get('reconcile-diffs/<diff_id>', '\app\admin\controller\ReconcileDiff@show')->pattern(['diff_id' => '\d+']);
    Route::post('reconcile-diffs/<diff_id>/resolve', '\app\admin\controller\ReconcileDiff@resolve')->pattern(['diff_id' => '\d+']);
    // 对账差异重试（reconcile.manage；契约端点待补，见待决事项）
    Route::post('reconcile-diffs/<diff_id>/retry', '\app\admin\controller\ReconcileDiff@retry')->pattern(['diff_id' => '\d+']);

    // 提现审核与打款（withdraw.approve，敏感操作 confirm=true + 审计）
    Route::get('withdrawals', '\app\admin\controller\Withdraw@index');
    Route::get('withdrawals/<withdraw_id>', '\app\admin\controller\Withdraw@show')->pattern(['withdraw_id' => '\d+']);
    Route::post('withdrawals/<withdraw_id>/approve', '\app\admin\controller\Withdraw@approve')->pattern(['withdraw_id' => '\d+']);
    Route::post('withdrawals/<withdraw_id>/reject', '\app\admin\controller\Withdraw@reject')->pattern(['withdraw_id' => '\d+']);
    Route::post('withdrawals/<withdraw_id>/pay', '\app\admin\controller\Withdraw@pay')->pattern(['withdraw_id' => '\d+']);

    // 分润明细查询与汇总（withdraw.approve 财务权限）
    Route::get('rebates/summary', '\app\admin\controller\Rebate@summary');
    Route::get('rebates', '\app\admin\controller\Rebate@index');
    Route::get('rebates/<rebate_id>', '\app\admin\controller\Rebate@show')->pattern(['rebate_id' => '\d+']);

    // 版权投诉工单（resource.takedown，写操作需 CSRF + confirm=true 二次确认）
    Route::get('takedown-requests', '\app\admin\controller\TakedownRequest@index');
    Route::post('takedown-requests', '\app\admin\controller\TakedownRequest@create');
    Route::get('takedown-requests/<request_id>', '\app\admin\controller\TakedownRequest@show')->pattern(['request_id' => '\d+']);
    Route::post('takedown-requests/<request_id>/temp-takedown', '\app\admin\controller\TakedownRequest@tempTakedown')->pattern(['request_id' => '\d+']);
    Route::post('takedown-requests/<request_id>/confirm-takedown', '\app\admin\controller\TakedownRequest@confirmTakedown')->pattern(['request_id' => '\d+']);
    Route::post('takedown-requests/<request_id>/reject', '\app\admin\controller\TakedownRequest@reject')->pattern(['request_id' => '\d+']);
    Route::post('takedown-requests/<request_id>/restore', '\app\admin\controller\TakedownRequest@restore')->pattern(['request_id' => '\d+']);

    // 报表（report.view）：概览、趋势、CSV 导出（CSV 为显式非 Envelope 例外）
    Route::get('reports/overview', '\app\admin\controller\Report@overview');
    Route::get('reports/trends', '\app\admin\controller\Report@trends');
    Route::get('reports/export', '\app\admin\controller\Report@export');
    // 日报（report.view）：日报查询与 CSV 导出
    Route::get('reports/daily/export', '\app\admin\controller\Report@dailyExport');
    Route::get('reports/daily', '\app\admin\controller\Report@daily');
    // 流量来源归因报表（report.view，只读）
    Route::get('reports/attribution/summary', '\app\admin\controller\Attribution@summary');
    Route::get('reports/attribution/sources', '\app\admin\controller\Attribution@sources');
    Route::get('reports/attribution/orders', '\app\admin\controller\Attribution@orders');
    // 广告事件报表（report.view，只读；导出为 CSV 非 Envelope 例外）
    Route::get('reports/ads/summary', '\app\admin\controller\Report@adSummary');
    Route::get('reports/ads/events/export', '\app\admin\controller\Report@adEventExport');
    Route::get('reports/ads/events', '\app\admin\controller\Report@adEvents');

    // 用户行为只读查询（report.view，脱敏；不提供后台代删）
    Route::get('favorites', '\app\admin\controller\UserBehavior@favorites');
    Route::get('view-histories', '\app\admin\controller\UserBehavior@viewHistories');
    Route::get('download-records', '\app\admin\controller\UserBehavior@downloadRecords');

    // 得到大脑只读导入（integration.manage；不提供写回得到大脑端点）
    Route::get('biji/imports', '\app\admin\controller\Biji@index');
    Route::post('biji/imports', '\app\admin\controller\Biji@create');
    Route::get('biji/imports/<job_id>', '\app\admin\controller\Biji@detail')->pattern(['job_id' => '\d+']);
    Route::post('biji/imports/<job_id>/retry-failed', '\app\admin\controller\Biji@retryFailed')->pattern(['job_id' => '\d+']);
    Route::get('biji/items', '\app\admin\controller\Biji@items');
    Route::post('biji/items/convert-batch', '\app\admin\controller\Biji@convertBatch');
    Route::post('biji/items/<knowledge_id>/convert', '\app\admin\controller\Biji@convert')->pattern(['knowledge_id' => '\d+']);
    Route::get('biji/items/<knowledge_id>', '\app\admin\controller\Biji@itemDetail')->pattern(['knowledge_id' => '\d+']);
    Route::get('biji/quota', '\app\admin\controller\Biji@quota');

    // 资讯与周报（article.view/edit/publish）
    Route::get('articles', '\app\admin\controller\Article@index');
    Route::post('articles', '\app\admin\controller\Article@create');
    Route::post('articles/preview', '\app\admin\controller\Article@preview');
    Route::get('articles/<article_id>', '\app\admin\controller\Article@show');
    Route::rule('articles/<article_id>', '\app\admin\controller\Article@update', 'PATCH');
    Route::post('articles/<article_id>/publish', '\app\admin\controller\Article@publish');
    Route::post('articles/<article_id>/offline', '\app\admin\controller\Article@offline');
    Route::get('weeklies', '\app\admin\controller\Article@weeklies');

    // 资讯分类/栏目与标签词典（article.view/edit）
    Route::get('article-categories', '\app\admin\controller\ArticleCategory@index');
    Route::post('article-categories', '\app\admin\controller\ArticleCategory@create');
    Route::rule('article-categories/<category_id>', '\app\admin\controller\ArticleCategory@update', 'PATCH')->pattern(['category_id' => '\d+']);
    Route::delete('article-categories/<category_id>', '\app\admin\controller\ArticleCategory@delete')->pattern(['category_id' => '\d+']);
    Route::get('article-tags', '\app\admin\controller\ArticleTag@index');
    Route::post('article-tags', '\app\admin\controller\ArticleTag@create');
    Route::rule('article-tags/<tag_id>', '\app\admin\controller\ArticleTag@update', 'PATCH')->pattern(['tag_id' => '\d+']);

    // 小程序审核合规（规则/扫描/放行/重扫/状态）
    Route::get('compliance/rules', '\app\admin\controller\Compliance@rulesIndex');
    Route::post('compliance/rules', '\app\admin\controller\Compliance@rulesCreate');
    Route::get('compliance/rules/<rule_id>', '\app\admin\controller\Compliance@rulesShow')->pattern(['rule_id' => '\d+']);
    Route::rule('compliance/rules/<rule_id>', '\app\admin\controller\Compliance@rulesUpdate', 'PATCH')->pattern(['rule_id' => '\d+']);
    Route::delete('compliance/rules/<rule_id>', '\app\admin\controller\Compliance@rulesDelete')->pattern(['rule_id' => '\d+']);
    Route::post('compliance/scans', '\app\admin\controller\Compliance@scansCreate');
    Route::get('compliance/scans', '\app\admin\controller\Compliance@scansIndex');
    Route::get('compliance/scans/<scan_id>', '\app\admin\controller\Compliance@scansShow')->pattern(['scan_id' => '\d+']);
    Route::post('compliance/overrides', '\app\admin\controller\Compliance@overridesCreate');
    Route::post('compliance/rescans', '\app\admin\controller\Compliance@rescansCreate');
    Route::get('compliance/items', '\app\admin\controller\Compliance@itemsIndex');

    // 专题合集（topic.view/edit/publish）
    Route::get('topics', '\app\admin\controller\Topic@index');
    Route::post('topics', '\app\admin\controller\Topic@create');
    Route::get('topics/<topic_id>', '\app\admin\controller\Topic@show');
    Route::rule('topics/<topic_id>', '\app\admin\controller\Topic@update', 'PATCH');
    Route::rule('topics/<topic_id>/items', '\app\admin\controller\Topic@replaceItems', 'PUT');
    Route::post('topics/<topic_id>/publish', '\app\admin\controller\Topic@publish');
    Route::post('topics/<topic_id>/offline', '\app\admin\controller\Topic@offline');

    // 内容中台（contracts/admin.yaml 2.1.0，/content/* 18 接口）
    Route::get('content/documents', '\app\admin\controller\ContentDocument@index');
    Route::post('content/documents/import-biji', '\app\admin\controller\ContentDocument@importBiji');
    Route::post('content/documents/upload', '\app\admin\controller\ContentDocument@upload');
    Route::get('content/documents/<document_id>', '\app\admin\controller\ContentDocument@show')->pattern(['document_id' => '\d+']);
    Route::delete('content/documents/<document_id>', '\app\admin\controller\ContentDocument@archive')->pattern(['document_id' => '\d+']);
    Route::get('content/slices', '\app\admin\controller\ContentSlice@search');
    Route::post('content/slices/trigger-chunk/<document_id>', '\app\admin\controller\ContentSlice@triggerChunk')->pattern(['document_id' => '\d+']);
    Route::post('content/slices/to-draft', '\app\admin\controller\ContentSlice@toDraft');
    Route::get('content/generations', '\app\admin\controller\ContentGeneration@index');
    Route::post('content/generations', '\app\admin\controller\ContentGeneration@create');
    Route::get('content/generations/<generation_id>', '\app\admin\controller\ContentGeneration@show')->pattern(['generation_id' => '\d+']);
    Route::post('content/generations/<generation_id>/retry', '\app\admin\controller\ContentGeneration@retry')->pattern(['generation_id' => '\d+']);
    Route::post('content/generations/<generation_id>/audit', '\app\admin\controller\ContentGeneration@audit')->pattern(['generation_id' => '\d+']);
    Route::get('content/distributions', '\app\admin\controller\ContentDistribution@index');
    Route::post('content/distributions', '\app\admin\controller\ContentDistribution@dispatch');
    Route::get('content/distributions/<distribution_id>', '\app\admin\controller\ContentDistribution@show')->pattern(['distribution_id' => '\d+']);
    Route::post('content/distributions/<distribution_id>/revoke', '\app\admin\controller\ContentDistribution@revoke')->pattern(['distribution_id' => '\d+']);
    Route::get('content/feishu/config', '\app\admin\controller\ContentFeishu@config');
})->middleware([
    \app\middleware\AdminAuth::class,
    \app\middleware\AdminCsrf::class,
    \app\middleware\AdminPermission::class,
]);
