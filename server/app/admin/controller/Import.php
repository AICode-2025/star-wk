<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\ImportService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端资源导入接口（contracts/admin.yaml /imports*）。
 * 权限：resource.import（由 AdminPermission 中间件与本控制器服务共同校验）。
 */
class Import extends BaseController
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
            'format'       => $request->get('format', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];
        $context = AdminContext::get();
        $data = (new ImportService())->listImportJobs($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        // 读取 Idempotency-Key 请求头（24h 幂等；同 key 不同请求体 409/40901）
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new ImportService())->createImportJob($this->jsonBody($request), $context, $idempotencyKey);

        return ApiResponse::success($data, '导入任务已创建', 201);
    }

    public function show(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new ImportService())->getImportJob($jobId, $context);

        return ApiResponse::success($data);
    }

    public function items(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['item_id', 'created_at', 'updated_at'],
            'item_id',
            'asc'
        );
        $filters = [
            'status'  => $request->get('status', ''),
            'keyword' => $request->get('keyword', ''),
        ];
        $context = AdminContext::get();
        $data = (new ImportService())->listImportItems(
            $jobId,
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            $context
        );

        return ApiResponse::success($data);
    }

    public function retryFailed(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new ImportService())->retryFailed($jobId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function cancel(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new ImportService())->cancelImportJob($jobId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function backlog(Request $request): Response
    {
        $data = (new ImportService())->getBacklog();

        return ApiResponse::success($data);
    }
}
