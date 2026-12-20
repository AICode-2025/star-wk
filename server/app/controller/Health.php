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
            'status'  => 'ok',
            'service' => 'star-wk-server',
            'version' => '0.1.0',
        ]);
    }
}
