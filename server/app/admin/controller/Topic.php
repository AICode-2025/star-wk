<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\TopicService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端专题合集（contracts/admin.yaml）。
 * 权限：topic.view / topic.edit / topic.publish（AdminPermission 路由映射）。
 */
class Topic extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            TopicService::SORT_FIELDS,
            'sort',
            'desc'
        );
        $filters = [
            'keyword'    => $request->get('keyword', ''),
            'kind'       => $request->get('kind', ''),
            'status'     => $request->get('status', ''),
            'mp_visible' => $request->get('mp_visible', ''),
        ];
        $data = (new TopicService())->adminList($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $topicId = $this->intParam($request, 'topic_id');
        $data = (new TopicService())->adminDetail($topicId);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $data = (new TopicService())->create($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data);
    }

    public function update(Request $request): Response
    {
        $topicId = $this->intParam($request, 'topic_id');
        $data = (new TopicService())->update(
            $topicId,
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function replaceItems(Request $request): Response
    {
        $topicId = $this->intParam($request, 'topic_id');
        $data = (new TopicService())->replaceItems(
            $topicId,
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function publish(Request $request): Response
    {
        $topicId = $this->intParam($request, 'topic_id');
        $data = (new TopicService())->publish(
            $topicId,
            AdminContext::get(),
            $this->jsonBody($request)
        );

        return ApiResponse::success($data);
    }

    public function offline(Request $request): Response
    {
        $topicId = $this->intParam($request, 'topic_id');
        $data = (new TopicService())->offline(
            $topicId,
            AdminContext::get(),
            $this->jsonBody($request)
        );

        return ApiResponse::success($data);
    }
}
