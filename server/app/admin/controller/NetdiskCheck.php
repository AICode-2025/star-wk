<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\NetdiskCheckService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端网盘链接失效检测接口（contracts/admin.yaml /netdisk-checks*，权限 link.manage）。
 */
class NetdiskCheck extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['job_id', 'created_at', 'updated_at'],
            'job_id',
            'desc'
        );
        $filters = [
            'status'       => $request->get('status', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];
        $context = AdminContext::get();
        $data = (new NetdiskCheckService())->listTasks($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new NetdiskCheckService())->createTask($this->jsonBody($request), $context, $idempotencyKey);

        return ApiResponse::success($data, '检测任务已创建', 202);
    }

    public function detail(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new NetdiskCheckService())->detail($jobId, $context);

        return ApiResponse::success($data);
    }

    public function results(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['result_id', 'last_checked_at', 'updated_at'],
            'last_checked_at',
            'desc'
        );
        $filters = [
            'status'            => $request->get('status', ''),
            'platform'          => $request->get('platform', ''),
            'handle_status'     => $request->get('handle_status', ''),
            'resource_id'       => $request->get('resource_id', ''),
            'keyword'           => $request->get('keyword', ''),
            'last_checked_from' => $request->get('last_checked_from', ''),
            'last_checked_to'   => $request->get('last_checked_to', ''),
        ];
        $context = AdminContext::get();
        $data = (new NetdiskCheckService())->listResults($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function recheck(Request $request): Response
    {
        $resultId = $this->intParam($request, 'result_id');
        $context = AdminContext::get();
        $data = (new NetdiskCheckService())->recheck($resultId, $context);

        return ApiResponse::success($data);
    }

    public function mark(Request $request): Response
    {
        $resultId = $this->intParam($request, 'result_id');
        $context = AdminContext::get();
        $data = (new NetdiskCheckService())->mark($resultId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
