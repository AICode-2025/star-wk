<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\AdminOrderService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Order extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            AdminOrderService::SORT_FIELDS,
            'order_id',
            'desc'
        );
        $filters = [
            'order_no'     => $request->get('order_no', ''),
            'user_id'      => $request->get('user_id', ''),
            'biz_type'     => $request->get('biz_type', ''),
            'status'       => $request->get('status', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];
        $data = (new AdminOrderService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $orderId = $this->intParam($request, 'order_id');
        $data = (new AdminOrderService())->detail($orderId);

        return ApiResponse::success($data);
    }

    public function close(Request $request): Response
    {
        $orderId = $this->intParam($request, 'order_id');
        $context = AdminContext::get();
        $data = (new AdminOrderService())->close($orderId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function refundApply(Request $request): Response
    {
        $orderId = $this->intParam($request, 'order_id');
        $context = AdminContext::get();
        $data = (new AdminOrderService())->refundApply($orderId, $this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function refundComplete(Request $request): Response
    {
        $refundId = $this->intParam($request, 'refund_id');
        $context = AdminContext::get();
        $data = (new AdminOrderService())->refundComplete($refundId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
