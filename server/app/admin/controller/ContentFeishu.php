<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\content\ContentFeishuService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端内容中台 · 飞书适配器空实现（contracts/admin.yaml 2.1.0，G5）。
 */
class ContentFeishu extends BaseController
{
    public function config(Request $request): Response
    {
        $data = (new ContentFeishuService())->config(AdminContext::get());

        return ApiResponse::success($data);
    }
}
