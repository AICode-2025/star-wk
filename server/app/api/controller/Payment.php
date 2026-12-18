<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\OrderService;
use app\service\PaymentService;
use app\support\ApiResponse;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\UserContext;
use think\facade\Log;
use think\Request;
use think\Response;

class Payment extends BaseController
{
    /**
     * POST /api/payments/jsapi/prepay（契约路径）
     */
    public function prepay(Request $request): Response
    {
        $context = UserContext::get();
        $client = PurchaseGuidance::fromRequest($request);
        $body = $this->jsonBody($request);
        if (!array_key_exists('order_id', $body) || $body['order_id'] === null || $body['order_id'] === '') {
            InputValidator::failField('order_id', 'order_id 必填');
        }
        $orderId = InputValidator::intValue('order_id', $body['order_id'], 1);
        $data = (new PaymentService())->jsapiPrepay(
            (int) $context['user_id'],
            $orderId,
            $client['platform'],
            $client['os']
        );

        return ApiResponse::success($data);
    }

    /**
     * POST /api/payments/wechat/h5/prepay（contract wechatH5Prepay）
     */
    public function wechatH5Prepay(Request $request): Response
    {
        $context = UserContext::get();
        $client = PurchaseGuidance::fromRequest($request);
        $body = $this->jsonBody($request);
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new PaymentService())->wechatH5Prepay(
            (int) $context['user_id'],
            $body,
            $client['platform'],
            $client['os'],
            $idempotencyKey,
            (string) $request->ip()
        );

        return ApiResponse::success($data);
    }

    /**
     * POST /api/payments/alipay/wap/prepay（contract alipayWapPrepay）
     */
    public function alipayWapPrepay(Request $request): Response
    {
        $context = UserContext::get();
        $client = PurchaseGuidance::fromRequest($request);
        $body = $this->jsonBody($request);
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new PaymentService())->alipayWapPrepay(
            (int) $context['user_id'],
            $body,
            $client['platform'],
            $client['os'],
            $idempotencyKey
        );

        return ApiResponse::success($data);
    }

    /**
     * POST /api/payments/wechat/notify（微信支付 v3 外部回调协议，非统一 Envelope）
     */
    public function wechatNotify(Request $request): Response
    {
        $headers = $request->header();
        if (!is_array($headers)) {
            $headers = [];
        }
        $rawBody = (string) $request->getInput();
        try {
            $result = (new PaymentService())->handleWechatNotify($headers, $rawBody);
        } catch (\Throwable $e) {
            Log::error('wechat notify controller error class=' . get_class($e));
            $result = [
                'http_status' => 500,
                'body'        => ['code' => 'FAIL', 'message' => '系统异常'],
            ];
        }

        return Response::create($result['body'], 'json', (int) $result['http_status']);
    }

    /**
     * POST /api/payments/alipay/notify（支付宝异步通知外部协议，application/x-www-form-urlencoded，纯文本 success/fail）
     */
    public function alipayNotify(Request $request): Response
    {
        $params = $request->post();
        if (!is_array($params) || $params === []) {
            $params = [];
            parse_str((string) $request->getInput(), $params);
        }
        try {
            $result = (new PaymentService())->handleAlipayNotify($params);
        } catch (\Throwable $e) {
            Log::error('alipay notify controller error class=' . get_class($e));
            $result = ['http_status' => 500, 'body' => 'fail'];
        }

        return Response::create((string) $result['body'], 'html', (int) $result['http_status'])
            ->header(['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /**
     * POST /api/payments/alipay/query（contract alipayQuery，仅本人订单）
     */
    public function alipayQuery(Request $request): Response
    {
        $context = UserContext::get();
        $body = $this->jsonBody($request);
        if (!array_key_exists('order_id', $body) || $body['order_id'] === null || $body['order_id'] === '') {
            InputValidator::failField('order_id', 'order_id 必填');
        }
        $orderId = InputValidator::intValue('order_id', $body['order_id'], 1);
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new OrderService())->alipayQueryForUser(
            (int) $context['user_id'],
            $orderId,
            $idempotencyKey
        );

        return ApiResponse::success($data);
    }
}
