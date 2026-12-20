<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\DownloadRecordService;
use app\service\FavoriteService;
use app\service\ViewHistoryService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端用户行为只读查询（contracts/admin.yaml，UserBehavior tag；权限沿用 report.view）。
 * - GET /adminapi/favorites
 * - GET /adminapi/view-histories
 * - GET /adminapi/download-records
 */
class UserBehavior extends BaseController
{
    public function favorites(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'user_id'      => $request->get('user_id', ''),
            'content_type' => $request->get('content_type', ''),
            'content_id'   => $request->get('content_id', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];
        $data = (new FavoriteService())->adminList($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }

    public function viewHistories(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'user_id'      => $request->get('user_id', ''),
            'content_type' => $request->get('content_type', ''),
            'content_id'   => $request->get('content_id', ''),
            'viewed_from'  => $request->get('viewed_from', ''),
            'viewed_to'    => $request->get('viewed_to', ''),
        ];
        $data = (new ViewHistoryService())->adminList($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }

    public function downloadRecords(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'user_id'      => $request->get('user_id', ''),
            'resource_id'  => $request->get('resource_id', ''),
            'record_type'  => $request->get('record_type', ''),
            'channel'      => $request->get('channel', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];
        $data = (new DownloadRecordService())->adminList($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }
}
