<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\ArticleTagService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端资讯标签词典（contracts/admin.yaml）。
 */
class ArticleTag extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'keyword' => $request->get('keyword', ''),
            'status'  => $request->get('status', ''),
        ];
        $data = (new ArticleTagService())->list($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new ArticleTagService())->create(
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $tagId = $this->intParam($request, 'tag_id');
        $context = AdminContext::get();
        $data = (new ArticleTagService())->update(
            $tagId,
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data);
    }
}
