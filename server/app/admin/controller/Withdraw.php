<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\WithdrawService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Withdraw extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort($request, WithdrawService::SORT_FIELDS, 'withdraw_id', 'desc');
        $filters = [
            'status'      => $request->get('status', ''),
            'user_id'     => $request->get('user_id', ''),
            'withdraw_no' => $request->get('withdraw_no', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'  => $request->get('created_to', ''),
        ];
        $data = (new WithdrawService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $withdrawId = $this->intParam($request, 'withdraw_id');
        $data = (new WithdrawService())->detail($withdrawId);

        return ApiResponse::success($data);
    }

    public function approve(Request $request): Response
    {
        $withdrawId = $this->intParam($request, 'withdraw_id');
        $context = AdminContext::get();
        $data = (new WithdrawService())->approve($withdrawId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function reject(Request $request): Response
    {
        $withdrawId = $this->intParam($request, 'withdraw_id');
        $context = AdminContext::get();
        $data = (new WithdrawService())->reject($withdrawId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function pay(Request $request): Response
    {
        $withdrawId = $this->intParam($request, 'withdraw_id');
        $context = AdminContext::get();
        $data = (new WithdrawService())->pay($withdrawId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
