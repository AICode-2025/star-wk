<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\UploadService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Upload extends BaseController
{
    public function signature(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new UploadService())->signature($this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function local(Request $request): Response
    {
        $context = AdminContext::get();
        $storageKey = $request->get('storage_key', '');
        $content = (string) $request->getInput();
        $data = (new UploadService())->localUpload($storageKey, $content, $context);

        return ApiResponse::success($data);
    }

    public function callback(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new UploadService())->callback($this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }
}
