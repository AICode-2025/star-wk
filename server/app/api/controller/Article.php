<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\ArticleService;
use app\service\ContentVisibilityService;
use app\support\ApiResponse;
use app\support\InputValidator;
use think\Request;
use think\Response;

/**
 * C 端资讯与周报（openapi.yaml，公开只读，仅 published）。
 */
class Article extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $data = (new ArticleService())->publicList(
            ['tag' => $request->get('tag'), 'slug' => $request->get('slug')],
            $page,
            $pageSize,
            $request->get('sort', ''),
            ContentVisibilityService::parseChannelQuery($request->get('channel'))
        );

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $articleId = $this->articleId($request);
        $data = (new ArticleService())->publicDetail(
            $articleId,
            ContentVisibilityService::parseChannelQuery($request->get('channel'))
        );

        return ApiResponse::success($data);
    }

    public function weeklies(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $data = (new ArticleService())->publicWeeklies(
            $page,
            $pageSize,
            $request->get('sort', ''),
            ContentVisibilityService::parseChannelQuery($request->get('channel')),
            $request->get('slug')
        );

        return ApiResponse::success($data);
    }

    public function weeklyShow(Request $request): Response
    {
        $articleId = $this->articleId($request);
        $data = (new ArticleService())->publicWeeklyDetail(
            $articleId,
            ContentVisibilityService::parseChannelQuery($request->get('channel'))
        );

        return ApiResponse::success($data);
    }

    private function articleId(Request $request): int
    {
        $raw = $request->param('article_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('article_id', 'article_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('article_id', 'article_id 必须为大于等于 1 的整数');
        }

        return $id;
    }
}
