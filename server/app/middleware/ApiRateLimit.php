<?php
declare(strict_types=1);

namespace app\middleware;

use app\service\RateLimitService;
use app\support\ApiResponse;
use app\support\UserContext;
use Closure;
use think\Request;
use think\Response;

/**
 * C 端限流中间件：按路由映射作用域，按 IP+用户缓存计数。
 * - 登录 POST /api/auth/wechat-login -> wechat_login
 * - 预支付 POST /api/payments/jsapi/prepay -> jsapi_prepay
 * - 查单/状态 POST /api/orders/{id}/query、GET /api/orders/{id}/status -> order_query
 * - 版权投诉 POST /api/copyright/complaints -> copyright_complaint
 * - 提现申请/查询 POST|GET /api/withdrawals -> withdrawal
 * - 管理端登录 POST /adminapi/auth/login -> admin_login（按 IP 计数，阈值比 api_default 更严）
 * 超限返回统一 Envelope + HTTP 429 + code 42901 + Retry-After/X-RateLimit-* 响应头。
 */
class ApiRateLimit
{
    public function handle(Request $request, Closure $next): Response
    {
        $scope = $this->scopeOf($request);
        if ($scope === '') {
            return $next($request);
        }

        $limiter = new RateLimitService();
        if (!$limiter->isEnabled()) {
            return $next($request);
        }

        $result = $limiter->hit($scope, (string) $request->ip(), $this->resolveUserId($request));
        $headers = $limiter->headers($result);
        if (!$result['allowed']) {
            $headers['Retry-After'] = (string) $result['retry_after'];

            return ApiResponse::error(42901, '请求过于频繁', 429, null, $headers);
        }

        $response = $next($request);
        $response->header($headers);

        return $response;
    }

    private function scopeOf(Request $request): string
    {
        $path = trim((string) $request->pathinfo(), '/');
        if ($path === 'api/auth/wechat-login') {
            return 'wechat_login';
        }
        if ($path === 'api/auth/h5/authorize' || $path === 'api/auth/h5/callback') {
            return 'h5_oauth';
        }
        if ($path === 'api/copyright/complaints') {
            return 'copyright_complaint';
        }
        if ($path === 'api/attribution/visits') {
            return 'attribution_visit';
        }
        if ($path === 'api/attribution/bind') {
            return 'attribution_bind';
        }
        if ($path === 'api/withdrawals') {
            return 'withdrawal';
        }
        if ($path === 'adminapi/auth/login') {
            return 'admin_login';
        }
        if (
            $path === 'api/payments/jsapi/prepay'
            || $path === 'api/payments/wechat/h5/prepay'
            || $path === 'api/payments/alipay/wap/prepay'
            || preg_match('#^api/orders/\d+/jsapi$#', $path) === 1
        ) {
            return 'jsapi_prepay';
        }
        if (
            $path === 'api/payments/alipay/query'
            || preg_match('#^api/orders/\d+/(query|status)$#', $path) === 1
        ) {
            return 'order_query';
        }
        if (str_starts_with($path, 'api/')) {
            return 'api_default';
        }

        return '';
    }

    private function resolveUserId(Request $request): int
    {
        $app = app();
        if ($app->has('user_context')) {
            $context = (array) $app->make('user_context');
            if ($context !== []) {
                return (int) ($context['user_id'] ?? 0);
            }
        }
        try {
            $context = UserContext::optional($request);

            return $context !== null ? (int) ($context['user_id'] ?? 0) : 0;
        } catch (\Throwable $e) {
            // 无效/过期 token 由后续 ApiAuth 返回 401；此处按未认证用户（IP）计数
            return 0;
        }
    }
}
