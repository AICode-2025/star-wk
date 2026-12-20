<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\ReconcileTaskService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端日对账任务（contracts/admin.yaml，/reconcile-tasks；权限 reconcile.manage）。
 */
class ReconcileTask extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ReconcileTaskService::SORT_FIELDS,
            'task_id',
            'desc'
        );
        $filters = [
            'provider' => $request->get('provider', ''),
            'biz_date' => $request->get('biz_date', ''),
            'status'   => $request->get('status', ''),
        ];
        $data = (new ReconcileTaskService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $taskId = $this->intParam($request, 'task_id');
        $data = (new ReconcileTaskService())->detail($taskId);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $data = (new ReconcileTaskService())->create($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }
}
