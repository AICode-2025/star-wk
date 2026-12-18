<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\BijiConvertService;
use app\service\BijiImportService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

/**
 * 管理端得到大脑只读导入（contracts/admin.yaml，均需 integration.manage）。
 * 只读导入素材，不提供写回得到大脑的接口。
 */
class Biji extends BaseController
{
    public function create(Request $request): Response
    {
        $payload = $this->jsonBody($request);
        $idempotencyKey = $request->header('idempotency-key', null);
        if (!is_string($idempotencyKey) || trim($idempotencyKey) === '') {
            $idempotencyKey = null;
        }
        $data = (new BijiImportService())->createImport(
            $payload,
            $idempotencyKey,
            AdminContext::get()
        );

        return ApiResponse::success($data, 'ok', 201);
    }

    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            BijiImportService::JOB_SORT_FIELDS,
            'job_id',
            'desc'
        );
        $filters = [
            'status' => $request->get('status', ''),
            'scope'  => $request->get('scope', ''),
        ];
        $data = (new BijiImportService())->listImports(
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function detail(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $data = (new BijiImportService())->getImport($jobId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function retryFailed(Request $request): Response
    {
        $jobId = $this->intParam($request, 'job_id');
        $data = (new BijiImportService())->retryFailed(
            $jobId,
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function items(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            BijiImportService::ITEM_SORT_FIELDS,
            'knowledge_id',
            'desc'
        );
        $filters = [
            'keyword'           => $request->get('keyword', ''),
            'note_id'           => $request->get('note_id', ''),
            'knowledge_base_id' => $request->get('knowledge_base_id', ''),
            'status'            => $request->get('status', ''),
        ];
        $data = (new BijiImportService())->listItems(
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function itemDetail(Request $request): Response
    {
        $knowledgeId = $this->intParam($request, 'knowledge_id');
        $data = (new BijiImportService())->getItem($knowledgeId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function quota(Request $request): Response
    {
        $data = (new BijiImportService())->getQuota(AdminContext::get());

        return ApiResponse::success($data);
    }

    public function convert(Request $request): Response
    {
        $knowledgeId = $this->intParam($request, 'knowledge_id');
        $data = (new BijiConvertService())->convert($knowledgeId, AdminContext::get());

        return ApiResponse::success($data, 'ok', 201);
    }

    public function convertBatch(Request $request): Response
    {
        $data = (new BijiConvertService())->convertBatch(
            $this->jsonBody($request),
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }
}
