<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\content\ContentSliceService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端内容中台 · 切片（contracts/admin.yaml 2.1.0）。
 */
class ContentSlice extends BaseController
{
    public function search(Request $request): Response
    {
        $filters = [
            'keyword'     => $request->get('keyword', ''),
            'vector'      => $request->get('vector', ''),
            'document_id' => $request->get('document_id', ''),
            'top_n'       => $request->get('top_n', ''),
        ];
        $data = (new ContentSliceService())->search($filters, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function triggerChunk(Request $request): Response
    {
        $documentId = $this->intParam($request, 'document_id');
        $data = (new ContentSliceService())->triggerChunk(
            $documentId,
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function toDraft(Request $request): Response
    {
        $data = (new ContentSliceService())->toDraft($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }
}
