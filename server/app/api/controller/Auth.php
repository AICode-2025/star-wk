<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\H5OauthService;
use app\service\WechatAuthService;
use app\support\ApiResponse;
use app\support\PurchaseGuidance;
use app\support\UserContext;
use think\Request;
use think\Response;

class Auth extends BaseController
{
    public function wechatLogin(Request $request): Response
    {
        $client = PurchaseGuidance::fromRequest($request);
        $data = (new WechatAuthService())->login(
            $this->jsonBody($request),
            $client['platform'],
            $client['os']
        );

        return ApiResponse::success($data);
    }

    public function h5Authorize(Request $request): Response
    {
        $data = (new H5OauthService())->authorize();

        return ApiResponse::success($data);
    }

    public function h5Callback(Request $request): Response
    {
        $client = PurchaseGuidance::fromRequest($request);
        $data = (new H5OauthService())->callback(
            $this->jsonBody($request),
            $client['platform'],
            $client['os']
        );

        return ApiResponse::success($data);
    }

    public function me(Request $request): Response
    {
        $context = UserContext::get();
        $client = PurchaseGuidance::fromRequest($request);
        $data = (new WechatAuthService())->me(
            (int) $context['user_id'],
            $client['platform'],
            $client['os']
        );

        return ApiResponse::success($data);
    }

    public function logout(): Response
    {
        UserContext::get();

        return ApiResponse::success(null);
    }
}
