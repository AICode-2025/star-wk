<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\support\ApiResponse;
use think\Response;

class Ping
{
    public function index(): Response
    {
        return ApiResponse::success([
            'module'      => 'admin',
            'placeholder' => true,
        ]);
    }
}
