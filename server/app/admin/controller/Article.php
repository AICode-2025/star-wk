<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\ArticleService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端资讯文章与周报（contracts/admin.yaml）。
 */
class Article extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ArticleService::SORT_FIELDS,
            'updated_at',
            'desc'
        );
        $filters = [
            'keyword'     => $request->get('keyword', ''),
            'type'        => $request->get('type', ''),
            'status'      => $request->get('status', ''),
            'source_type' => $request->get('source_type', ''),
            'tag'         => $request->get('tag', ''),
            'category_id' => $request->get('category_id', ''),
            'mp_visible'  => $request->get('mp_visible', ''),
        ];
        $data = (new ArticleService())->adminList($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function weeklies(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ArticleService::WEEKLY_SORT_FIELDS,
            'issue_no',
            'desc'
        );
        $filters = [
            'keyword'     => $request->get('keyword', ''),
            'status'      => $request->get('status', ''),
            'period_from' => $request->get('period_from'),
            'period_to'   => $request->get('period_to'),
            'mp_visible'  => $request->get('mp_visible', ''),
        ];
        $data = (new ArticleService())->adminWeeklies($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $articleId = $this->intParam($request, 'article_id');
        $data = (new ArticleService())->adminDetail($articleId);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $data = (new ArticleService())->create($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }

    public function preview(Request $request): Response
    {
        $data = (new ArticleService())->preview($this->jsonBody($request));

        return ApiResponse::success($data);
    }

    public function update(Request $request): Response
    {
        $articleId = $this->intParam($request, 'article_id');
        $data = (new ArticleService())->update(
            $articleId,
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function publish(Request $request): Response
    {
        $articleId = $this->intParam($request, 'article_id');
        $data = (new ArticleService())->publish($articleId, AdminContext::get(), $this->jsonBody($request));

        return ApiResponse::success($data);
    }

    public function offline(Request $request): Response
    {
        $articleId = $this->intParam($request, 'article_id');
        $data = (new ArticleService())->offline($articleId, AdminContext::get());

        return ApiResponse::success($data);
    }
}
