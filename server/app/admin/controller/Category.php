<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\CategoryService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Category extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'parent_id' => $request->get('parent_id', ''),
        ];
        $data = (new CategoryService())->list($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }

    public function tree(): Response
    {
        $data = (new CategoryService())->tree();

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new CategoryService())->create(
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $categoryId = $this->intParam($request, 'category_id');
        $context = AdminContext::get();
        $data = (new CategoryService())->update(
            $categoryId,
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data);
    }

    public function delete(Request $request): Response
    {
        $categoryId = $this->intParam($request, 'category_id');
        $context = AdminContext::get();
        (new CategoryService())->delete($categoryId, (int) $context['admin']['admin_id']);

        return Response::create('', 'html', 204)->header(['X-Request-Id' => ApiResponse::requestId()]);
    }
}
