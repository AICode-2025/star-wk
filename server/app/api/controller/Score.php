<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\ScoreService;
use app\support\ApiResponse;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端积分签到（openapi.yaml 2.0.0，/score 3 path / 3 op，JWT 仅本人）。
 */
class Score extends BaseController
{
    public function summary(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new ScoreService())->summary((int) $context['user_id']);

        return ApiResponse::success($data);
    }

    public function sign(Request $request): Response
    {
        $context = UserContext::get();
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new ScoreService())->signIn(
            (int) $context['user_id'],
            $this->jsonBody($request),
            $idempotencyKey
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function records(Request $request): Response
    {
        $context = UserContext::get();
        [$page, $pageSize] = $this->pagination($request);
        $data = (new ScoreService())->listRecords(
            (int) $context['user_id'],
            $request->get('type'),
            $request->get('sort'),
            $page,
            $pageSize
        );

        return ApiResponse::success($data);
    }
}
