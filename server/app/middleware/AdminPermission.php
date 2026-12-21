<?php
declare(strict_types=1);

namespace app\middleware;

use app\exception\BusinessException;
use app\service\RbacService;
use app\support\AdminContext;
use Closure;
use think\Request;
use think\Response;

/**
 * 管理端权限中间件：按路由路径匹配所需权限码，默认拒绝（403/40301）。
 * 权限码清单与 x-permission 待定稿，此处为暂定映射。
 */
class AdminPermission
{
    private const SESSION_ONLY = [
        '#^adminapi/auth/me$#',
        '#^adminapi/auth/logout$#',
    ];

    private const ROUTE_PERMISSIONS = [
        ['GET',   '#^adminapi/admins(/\d+)?$#',                  'admin.manage'],
        ['POST',  '#^adminapi/admins$#',                         'admin.manage'],
        ['PATCH', '#^adminapi/admins/\d+$#',                     'admin.manage'],
        ['GET',   '#^adminapi/roles(/\d+)?$#',                   'role.manage'],
        ['POST',  '#^adminapi/roles$#',                          'role.manage'],
        ['PATCH', '#^adminapi/roles/\d+$#',                      'role.manage'],
        ['GET',   '#^adminapi/audit-logs$#',                     'audit.view'],
        // 支付配置（仅超管 setting.payment）
        ['GET',    '#^adminapi/payment-configs$#',                'setting.payment'],
        ['POST',   '#^adminapi/payment-configs$#',                'setting.payment'],
        ['GET',    '#^adminapi/payment-configs/\d+$#',            'setting.payment'],
        ['PATCH',  '#^adminapi/payment-configs/\d+$#',            'setting.payment'],
        ['POST',   '#^adminapi/payment-configs/\d+/test$#',       'setting.payment'],
        // 会员计划 CRUD
        ['GET',    '#^adminapi/membership-plans$#',               'membership_plan.manage'],
        ['POST',   '#^adminapi/membership-plans$#',               'membership_plan.manage'],
        ['GET',    '#^adminapi/membership-plans/\d+$#',           'membership_plan.manage'],
        ['PATCH',  '#^adminapi/membership-plans/\d+$#',           'membership_plan.manage'],
        ['DELETE', '#^adminapi/membership-plans/\d+$#',           'membership_plan.manage'],
        // 会员设置（折扣 / 每月免费额度 / 开关）
        ['GET',    '#^adminapi/settings/membership$#',            'setting.manage'],
        ['PATCH',  '#^adminapi/settings/membership$#',            'setting.manage'],
        // 广告位配置（复用 setting.manage，不新增权限码）
        ['GET',    '#^adminapi/settings/ad-slots$#',              'setting.manage'],
        ['PATCH',  '#^adminapi/settings/ad-slots$#',              'setting.manage'],
        // 已废弃：历史兼容开关（setting.manage，不影响访问判定）
        ['GET',    '#^adminapi/settings/membership-unlocks-all$#', 'setting.manage'],
        ['PATCH',  '#^adminapi/settings/membership-unlocks-all$#', 'setting.manage'],
        // 订单与人工退款
        ['GET',    '#^adminapi/orders$#',                         'order.view'],
        ['GET',    '#^adminapi/orders/\d+$#',                     'order.view'],
        ['POST',   '#^adminapi/orders/\d+/close$#',               'order.manage'],
        ['POST',   '#^adminapi/orders/\d+/refund$#',              'refund.approve'],
        ['POST',   '#^adminapi/refund-records/\d+/complete$#',    'refund.approve'],
        // 日对账任务（reconcile.manage）
        ['GET',    '#^adminapi/reconcile-tasks$#',                'reconcile.manage'],
        ['POST',   '#^adminapi/reconcile-tasks$#',                'reconcile.manage'],
        ['GET',    '#^adminapi/reconcile-tasks/\d+$#',            'reconcile.manage'],
        // 每日对账差异
        ['GET',    '#^adminapi/reconcile-diffs$#',                'reconcile.manage'],
        ['GET',    '#^adminapi/reconcile-diffs/\d+$#',            'reconcile.manage'],
        ['POST',   '#^adminapi/reconcile-diffs/\d+/resolve$#',    'reconcile.manage'],
        // 对账差异重试（reconcile.manage）
        ['POST',   '#^adminapi/reconcile-diffs/\d+/retry$#',      'reconcile.manage'],
        // 提现审核/打款与分润查询（withdraw.approve，默认仅超管；财务角色待契约/种子拍板）
        ['GET',    '#^adminapi/withdrawals$#',                    'withdraw.approve'],
        ['GET',    '#^adminapi/withdrawals/\d+$#',                'withdraw.approve'],
        ['POST',   '#^adminapi/withdrawals/\d+/approve$#',        'withdraw.approve'],
        ['POST',   '#^adminapi/withdrawals/\d+/reject$#',         'withdraw.approve'],
        ['POST',   '#^adminapi/withdrawals/\d+/pay$#',            'withdraw.approve'],
        ['GET',    '#^adminapi/rebates/summary$#',                'withdraw.approve'],
        ['GET',    '#^adminapi/rebates$#',                        'withdraw.approve'],
        ['GET',    '#^adminapi/rebates/\d+$#',                    'withdraw.approve'],
        // 版权投诉工单（复用 resource.takedown，未新增权限码）
        ['GET',    '#^adminapi/takedown-requests$#',              'resource.takedown'],
        ['POST',   '#^adminapi/takedown-requests$#',              'resource.takedown'],
        ['GET',    '#^adminapi/takedown-requests/\d+$#',          'resource.takedown'],
        ['POST',   '#^adminapi/takedown-requests/\d+/temp-takedown$#',    'resource.takedown'],
        ['POST',   '#^adminapi/takedown-requests/\d+/confirm-takedown$#', 'resource.takedown'],
        ['POST',   '#^adminapi/takedown-requests/\d+/reject$#',           'resource.takedown'],
        ['POST',   '#^adminapi/takedown-requests/\d+/restore$#',          'resource.takedown'],
        // 外链巡检、白名单与签名跳转
        ['GET',    '#^adminapi/link-checks$#',                   'link.manage'],
        ['POST',   '#^adminapi/link-checks$#',                   'link.manage'],
        ['GET',    '#^adminapi/link-checks/\d+$#',               'link.manage'],
        ['POST',   '#^adminapi/link-checks/\d+/retry-failed$#',  'link.manage'],
        ['GET',    '#^adminapi/settings/link-domain-whitelist$#', 'link.manage'],
        ['PATCH',  '#^adminapi/settings/link-domain-whitelist$#', 'link.manage'],
        // 网盘链接失效检测（复用 link.manage）
        ['GET',    '#^adminapi/netdisk-checks$#',                        'link.manage'],
        ['POST',   '#^adminapi/netdisk-checks$#',                        'link.manage'],
        ['GET',    '#^adminapi/netdisk-checks/results$#',                'link.manage'],
        ['GET',    '#^adminapi/netdisk-checks/\d+$#',                    'link.manage'],
        ['POST',   '#^adminapi/netdisk-checks/results/\d+/recheck$#',    'link.manage'],
        ['POST',   '#^adminapi/netdisk-checks/results/\d+/mark$#',       'link.manage'],
        // 报表（概览/趋势/CSV 导出，均需 report.view）
        ['GET',    '#^adminapi/reports/overview$#',               'report.view'],
        ['GET',    '#^adminapi/reports/trends$#',                 'report.view'],
        ['GET',    '#^adminapi/reports/export$#',                 'report.view'],
        // 日报（日报/日报 CSV 导出，复用 report.view）
        ['GET',    '#^adminapi/reports/daily$#',                  'report.view'],
        ['GET',    '#^adminapi/reports/daily/export$#',           'report.view'],
        // 流量来源归因报表（只读，沿用 report.view）
        ['GET',    '#^adminapi/reports/attribution/summary$#',    'report.view'],
        ['GET',    '#^adminapi/reports/attribution/sources$#',    'report.view'],
        ['GET',    '#^adminapi/reports/attribution/orders$#',     'report.view'],
        // 广告事件报表（汇总/明细/CSV 导出，均需 report.view）
        ['GET',    '#^adminapi/reports/ads/summary$#',            'report.view'],
        ['GET',    '#^adminapi/reports/ads/events$#',             'report.view'],
        ['GET',    '#^adminapi/reports/ads/events/export$#',      'report.view'],
        // 用户行为只读查询（收藏/浏览历史/下载记录，沿用 report.view）
        ['GET',    '#^adminapi/favorites$#',                      'report.view'],
        ['GET',    '#^adminapi/view-histories$#',                 'report.view'],
        ['GET',    '#^adminapi/download-records$#',               'report.view'],
        // 得到大脑只读导入（只读导入与素材查询，均需 integration.manage；无写回端点）
        ['GET',    '#^adminapi/biji/imports$#',                   'integration.manage'],
        ['POST',   '#^adminapi/biji/imports$#',                   'integration.manage'],
        ['GET',    '#^adminapi/biji/imports/\d+$#',               'integration.manage'],
        ['POST',   '#^adminapi/biji/imports/\d+/retry-failed$#',  'integration.manage'],
        ['GET',    '#^adminapi/biji/items$#',                     'integration.manage'],
        ['POST',   '#^adminapi/biji/items/convert-batch$#',       'integration.manage'],
        ['POST',   '#^adminapi/biji/items/\d+/convert$#',         'integration.manage'],
        ['GET',    '#^adminapi/biji/items/\d+$#',                 'integration.manage'],
        ['GET',    '#^adminapi/biji/quota$#',                     'integration.manage'],
        // 资讯与周报（article.view/edit/publish）
        ['GET',    '#^adminapi/articles$#',                       'article.view'],
        ['POST',   '#^adminapi/articles$#',                       'article.edit'],
        ['POST',   '#^adminapi/articles/preview$#',               'article.edit'],
        ['GET',    '#^adminapi/articles/\d+$#',                   'article.view'],
        ['PATCH',  '#^adminapi/articles/\d+$#',                   'article.edit'],
        ['POST',   '#^adminapi/articles/\d+/publish$#',           'article.publish'],
        ['POST',   '#^adminapi/articles/\d+/offline$#',           'article.publish'],
        ['GET',    '#^adminapi/weeklies$#',                       'article.view'],
        // 资讯分类/栏目与标签词典（复用 article.view/edit）
        ['GET',    '#^adminapi/article-categories$#',             'article.view'],
        ['POST',   '#^adminapi/article-categories$#',             'article.edit'],
        ['PATCH',  '#^adminapi/article-categories/\d+$#',         'article.edit'],
        ['DELETE', '#^adminapi/article-categories/\d+$#',         'article.edit'],
        ['GET',    '#^adminapi/article-tags$#',                   'article.view'],
        ['POST',   '#^adminapi/article-tags$#',                   'article.edit'],
        ['PATCH',  '#^adminapi/article-tags/\d+$#',               'article.edit'],
        // 小程序审核合规（compliance.view/manage/override）
        ['GET',    '#^adminapi/compliance/rules$#',               'compliance.view'],
        ['POST',   '#^adminapi/compliance/rules$#',               'compliance.manage'],
        ['GET',    '#^adminapi/compliance/rules/\d+$#',           'compliance.view'],
        ['PATCH',  '#^adminapi/compliance/rules/\d+$#',           'compliance.manage'],
        ['DELETE', '#^adminapi/compliance/rules/\d+$#',           'compliance.manage'],
        ['POST',   '#^adminapi/compliance/scans$#',               'compliance.manage'],
        ['GET',    '#^adminapi/compliance/scans$#',               'compliance.view'],
        ['GET',    '#^adminapi/compliance/scans/\d+$#',           'compliance.view'],
        ['POST',   '#^adminapi/compliance/overrides$#',           'compliance.override'],
        ['POST',   '#^adminapi/compliance/rescans$#',             'compliance.manage'],
        ['GET',    '#^adminapi/compliance/items$#',               'compliance.view'],
        // 专题合集（topic.view/edit/publish；[^/]+ 兜底放行非数字 topic_id 至控制器返回 422/40001）
        ['GET',    '#^adminapi/topics$#',                         'topic.view'],
        ['POST',   '#^adminapi/topics$#',                         'topic.edit'],
        ['GET',    '#^adminapi/topics/\d+$#',                     'topic.view'],
        ['GET',    '#^adminapi/topics/[^/]+$#',                   'topic.view'],
        ['PATCH',  '#^adminapi/topics/\d+$#',                     'topic.edit'],
        ['PATCH',  '#^adminapi/topics/[^/]+$#',                   'topic.edit'],
        ['PUT',    '#^adminapi/topics/\d+/items$#',               'topic.edit'],
        ['PUT',    '#^adminapi/topics/[^/]+/items$#',             'topic.edit'],
        ['POST',   '#^adminapi/topics/\d+/publish$#',             'topic.publish'],
        ['POST',   '#^adminapi/topics/[^/]+/publish$#',           'topic.publish'],
        ['POST',   '#^adminapi/topics/\d+/offline$#',             'topic.publish'],
        ['POST',   '#^adminapi/topics/[^/]+/offline$#',           'topic.publish'],
        // 内容中台（contracts/admin.yaml 2.1.0，/content/* 18 接口）
        ['GET',    '#^adminapi/content/documents$#',                      'content.documents.view'],
        ['POST',   '#^adminapi/content/documents/import-biji$#',          'content.documents.import'],
        ['POST',   '#^adminapi/content/documents/upload$#',               'content.documents.import'],
        ['GET',    '#^adminapi/content/documents/\d+$#',                  'content.documents.view'],
        ['DELETE', '#^adminapi/content/documents/\d+$#',                  'content.documents.manage'],
        ['GET',    '#^adminapi/content/slices$#',                         'content.slices.view'],
        ['POST',   '#^adminapi/content/slices/trigger-chunk/\d+$#',       'content.slices.manage'],
        ['POST',   '#^adminapi/content/slices/to-draft$#',                'content.slices.manage'],
        ['GET',    '#^adminapi/content/generations$#',                    'content.generations.view'],
        ['POST',   '#^adminapi/content/generations$#',                    'content.generations.manage'],
        ['GET',    '#^adminapi/content/generations/\d+$#',                'content.generations.view'],
        ['POST',   '#^adminapi/content/generations/\d+/retry$#',          'content.generations.manage'],
        ['POST',   '#^adminapi/content/generations/\d+/audit$#',          'content.generations.audit'],
        ['GET',    '#^adminapi/content/distributions$#',                  'content.distributions.view'],
        ['POST',   '#^adminapi/content/distributions$#',                  'content.distributions.manage'],
        ['GET',    '#^adminapi/content/distributions/\d+$#',              'content.distributions.view'],
        ['POST',   '#^adminapi/content/distributions/\d+/revoke$#',       'content.distributions.manage'],
        ['GET',    '#^adminapi/content/feishu/config$#',                  'content.distributions.view'],
        // 资源
        ['GET',    '#^adminapi/resources$#',                     'resource.view'],
        ['GET',    '#^adminapi/resources/\d+$#',                 'resource.view'],
        ['GET',    '#^adminapi/resources/\d+/link-redirect-url$#', 'resource.view'],
        ['GET',    '#^adminapi/resources/\d+/download-url$#',    'resource.view'],
        ['POST',   '#^adminapi/resources$#',                     'resource.edit'],
        ['PATCH',  '#^adminapi/resources/\d+$#',                 'resource.edit'],
        ['DELETE', '#^adminapi/resources/\d+$#',                 'resource.edit'],
        ['POST',   '#^adminapi/resources/\d+/publish$#',         'resource.publish'],
        ['POST',   '#^adminapi/resources/\d+/offline$#',         'resource.publish'],
        ['POST',   '#^adminapi/resources/\d+/takedown-pending$#', 'resource.takedown'],
        ['POST',   '#^adminapi/resources/\d+/takedown$#',        'resource.takedown'],
        ['POST',   '#^adminapi/resources/batch-pricing$#',       'resource.edit'],
        // 批量任务
        ['GET',    '#^adminapi/batch-jobs$#',                    'resource.price'],
        ['GET',    '#^adminapi/batch-jobs/\d+$#',                'resource.price'],
        ['POST',   '#^adminapi/batch-jobs/\d+/retry-failed$#',   'resource.edit'],
        // 资源导入（contracts/admin.yaml /imports*，均需 resource.import）
        ['GET',    '#^adminapi/imports$#',                       'resource.import'],
        ['POST',   '#^adminapi/imports$#',                       'resource.import'],
        ['GET',    '#^adminapi/imports/backlog$#',               'resource.import'],
        ['GET',    '#^adminapi/imports/\d+$#',                   'resource.import'],
        ['GET',    '#^adminapi/imports/\d+/items$#',             'resource.import'],
        ['POST',   '#^adminapi/imports/\d+/retry-failed$#',      'resource.import'],
        ['POST',   '#^adminapi/imports/\d+/cancel$#',            'resource.import'],
        // 分类
        ['GET',    '#^adminapi/categories$#',                    'resource.view'],
        ['GET',    '#^adminapi/categories/tree$#',               'resource.view'],
        ['POST',   '#^adminapi/categories$#',                    'resource.edit'],
        ['PATCH',  '#^adminapi/categories/\d+$#',                'resource.edit'],
        ['DELETE', '#^adminapi/categories/\d+$#',                'resource.edit'],
        // 标签
        ['GET',    '#^adminapi/tags$#',                          'resource.view'],
        ['POST',   '#^adminapi/tags$#',                          'resource.edit'],
        ['PATCH',  '#^adminapi/tags/\d+$#',                      'resource.edit'],
        ['DELETE', '#^adminapi/tags/\d+$#',                      'resource.edit'],
        // 权益（查询/授予/撤销均要求 entitlement.manage，仅超管）
        ['GET',    '#^adminapi/entitlements$#',                  'entitlement.manage'],
        ['POST',   '#^adminapi/entitlements$#',                  'entitlement.manage'],
        ['POST',   '#^adminapi/entitlements/\d+/revoke$#',       'entitlement.manage'],
        // 发布任务
        ['GET',    '#^adminapi/publish-tasks$#',                 'resource.publish'],
        ['POST',   '#^adminapi/publish-tasks/\d+/retry$#',       'resource.publish'],
        // 上传（签名/回调/本地 mock 直传均要求 resource.edit）
        ['POST',   '#^adminapi/uploads/signature$#',             'resource.edit'],
        ['POST',   '#^adminapi/uploads/callback$#',              'resource.edit'],
        ['PUT',    '#^adminapi/uploads/local$#',                 'resource.edit'],
    ];

    /**
     * 附加权限（路由除主权限外还需同时具备的权限码；如批量改价/重试需 resource.price）。
     */
    private const ROUTE_EXTRA_PERMISSIONS = [
        ['POST', '#^adminapi/resources/batch-pricing$#',      'resource.price'],
        ['POST', '#^adminapi/batch-jobs/\d+/retry-failed$#',  'resource.price'],
    ];

    /**
     * 条件权限（路由需具备列表内任一权限码，再由控制器/服务按 content_type 精确校验）。
     * /publish-jobs*：resource → resource.publish；article/weekly → article.publish。
     */
    private const ROUTE_ANY_PERMISSIONS = [
        ['GET',  '#^adminapi/publish-jobs$#',                    ['resource.publish', 'article.publish']],
        ['POST', '#^adminapi/publish-jobs$#',                    ['resource.publish', 'article.publish']],
        ['GET',  '#^adminapi/publish-jobs/\d+$#',                ['resource.publish', 'article.publish']],
        ['POST', '#^adminapi/publish-jobs/\d+/retry-failed$#',   ['resource.publish', 'article.publish']],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $context = AdminContext::ensure($request);
        $path = $this->normalizePath();
        $method = strtoupper($request->method());

        foreach (self::SESSION_ONLY as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return $next($request);
            }
        }

        $required = null;
        foreach (self::ROUTE_PERMISSIONS as [$allowedMethod, $pattern, $permCode]) {
            if ($method === $allowedMethod && preg_match($pattern, $path) === 1) {
                $required = $permCode;
                break;
            }
        }
        $anyAllowed = null;
        if ($required === null) {
            foreach (self::ROUTE_ANY_PERMISSIONS as [$allowedMethod, $pattern, $permCodes]) {
                if ($method === $allowedMethod && preg_match($pattern, $path) === 1) {
                    $anyAllowed = $permCodes;
                    break;
                }
            }
        }
        if ($required === null && $anyAllowed === null) {
            throw new BusinessException(403, 40301, '无权限');
        }

        $rbac = new RbacService();
        if ($required !== null) {
            if (!$rbac->hasPermission($context, $required)) {
                throw new BusinessException(403, 40301, '无权限');
            }
        } else {
            $passed = false;
            foreach ($anyAllowed as $permCode) {
                if ($rbac->hasPermission($context, $permCode)) {
                    $passed = true;
                    break;
                }
            }
            if (!$passed) {
                throw new BusinessException(403, 40301, '无权限');
            }
        }
        foreach (self::ROUTE_EXTRA_PERMISSIONS as [$extraMethod, $extraPattern, $extraPerm]) {
            if ($method === $extraMethod && preg_match($extraPattern, $path) === 1) {
                if (!$rbac->hasPermission($context, $extraPerm)) {
                    throw new BusinessException(403, 40301, '无权限');
                }
            }
        }

        return $next($request);
    }

    private function normalizePath(): string
    {
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '');
        $path = ltrim($path, '/');
        if (str_starts_with($path, 'index.php/')) {
            $path = substr($path, strlen('index.php/'));
        }

        return rtrim($path, '/');
    }
}
