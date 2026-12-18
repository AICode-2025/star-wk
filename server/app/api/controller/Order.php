<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\OrderService;
use app\support\ApiResponse;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\UserContext;
use think\Request;
use think\Response;

class Order extends BaseController
{
    public function create(Request $request): Response
    {
        $context = UserContext::get();
        $client = PurchaseGuidance::fromRequest($request);
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new OrderService())->create(
            (int) $context['user_id'],
            $this->jsonBody($request),
            $client['platform'],
            $client['os'],
            $idempotencyKey
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function index(Request $request): Response
    {
        $context = UserContext::get();
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'status'   => $request->get('status', ''),
            'biz_type' => $request->get('biz_type', ''),
        ];
        $data = (new OrderService())->listMine(
            (int) $context['user_id'],
            $filters,
            $page,
            $pageSize
        );

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $context = UserContext::get();
        $orderId = $this->orderId($request);
        $data = (new OrderService())->detailForUser((int) $context['user_id'], $orderId);

        return ApiResponse::success($data);
    }

    public function status(Request $request): Response
    {
        $context = UserContext::get();
        $orderId = $this->orderId($request);
        $data = (new OrderService())->statusForUser((int) $context['user_id'], $orderId);

        return ApiResponse::success($data);
    }

    /**
     * POST /api/orders/{order_id}/query（契约 queryOrder）：可选请求体 scene 指定微信场景，复用主动查单服务。
     */
    public function query(Request $request): Response
    {
        $context = UserContext::get();
        $orderId = $this->orderId($request);
        $body = [];
        if (trim((string) $request->getInput()) !== '') {
            $body = $this->jsonBody($request);
        }
        $scene = InputValidator::optionalEnum(
            'scene',
            $body['scene'] ?? null,
            OrderService::WECHAT_QUERY_SCENES,
            'mp_weixin_jsapi'
        );
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new OrderService())->queryForUser(
            (int) $context['user_id'],
            $orderId,
            'wechat',
            (string) $scene,
            $idempotencyKey
        );

        return ApiResponse::success($data);
    }
}
