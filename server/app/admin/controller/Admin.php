<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\RbacService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Admin extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['admin_id', 'username', 'created_at', 'updated_at'],
            'admin_id',
            'desc'
        );
        $keyword = $request->get('keyword', '');
        $keyword = is_string($keyword) ? trim($keyword) : '';
        $status = $request->get('status', null);
        $status = $status === null || $status === '' ? null : (string) $status;

        $data = (new RbacService())->listAdmins($page, $pageSize, $keyword, $sortField, $sortDir, $status);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new RbacService())->createAdmin(
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $context = AdminContext::get();
        $adminId = $this->intParam($request, 'admin_id');
        $data = (new RbacService())->updateAdmin(
            $adminId,
            $this->jsonBody($request),
            (int) $context['admin']['admin_id']
        );

        return ApiResponse::success($data);
    }
}
