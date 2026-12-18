<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\PaymentConfigService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class PaymentConfig extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        $filters = [
            'provider' => $request->get('provider', ''),
            'scene'    => $request->get('scene', ''),
        ];
        $data = (new PaymentConfigService())->list($filters, $page, $pageSize);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $configId = $this->intParam($request, 'config_id');
        $data = (new PaymentConfigService())->detail($configId);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new PaymentConfigService())->create($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $configId = $this->intParam($request, 'config_id');
        $context = AdminContext::get();
        $data = (new PaymentConfigService())->update($configId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function test(Request $request): Response
    {
        $configId = $this->intParam($request, 'config_id');
        $context = AdminContext::get();
        $data = (new PaymentConfigService())->test($configId, $context);

        return ApiResponse::success($data);
    }
}
