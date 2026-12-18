<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\RbacService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Role extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['role_id', 'name', 'created_at', 'updated_at'],
            'role_id',
            'desc'
        );
        $keyword = $request->get('keyword', '');
        $keyword = is_string($keyword) ? trim($keyword) : '';

        $data = (new RbacService())->listRoles($page, $pageSize, $keyword, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new RbacService())->createRole(
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $context = AdminContext::get();
        $roleId = $this->intParam($request, 'role_id');
        $data = (new RbacService())->updateRole(
            $roleId,
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data);
    }
}
