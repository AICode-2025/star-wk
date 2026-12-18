<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\PublishService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class PublishTask extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['task_id', 'created_at', 'updated_at'],
            'task_id',
            'desc'
        );
        $filters = [
            'resource_id' => $request->get('resource_id', ''),
            'channel'     => $request->get('channel', ''),
            'platform'    => $request->get('platform', ''),
            'status'      => $request->get('status', ''),
        ];
        $context = AdminContext::get();
        $data = (new PublishService())->listTasks($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function retry(Request $request): Response
    {
        $taskId = $this->intParam($request, 'task_id');
        $this->jsonBody($request);
        $context = AdminContext::get();
        $data = (new PublishService())->retryTask($taskId, $context);

        return ApiResponse::success($data);
    }
}
