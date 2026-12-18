<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\LinkCheckService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class LinkCheck extends BaseController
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
        $data = (new LinkCheckService())->list($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new LinkCheckService())->create($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function detail(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new LinkCheckService())->detail($jobId, $context);

        return ApiResponse::success($data);
    }

    public function retryFailed(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $context = AdminContext::get();
        $data = (new LinkCheckService())->retryFailed($jobId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
