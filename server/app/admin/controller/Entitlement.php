<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\EntitlementService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Entitlement extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['entitlement_id', 'granted_at', 'expire_at', 'updated_at'],
            'entitlement_id',
            'desc'
        );
        $filters = [
            'user_id'      => $request->get('user_id', ''),
            'resource_id'  => $request->get('resource_id', ''),
            'source_type'  => $request->get('source_type', ''),
            'source_id'    => $request->get('source_id', ''),
            'status'       => $request->get('status', ''),
            'granted_from' => $request->get('granted_from', ''),
            'granted_to'   => $request->get('granted_to', ''),
            'expire_from'  => $request->get('expire_from', ''),
            'expire_to'    => $request->get('expire_to', ''),
        ];
        $context = AdminContext::get();
        $data = (new EntitlementService())->list($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new EntitlementService())->create($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function revoke(Request $request): Response
    {
        $entitlementId = $this->intParam($request, 'entitlement_id');
        $context = AdminContext::get();
        $data = (new EntitlementService())->revoke($entitlementId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
