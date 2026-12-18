<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\FavoriteService;
use app\support\ApiResponse;
use app\support\InputValidator;
use app\support\UserContext;
use think\Request;
use think\Response;

/**
 * C 端收藏（openapi.yaml，/favorites 2 path / 4 op，JWT 仅本人）。
 */
class Favorite extends BaseController
{
    public function index(Request $request): Response
    {
        $context = UserContext::get();
        [$page, $pageSize] = $this->pagination($request);
        $data = (new FavoriteService())->listForUser(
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
        $data = (new FavoriteService())->addForUser(
            (int) $context['user_id'],
            $this->viewer($request),
            $this->jsonBody($request)
        );

        return ApiResponse::success($data);
    }

    public function clear(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new FavoriteService())->clearForUser((int) $context['user_id']);

        return ApiResponse::success($data);
    }

    public function remove(Request $request): Response
    {
        $context = UserContext::get();
        $data = (new FavoriteService())->removeForUser(
            (int) $context['user_id'],
            $this->favoriteId($request)
        );

        return ApiResponse::success($data);
    }

    private function favoriteId(Request $request): int
    {
        $raw = $request->param('favorite_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('favorite_id', 'favorite_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('favorite_id', 'favorite_id 必须为大于等于 1 的整数');
        }

        return $id;
    }
}
