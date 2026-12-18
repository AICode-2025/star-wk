<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\ViewHistoryService;
use app\support\ApiResponse;
use app\support\InputValidator;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端浏览历史（openapi.yaml，/view-histories 2 path / 4 op，JWT 仅本人）。
 */
class ViewHistory extends BaseController
{
    public function index(Request $request): Response
    {
        $context = UserContext::get();
        [$page, $pageSize] = $this->pagination($request);
        $data = (new ViewHistoryService())->listForUser(
            (int) $context['user_id'],
            $this->viewer($request),
            $request->get('content_type'),
            $page,
            $pageSize
        );

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new ViewHistoryService())->recordForUser(
            (int) $context['user_id'],
            $this->viewer($request),
            $this->jsonBody($request)
        );

        return ApiResponse::success($data);
    }

    public function clear(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new ViewHistoryService())->clearForUser((int) $context['user_id']);

        return ApiResponse::success($data);
    }

    public function remove(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new ViewHistoryService())->removeForUser(
            (int) $context['user_id'],
            $this->historyId($request)
        );

        return ApiResponse::success($data);
    }

    private function historyId(Request $request): int
    {
        $raw = $request->param('history_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('history_id', 'history_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('history_id', 'history_id 必须为大于等于 1 的整数');
        }

        return $id;
    }
}
