<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\TagService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Tag extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['tag_id', 'name', 'created_at'],
            'tag_id',
            'desc'
        );
        $filters = [
            'keyword' => $request->get('keyword', ''),
        ];
        $data = (new TagService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new TagService())->create(
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $tagId = $this->intParam($request, 'tag_id');
        $context = AdminContext::get();
        $data = (new TagService())->update(
            $tagId,
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data);
    }

    public function delete(Request $request): Response
    {
        $tagId = $this->intParam($request, 'tag_id');
        $context = AdminContext::get();
        (new TagService())->delete($tagId, (int) $context['admin']['admin_id']);

        return Response::create('', 'html', 204)->header(['X-Request-Id' => ApiResponse::requestId()]);
    }
}
