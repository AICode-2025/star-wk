<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\AdminReconcileService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class ReconcileDiff extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            AdminReconcileService::SORT_FIELDS,
            'diff_id',
            'desc'
        );
        $filters = [
            'provider'  => $request->get('provider', ''),
            'biz_date'  => $request->get('biz_date', ''),
            'diff_type' => $request->get('diff_type', ''),
            'status'    => $request->get('status', ''),
            'order_no'  => $request->get('order_no', ''),
        ];
        $data = (new AdminReconcileService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $diffId = $this->intParam($request, 'diff_id');
        $data = (new AdminReconcileService())->detail($diffId);

        return ApiResponse::success($data);
    }

    public function resolve(Request $request): Response
    {
        $diffId = $this->intParam($request, 'diff_id');
        $context = AdminContext::get();
        $data = (new AdminReconcileService())->resolve($diffId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    /**
     * pending 差异重试（重跑当日对账并记录重试；契约端点待补，见待决事项）。
     */
    public function retry(Request $request): Response
    {
        $diffId = $this->intParam($request, 'diff_id');
        $context = AdminContext::get();
        $data = (new \app\service\FinanceReconcileService())->retryDiff($diffId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
