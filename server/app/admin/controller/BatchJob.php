<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\BatchPricingService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class BatchJob extends BaseController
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
            'job_type' => $request->get('job_type', ''),
            'status'   => $request->get('status', ''),
        ];
        $context = AdminContext::get();
        $data = (new BatchPricingService())->listJobs($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new BatchPricingService())->getJob($jobId, $context);

        return ApiResponse::success($data);
    }

    public function retryFailed(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new BatchPricingService())->retryFailed($jobId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
