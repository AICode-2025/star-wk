<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\AttributionService;
use app\support\ApiResponse;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端流量来源归因（openapi.yaml）：
 * - POST /api/attribution/visits：匿名访问上报（公开，IP 限流 429/42901）
 * - POST /api/attribution/bind：登录后绑定 visit_id 并维护首/末触点（JWT）
 */
class Attribution extends BaseController
{
    public function reportVisit(Request $request): Response
    {
        $data = (new AttributionService())->reportVisit(
            $this->jsonBody($request),
            (string) $request->ip(),
            (string) $request->header('referer', '')
        );

        return ApiResponse::success($data);
    }

    public function bind(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new AttributionService())->bindVisit(
            (int) $context['user_id'],
            $this->jsonBody($request)
        );

        return ApiResponse::success($data);
    }
}
