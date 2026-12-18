<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\DownloadService;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Download extends BaseController
{
    public function local(Request $request): Response
    {
        $token = $request->get('token', '');
        if (!is_string($token)) {
            $token = '';
        }
        $result = (new DownloadService())->localDownload($token);

        return Response::create($result['content'], 'html', 200)->header([
            'Content-Type'        => 'application/octet-stream',
            'Content-Length'      => (string) $result['size'],
            'Cache-Control'       => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Request-Id'        => ApiResponse::requestId(),
        ]);
    }
}
