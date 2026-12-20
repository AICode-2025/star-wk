<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\RebateService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Rebate extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort($request, RebateService::SORT_FIELDS, 'rebate_id', 'desc');
        $filters = [
            'order_id'            => $request->get('order_id', ''),
            'order_no'            => $request->get('order_no', ''),
            'beneficiary_user_id' => $request->get('beneficiary_user_id', ''),
            'beneficiary_type'    => $request->get('beneficiary_type', ''),
            'direction'           => $request->get('direction', ''),
            'status'              => $request->get('status', ''),
        ];
        $data = (new RebateService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function summary(Request $request): Response
    {
        $filters = [
            'beneficiary_user_id' => $request->get('beneficiary_user_id', ''),
            'beneficiary_type'    => $request->get('beneficiary_type', ''),
            'date_from'           => $request->get('date_from', ''),
            'date_to'             => $request->get('date_to', ''),
        ];
        $data = (new RebateService())->summary($filters);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $rebateId = $this->intParam($request, 'rebate_id');
        $data = (new RebateService())->detail($rebateId);

        return ApiResponse::success($data);
    }
}
