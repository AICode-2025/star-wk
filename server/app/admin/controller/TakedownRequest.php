<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\TakedownService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class TakedownRequest extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort($request, TakedownService::SORT_FIELDS, 'request_id', 'desc');
        $filters = [
            'status'       => $request->get('status', ''),
            'resource_id'  => $request->get('resource_id', ''),
            'claim_type'   => $request->get('claim_type', ''),
            'created_from' => $request->get('created_from', ''),
            'created_to'   => $request->get('created_to', ''),
        ];
        $data = (new TakedownService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new TakedownService())->createByAdmin($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function show(Request $request): Response
    {
        $requestId = $this->intParam($request, 'request_id');
        $data = (new TakedownService())->detail($requestId);

        return ApiResponse::success($data);
    }

    public function tempTakedown(Request $request): Response
    {
        $requestId = $this->intParam($request, 'request_id');
        $context = AdminContext::get();
        $data = (new TakedownService())->tempTakedown($requestId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function confirmTakedown(Request $request): Response
    {
        $requestId = $this->intParam($request, 'request_id');
        $context = AdminContext::get();
        $data = (new TakedownService())->confirmTakedown($requestId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function reject(Request $request): Response
    {
        $requestId = $this->intParam($request, 'request_id');
        $context = AdminContext::get();
        $data = (new TakedownService())->reject($requestId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function restore(Request $request): Response
    {
        $requestId = $this->intParam($request, 'request_id');
        $context = AdminContext::get();
        $data = (new TakedownService())->restore($requestId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
