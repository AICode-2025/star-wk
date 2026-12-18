<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\exception\BusinessException;
use think\Request;

abstract class BaseController
{
    protected function jsonBody(Request $request): array
    {
        $raw = (string) $request->getInput();
        $contentType = strtolower((string) $request->header('content-type', ''));

        if (trim($raw) === '') {
            $post = $request->post();

            return is_array($post) ? $post : [];
        }

        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            if (str_contains($contentType, 'json')) {
                throw new BusinessException(400, 40001, '请求体 JSON 解析失败');
            }
            $post = $request->post();

            return is_array($post) ? $post : [];
        }
        if (is_array($decoded)) {
            return $decoded;
        }

        throw new BusinessException(400, 40001, '请求体必须为 JSON 对象');
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function pagination(Request $request): array
    {
        $pageRaw = $request->get('page', 1);
        $sizeRaw = $request->get('page_size', 20);
        if (!is_numeric($pageRaw) || (int) $pageRaw < 1) {
            throw new BusinessException(422, 40001, 'page 必须为大于等于 1 的整数');
        }
        if (!is_numeric($sizeRaw) || (int) $sizeRaw < 1 || (int) $sizeRaw > 100) {
            throw new BusinessException(422, 40001, 'page_size 范围为 1-100');
        }

        return [(int) $pageRaw, (int) $sizeRaw];
    }

    /**
     * @param string[] $whitelist
     * @return array{0: string, 1: string}
     */
    protected function sort(Request $request, array $whitelist, string $defaultField, string $defaultDir = 'desc'): array
    {
        $raw = $request->get('sort', '');
        if (!is_string($raw) || trim($raw) === '') {
            return [$defaultField, $defaultDir];
        }
        $parts = explode(':', trim($raw));
        $field = $parts[0] ?? '';
        $dir = strtolower($parts[1] ?? $defaultDir);
        if (!in_array($field, $whitelist, true)) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        if (!in_array($dir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        return [$field, $dir];
    }

    protected function intParam(Request $request, string $name): int
    {
        $raw = $request->param($name);
        if (!is_numeric($raw) || (int) $raw <= 0) {
            throw new BusinessException(422, 40001, "{$name} 必须为正整数");
        }

        return (int) $raw;
    }
}
