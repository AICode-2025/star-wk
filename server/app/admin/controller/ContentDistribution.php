<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\content\ContentDistributionService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端内容中台 · 渠道分发记录（contracts/admin.yaml 2.1.0）。
 */
class ContentDistribution extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ContentDistributionService::SORT_FIELDS,
            'created_at',
            'desc'
        );
        $filters = [
            'generation_task_id' => $request->get('generation_task_id', ''),
            'channel'            => $request->get('channel', ''),
            'status'             => $request->get('status', ''),
        ];
        $data = (new ContentDistributionService())->listRecords(
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function dispatch(Request $request): Response
    {
        $data = (new ContentDistributionService())->dispatch($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }

    public function show(Request $request): Response
    {
        $distributionId = $this->intParam($request, 'distribution_id');
        $data = (new ContentDistributionService())->detail($distributionId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function revoke(Request $request): Response
    {
        $distributionId = $this->intParam($request, 'distribution_id');
        $data = (new ContentDistributionService())->revoke($distributionId, AdminContext::get());

        return ApiResponse::success($data);
    }
}
