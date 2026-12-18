<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\DownloadRecordService;
use app\support\ApiResponse;
use app\support\InputValidator;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端下载记录（openapi.yaml，/download-records 2 path / 3 op，JWT 仅本人）。
 */
class DownloadRecord extends BaseController
{
    public function index(Request $request): Response
    {
        $context = UserContext::get();
        [$page, $pageSize] = $this->pagination($request);
        $data = (new DownloadRecordService())->listForUser(
            (int) $context['user_id'],
            $this->viewer($request),
            $request->get('record_type'),
            $request->get('resource_id'),
            $page,
            $pageSize
        );

        return ApiResponse::success($data);
    }

    public function clear(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new DownloadRecordService())->clearForUser((int) $context['user_id']);

        return ApiResponse::success($data);
    }

    public function remove(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new DownloadRecordService())->removeForUser(
            (int) $context['user_id'],
            $this->recordId($request)
        );

        return ApiResponse::success($data);
    }

    private function recordId(Request $request): int
    {
        $raw = $request->param('record_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('record_id', 'record_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('record_id', 'record_id 必须为大于等于 1 的整数');
        }

        return $id;
    }
}
