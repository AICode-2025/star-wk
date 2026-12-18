<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

class RequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = 'req_' . date('Ymd') . '_' . bin2hex(random_bytes(8));
        app()->instance('request_id', $requestId);

        $response = $next($request);
        $response->header(['X-Request-Id' => $requestId]);

        return $response;
    }
}
