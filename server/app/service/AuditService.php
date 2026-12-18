<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\ApiResponse;
use app\support\TimeFormat;
use think\facade\Db;
use think\Request;

class AuditService
{
    private const SENSITIVE_KEYS = [
        'password', 'password_hash', 'passwd', 'pwd', 'secret', 'token',
        'csrf_token', 'access_token', 'api_v3_key', 'private_key', 'cert',
        'certificate', 'authorization', 'cookie', 'openid', 'phone', 'mobile',
        'id_card', 'secret_key', 'secret_id',
    ];

    public function write(
        int $actorId,
        string $action,
        string $objectType,
        string $objectId = '',
        ?array $before = null,
        ?array $after = null,
        ?string $ip = null,
        ?string $userAgent = null,
        ?string $requestId = null
    ): int {
        [$ctxIp, $ctxUa, $ctxRid] = $this->context();
        $ip = $ip ?? $ctxIp;
        $userAgent = $userAgent ?? $ctxUa;
        $requestId = $requestId ?? $ctxRid;

        $insert = [
            'actor_id'    => $actorId,
            'action'      => mb_substr($action, 0, 64),
            'object_type' => mb_substr($objectType, 0, 64),
            'object_id'   => mb_substr($objectId, 0, 64),
            'before_value' => $before === null ? null : json_encode(
                $this->sanitize($before),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'after_value' => $after === null ? null : json_encode(
                $this->sanitize($after),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'ip'          => mb_substr($ip, 0, 45),
            'user_agent'  => mb_substr($userAgent, 0, 512),
            'request_id'  => mb_substr($requestId, 0, 64),
            'created_at'  => date('Y-m-d H:i:s'),
        ];

        return (int) Db::table('audit_log')->insertGetId($insert);
    }

    public function sanitize(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $lower = is_string($key) ? strtolower($key) : (string) $key;
            if (in_array($lower, self::SENSITIVE_KEYS, true)) {
                $out[$key] = '***';
                continue;
            }
            if (is_array($value)) {
                $out[$key] = $this->sanitize($value);
            } elseif (is_string($value)) {
                $out[$key] = $this->maskString($value);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'created_at',
        string $sortDir = 'desc'
    ): array {
        $sortMap = [
            'created_at' => 'created_at',
            'log_id'     => 'audit_id',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('audit_log');

        $actorId = $filters['actor_id'] ?? null;
        if ($actorId !== null && $actorId !== '') {
            if (!is_scalar($actorId) || !is_numeric($actorId) || (int) $actorId < 0) {
                throw new BusinessException(422, 40001, 'actor_id 无效');
            }
            $query->where('actor_id', (int) $actorId);
        }

        foreach (['action', 'object_type', 'object_id', 'request_id'] as $field) {
            $value = $filters[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_scalar($value)) {
                throw new BusinessException(422, 40001, "{$field} 无效");
            }
            $query->where($field, (string) $value);
        }

        if (!empty($filters['created_from'])) {
            $query->where('created_at', '>=', TimeFormat::parseDateTime($filters['created_from'], 'created_from'));
        }
        if (!empty($filters['created_to'])) {
            $query->where('created_at', '<=', TimeFormat::parseDateTime($filters['created_to'], 'created_to'));
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $actorIds = array_values(array_unique(array_map(fn ($r) => (int) $r['actor_id'], $rows)));
        $actorMap = [];
        if ($actorIds !== []) {
            $admins = Db::table('admin_user')
                ->whereIn('admin_id', $actorIds)
                ->field('admin_id,username')
                ->select()
                ->toArray();
            foreach ($admins as $admin) {
                $actorMap[(int) $admin['admin_id']] = (string) $admin['username'];
            }
        }

        $list = [];
        foreach ($rows as $row) {
            $before = $this->decodeJson($row['before_value'] ?? null);
            $after = $this->decodeJson($row['after_value'] ?? null);
            $list[] = [
                'log_id'      => (int) $row['audit_id'],
                'actor_id'    => (int) $row['actor_id'],
                'actor_name'  => $actorMap[(int) $row['actor_id']] ?? null,
                'action'      => (string) $row['action'],
                'object_type' => (string) $row['object_type'],
                'object_id'   => (string) $row['object_id'],
                'before'      => $before === null ? null : $this->sanitize($before),
                'after'       => $after === null ? null : $this->sanitize($after),
                'ip'          => (string) $row['ip'],
                'user_agent'  => (string) $row['user_agent'],
                'request_id'  => (string) $row['request_id'],
                'created_at'  => TimeFormat::rfc3339((string) $row['created_at']),
            ];
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    private function maskString(string $value): string
    {
        if (preg_match('/^1[3-9]\d{9}$/', $value) === 1) {
            return substr($value, 0, 3) . '****' . substr($value, -4);
        }

        return $value;
    }

    private function decodeJson(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{0: string, 1: string, 2: string}
     */
    private function context(): array
    {
        $ip = '';
        $ua = '';
        $requestId = ApiResponse::requestId();
        try {
            $app = app();
            if ($app->has('request')) {
                $request = $app->make('request');
                if ($request instanceof Request) {
                    $ip = (string) $request->ip();
                    $ua = (string) $request->header('user-agent', '');
                }
            }
        } catch (\Throwable $e) {
            // CLI/测试环境无请求上下文时使用空值
        }

        return [$ip, $ua, $requestId];
    }
}
