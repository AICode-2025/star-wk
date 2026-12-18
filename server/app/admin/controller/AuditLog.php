<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\AuditService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class AuditLog extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['created_at', 'log_id'],
            'created_at',
            'desc'
        );
        $filters = [
            'actor_id'     => $request->get('actor_id', ''),
            'action'       => $request->get('action', ''),
            'object_type'  => $request->get('object_type', ''),
            'object_id'    => $request->get('object_id', ''),
            'request_id'   => $request->get('request_id', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];

        $data = (new AuditService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }
}
