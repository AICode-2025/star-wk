<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\ArticleCategoryService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端资讯分类/栏目（contracts/admin.yaml）。
 */
class ArticleCategory extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'keyword' => $request->get('keyword', ''),
            'status'  => $request->get('status', ''),
        ];
        $data = (new ArticleCategoryService())->list($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new ArticleCategoryService())->create(
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $categoryId = $this->intParam($request, 'category_id');
        $context = AdminContext::get();
        $data = (new ArticleCategoryService())->update(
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
        (new ArticleCategoryService())->delete($categoryId, (int) $context['admin']['admin_id']);

        return Response::create('', 'html', 204)->header(['X-Request-Id' => ApiResponse::requestId()]);
    }
}
