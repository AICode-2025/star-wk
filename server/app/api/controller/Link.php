<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\LinkRedirectService;
use app\support\ApiResponse;
use app\support\PurchaseGuidance;
use think\Request;
use think\Response;

class Link extends BaseController
{
    /**
     * GET /api/link/{resource_id}?sig=&exp=
     * 校验签名/过期/资源可见/外链可用后 302 跳转到真实外链；
     * 响应体为空，不返回真实 URL 文本，不写访问日志。
     */
    public function follow(Request $request): Response
    {
        $resourceId = $this->resourceId($request);
        $client = PurchaseGuidance::fromRequest($request);
        $viewer = [
            'platform' => $client['platform'],
            'channel'  => self::PLATFORM_CHANNEL[$client['platform']],
            'os'       => $client['os'],
            'purchase' => $client['purchase'],
            'user_id'  => null,
        ];
        $target = (new LinkRedirectService())->follow(
            $resourceId,
            $request->get('sig', ''),
            $request->get('exp', ''),
            $viewer
        );

        return Response::create('', 'html', 302)->header([
            'Location'        => $target,
            'Cache-Control'   => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Request-Id'    => ApiResponse::requestId(),
        ]);
    }
}
