<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\PublishJobService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端内容手动发布任务接口（contracts/admin.yaml /publish-jobs*）。
 * 权限：按 content_type 条件校验 resource.publish / article.publish（AdminPermission 放行任一后由服务精确校验）。
 */
class PublishJob extends BaseController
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
            'content_type' => $request->get('content_type', ''),
            'action'       => $request->get('action', ''),
            'status'       => $request->get('status', ''),
        ];
        $context = AdminContext::get();
        $data = (new PublishJobService())->listJobs(
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            $context
        );

        return ApiResponse::success($data);
    }

    public function store(Request $request): Response
    {
        $context = AdminContext::get();
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new PublishJobService())->createJob($this->jsonBody($request), $context, $idempotencyKey);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function show(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new PublishJobService())->getJob($jobId, $context);

        return ApiResponse::success($data);
    }

    public function retryFailed(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new PublishJobService())->retryFailed($jobId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
