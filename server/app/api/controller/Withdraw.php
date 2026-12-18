<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\WithdrawService;
use app\support\ApiResponse;
use app\support\UserContext;
use think\Request;
use think\Response;

class Withdraw extends BaseController
{
    public function create(Request $request): Response
    {
        $context = UserContext::get();
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new WithdrawService())->apply(
            (int) $context['user_id'],
            $this->jsonBody($request),
            $idempotencyKey
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function index(Request $request): Response
    {
        $context = UserContext::get();
        [$page, $pageSize] = $this->pagination($request);
        $filters = ['status' => $request->get('status', '')];
        $data = (new WithdrawService())->listMine((int) $context['user_id'], $filters, $page, $pageSize);

        return ApiResponse::success($data);
    }
}
