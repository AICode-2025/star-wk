<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\service\BatchPricingService;
use app\service\DownloadService;
use app\service\LinkRedirectService;
use app\service\PublishService;
use app\service\ResourceService;
use app\support\AdminContext;
use app\support\ApiResponse;
use think\Request;
use think\Response;

class Resource extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ['resource_id', 'updated_at', 'created_at', 'price'],
            'resource_id',
            'desc'
        );
        $filters = [
            'keyword'      => $request->get('keyword', ''),
            'type'         => $request->get('type', ''),
            'status'       => $request->get('status', ''),
            'storage_kind' => $request->get('storage_kind', ''),
            'access_mode'  => $request->get('access_mode', ''),
            'source_type'  => $request->get('source_type', ''),
            'category_id'  => $request->get('category_id', ''),
            'tag_id'       => $request->get('tag_id', ''),
            'mp_visible'   => $request->get('mp_visible', ''),
        ];
        $context = AdminContext::get();
        $data = (new ResourceService())->list($filters, $page, $pageSize, $sortField, $sortDir, $context);

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new ResourceService())->get($resourceId, $context);

        return ApiResponse::success($data);
    }

    public function downloadUrl(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new DownloadService())->adminDownloadUrl($resourceId, $request->get('asset_id'), $context);

        return ApiResponse::success($data);
    }

    public function linkRedirectUrl(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new LinkRedirectService())->adminLinkRedirectUrl($resourceId, $context);

        return ApiResponse::success($data);
    }

    public function create(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new ResourceService())->create($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }

    public function update(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new ResourceService())->update($resourceId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function delete(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        (new ResourceService())->delete($resourceId, $context);

        return Response::create('', 'html', 204)->header(['X-Request-Id' => ApiResponse::requestId()]);
    }

    public function publish(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new PublishService())->publish($resourceId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function offline(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new ResourceService())->offline($resourceId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function takedownPending(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new ResourceService())->startTakedown($resourceId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function takedown(Request $request): Response
    {
        $resourceId = $this->intParam($request, 'resource_id');
        $context = AdminContext::get();
        $data = (new ResourceService())->confirmTakedown($resourceId, $this->jsonBody($request), $context);

        return ApiResponse::success($data);
    }

    public function batchPricing(Request $request): Response
    {
        $context = AdminContext::get();
        $data = (new BatchPricingService())->createBatchPricing($this->jsonBody($request), $context);

        return ApiResponse::success($data, 'ok', 201);
    }
}
