<?php
declare(strict_types=1);

namespace app\api\controller;

use app\exception\BusinessException;
use app\service\TakedownService;
use app\support\ApiResponse;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端版权/侵权投诉公开入口（契约 openapi.yaml POST /copyright/complaints）。
 * 匿名可提交；携带有效 JWT 时记录 user_id，无效/过期 token 不阻塞公开入口。
 */
class Copyright extends BaseController
{
    public function create(Request $request): Response
    {
        $userId = 0;
        $header = trim((string) $request->header('authorization', ''));
        if ($header !== '') {
            try {
                $context = UserContext::optional($request);
                $userId = (int) ($context['user_id'] ?? 0);
            } catch (BusinessException $e) {
                $userId = 0;
            }
        }
        $data = (new TakedownService())->createFromPublic(
            $this->jsonBody($request),
            $userId,
            (string) $request->ip()
        );

        return ApiResponse::success($data, 'ok', 201);
    }
}
