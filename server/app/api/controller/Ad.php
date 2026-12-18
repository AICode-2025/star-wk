<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\AdService;
use app\support\ApiResponse;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端广告位（openapi.yaml）：
 * - GET /api/ads/config：公开只读配置；
 * - POST /api/ads/events：可选 JWT（无效/过期 401 且不落库），事件写 ad_event。
 */
class Ad extends BaseController
{
    public function config(): Response
    {
        $data = (new AdService())->getPublicConfig();

        return ApiResponse::success($data);
    }

    public function reportEvent(Request $request): Response
    {
        $context = UserContext::optional($request);
        $userId = $context !== null ? (int) ($context['user_id'] ?? 0) : 0;
        $data = (new AdService())->reportEvent(
            $this->jsonBody($request),
            $userId,
            (string) $request->ip()
        );

        return ApiResponse::success($data);
    }
}
