<?php
declare(strict_types=1);

namespace app\api\controller;

use app\exception\BusinessException;
use app\service\PublicResourceService;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\UserContext;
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

    protected function orderId(Request $request): int
    {
        $raw = $request->param('order_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('order_id', 'order_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('order_id', 'order_id 必须为大于等于 1 的整数');
        }

        return $id;
    }

    public const PLATFORM_CHANNEL = [
        'h5'        => 'h5',
        'mp-weixin' => 'mp-weixin',
        'ios'       => 'app',
        'android'   => 'app',
        'harmony'   => 'app',
    ];

    /**
     * @return array{0: int, 1: int}
     */
    protected function pagination(Request $request): array
    {
        $pageRaw = $request->get('page', 1);
        $sizeRaw = $request->get('page_size', 20);
        $page = InputValidator::intValue('page', $pageRaw, 1);
        $pageSize = InputValidator::intValue('page_size', $sizeRaw, 1, 100);

        return [$page, $pageSize];
    }

    protected function resourceSort(Request $request): string
    {
        $raw = $request->get('sort', '');
        if ($raw === null || $raw === '') {
            return 'created_at:desc';
        }
        if (!is_string($raw)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $raw = trim($raw);
        if ($raw === '') {
            return 'created_at:desc';
        }
        if (!in_array($raw, PublicResourceService::SORT_ENUM, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }

        return $raw;
    }

    protected function searchSort(Request $request): string
    {
        $raw = $request->get('sort', '');
        if ($raw === null || $raw === '') {
            return 'created_at:desc';
        }
        if (!is_string($raw)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $raw = trim($raw);
        if ($raw === '') {
            return 'created_at:desc';
        }
        if (!in_array($raw, PublicResourceService::SEARCH_SORT_ENUM, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }

        return $raw;
    }

    /**
     * @return array{0: string, 1: string}
     */
    protected function tagSort(Request $request): array
    {
        $raw = $request->get('sort', '');
        if ($raw === null || $raw === '') {
            return ['tag_id', 'desc'];
        }
        if (!is_string($raw)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $raw = trim($raw);
        if ($raw === '') {
            return ['tag_id', 'desc'];
        }
        $parts = explode(':', $raw, 2);
        $field = $parts[0] ?? '';
        $dir = strtolower($parts[1] ?? '');
        if (!in_array($field, ['tag_id', 'name', 'created_at'], true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        if (!in_array($dir, ['asc', 'desc'], true)) {
            InputValidator::failField('sort', '排序方向无效');
        }

        return [$field, $dir];
    }

    protected function viewer(Request $request): array
    {
        $client = PurchaseGuidance::fromRequest($request);
        $context = UserContext::optional($request);

        return [
            'platform' => $client['platform'],
            'channel'  => self::PLATFORM_CHANNEL[$client['platform']],
            'os'       => $client['os'],
            'purchase' => $client['purchase'],
            'user_id'  => $context !== null ? (int) $context['user_id'] : null,
        ];
    }

    protected function resourceId(Request $request): int
    {
        $raw = $request->param('resource_id');
        if (is_int($raw)) {
            $id = $raw;
        } elseif (is_string($raw) && preg_match('/^\d+$/', trim($raw)) === 1) {
            $id = (int) trim($raw);
        } else {
            InputValidator::failField('resource_id', 'resource_id 必须为大于等于 1 的整数');
        }
        if ($id <= 0) {
            InputValidator::failField('resource_id', 'resource_id 必须为大于等于 1 的整数');
        }

        return $id;
    }
}
