<?php
declare(strict_types=1);

namespace app\controller;

use app\support\ApiResponse;
use think\Response;

class Health
{
    public function index(): Response
    {
        return ApiResponse::success([
            'status'      => 'ok',
            'service'     => 'xcwk-server',
            'version'     => '0.1.0',
            'php_version' => PHP_VERSION,
            'environment' => (string) env('APP_ENV', 'local'),
            'timestamp'   => date(DATE_ATOM),
        ]);
    }
}
