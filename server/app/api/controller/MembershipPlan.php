<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\MembershipPlanService;
use app\support\ApiResponse;
use app\support\PurchaseGuidance;
use think\Request;
use think\Response;

class MembershipPlan extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $client = PurchaseGuidance::fromRequest($request);
        $data = (new MembershipPlanService())->listOnSale($page, $pageSize);
        $data['purchase'] = $client['purchase'];

        return ApiResponse::success($data);
    }
}
