<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\exception\BusinessException;
use app\service\content\ContentDocumentService;
use app\support\AdminContext;
use app\support\ApiResponse;
use app\support\InputValidator;
use think\Request;
use think\Response;

/**
 * 管理端内容中台 · 内容文档（contracts/admin.yaml 2.1.0）。
 */
class ContentDocument extends BaseController
{
    public function index(Request $request): Response
    {
        [$page, $pageSize] = $this->pagination($request);
        [$sortField, $sortDir] = $this->sort(
            $request,
            ContentDocumentService::SORT_FIELDS,
            'updated_at',
            'desc'
        );
        $filters = [
            'source_type' => $request->get('source_type', ''),
            'status'      => $request->get('status', ''),
            'keyword'     => $request->get('keyword', ''),
        ];
        $data = (new ContentDocumentService())->listDocuments(
            $filters,
            $page,
            $pageSize,
            $sortField,
            $sortDir,
            AdminContext::get()
        );

        return ApiResponse::success($data);
    }

    public function show(Request $request): Response
    {
        $documentId = $this->intParam($request, 'document_id');
        $data = (new ContentDocumentService())->detail($documentId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function archive(Request $request): Response
    {
        $documentId = $this->intParam($request, 'document_id');
        $data = (new ContentDocumentService())->archive($documentId, AdminContext::get());

        return ApiResponse::success($data);
    }

    public function importBiji(Request $request): Response
    {
        $data = (new ContentDocumentService())->importBiji($this->jsonBody($request), AdminContext::get());

        return ApiResponse::success($data, 'ok', 202);
    }

    public function upload(Request $request): Response
    {
        $context = AdminContext::get();
        $file = $request->file('file');
        if (is_array($file)) {
            $file = reset($file);
        }
        if (is_object($file)) {
            $path = method_exists($file, 'getRealPath') ? $file->getRealPath() : '';
            if (!is_string($path) || $path === '') {
                $path = method_exists($file, 'getPathname') ? $file->getPathname() : '';
            }
            $content = is_string($path) && $path !== '' ? file_get_contents($path) : false;
            if ($content === false) {
                throw new BusinessException(422, 40001, '文件读取失败', [
                    'fields' => ['file' => ['文件读取失败']],
                ]);
            }
            $filename = '';
            if (method_exists($file, 'getOriginalName')) {
                $filename = (string) $file->getOriginalName();
            } elseif (method_exists($file, 'getInfo')) {
                $info = $file->getInfo();
                $filename = is_array($info) ? (string) ($info['name'] ?? '') : '';
            }
            $titleRaw = $request->post('title', '');
            $mediaTypeRaw = $request->post('media_type', '');
            $data = (new ContentDocumentService())->uploadMultipart(
                $content,
                $filename,
                is_string($titleRaw) ? $titleRaw : null,
                is_string($mediaTypeRaw) ? $mediaTypeRaw : null,
                $context
            );

            return ApiResponse::success($data, 'ok', 201);
        }

        $contentType = strtolower((string) $request->header('content-type', ''));
        if (str_contains($contentType, 'multipart/form-data')) {
            InputValidator::failField('file', 'file 必填');
        }
        $body = $this->jsonBody($request);
        $storageKey = $body['storage_key'] ?? '';
        if (!is_string($storageKey) || trim($storageKey) === '') {
            InputValidator::failField('storage_key', 'storage_key 必填');
        }
        $title = isset($body['title']) && is_string($body['title']) ? $body['title'] : null;
        $data = (new ContentDocumentService())->uploadStorageKey($storageKey, $title, $context);

        return ApiResponse::success($data, 'ok', 201);
    }
}
