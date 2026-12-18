<?php
declare(strict_types=1);

namespace app\api\controller;

use app\service\CategoryService;
use app\support\ApiResponse;
use think\Response;

class Category extends BaseController
{
    public function tree(): Response
    {
        $data = (new CategoryService())->publicTree();

        return ApiResponse::success($data);
    }
}
