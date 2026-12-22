<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\content\ContentGenerationService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端内容中台 · AI 生成任务（contracts/admin.yaml 2.1.0）。
 */
class ContentGeneration extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ContentGenerationService::SORT_FIELDS,
            'created_at',
            'desc'
        );
        $filters = [
            'document_id'  => $request->get('document_id', ''),
            'status'       => $request->get('status', ''),
            'audit_status' => $request->get('audit_status', ''),
            'provider'     => $request->get('provider', ''),
            'model'        => $request->get('model', ''),
        ];
        $data = (new ContentGenerationService())->listTasks(
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $data = (new ContentGenerationService())->create($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }

    public function show(Request $request): Response
    {
        $generationId = $this->intParam($request, 'generation_id');
        $data = (new ContentGenerationService())->detail($generationId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function retry(Request $request): Response
    {
        $generationId = $this->intParam($request, 'generation_id');
        $data = (new ContentGenerationService())->retry($generationId, AdminContext::get());

        return ApiResponse::success($data, 'ok', 202);
    }

    public function audit(Request $request): Response
    {
        $generationId = $this->intParam($request, 'generation_id');
        $data = (new ContentGenerationService())->audit(
            $generationId,
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }
}
