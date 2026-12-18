<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\MembershipPlanService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class MembershipPlan extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            MembershipPlanService::SORT_FIELDS,
            'plan_id',
            'desc'
        );
        $filters = [
            'keyword'    => $request->get('keyword', ''),
            'is_on_sale' => $request->get('is_on_sale', ''),
        ];
        $data = (new MembershipPlanService())->list($filters, $page, $pageSize, $sortField, $sortDir);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $planId = $this->intParam($request, 'plan_id');
        $data = (new MembershipPlanService())->detail($planId);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new MembershipPlanService())->create($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $planId = $this->intParam($request, 'plan_id');
        $context = AdminContext::get();
        $data = (new MembershipPlanService())->update($planId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function delete(Request $request): Response
    {
        $planId = $this->intParam($request, 'plan_id');
        $context = AdminContext::get();
        (new MembershipPlanService())->delete($planId, $context);

        return ApiResponse::success(null);
    }
}
