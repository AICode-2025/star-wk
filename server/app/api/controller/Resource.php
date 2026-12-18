<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\ContentVisibilityService;
use app\service\DownloadService;
use app\service\LinkRedirectService;
use app\service\PublicResourceService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Resource extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'category_id' => $request->get('category_id'),
            'tag_id'      => $request->get('tag_id'),
            'type'        => $request->get('type'),
            'channel'     => ContentVisibilityService::parseChannelQuery($request->get('channel')),
            'slug'        => $request->get('slug'),
        ];
        $data = (new PublicResourceService())->list(
            $filters,
            $page,
            $pageSize,
            $this->resourceSort($request),
            $this->viewer($request)
        );

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $resourceId = $this->resourceId($request);
        $viewer = $this->viewer($request);
        $viewer['query_channel'] = ContentVisibilityService::parseChannelQuery($request->get('channel'));
        $data = (new PublicResourceService())->detail($resourceId, $viewer);

        return ApiResponse::success($data);
    }

    public function downloadUrl(Request $request): Response
    {
        $resourceId = $this->resourceId($request);
        $viewer = $this->viewer($request);
        $viewer['visit_id'] = $this->optionalVisitId($request);
        $data = (new DownloadService())->publicDownloadUrl($resourceId, $viewer);

        return ApiResponse::success($data);
    }

    public function linkUrl(Request $request): Response
    {
        $resourceId = $this->resourceId($request);
        $viewer = $this->viewer($request);
        $viewer['visit_id'] = $this->optionalVisitId($request);
        $data = (new LinkRedirectService())->publicLinkUrl($resourceId, $viewer);

        return ApiResponse::success($data);
    }

    /**
     * download-url/link-url 契约未声明 visit_id 入参；兼容读取可选 query visit_id，
     * 格式非法（非 16-32 位 [A-Za-z0-9_-]）时归一化为空串，不阻断签发（写入 download_record.visit_id）。
     */
    private function optionalVisitId(Request $request): string
    {
        $raw = $request->get('visit_id', null);
        if (!is_string($raw)) {
            return '';
        }
        $raw = trim($raw);
        if ($raw === '' || preg_match('/^[A-Za-z0-9_-]{16,32}$/', $raw) !== 1) {
            return '';
        }

        return $raw;
    }
}
