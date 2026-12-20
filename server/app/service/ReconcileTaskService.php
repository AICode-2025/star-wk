<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端日对账任务（contracts/admin.yaml，/reconcile-tasks 2 path / 3 op）。
 * - GET /adminapi/reconcile-tasks：分页列表（provider/biz_date/status 筛选，默认 task_id:desc）；
 * - GET /adminapi/reconcile-tasks/{task_id}：详情（含脱敏 stats）；
 * - POST /adminapi/reconcile-tasks：手动触发日对账（confirm=true，默认昨日/wechat，复用 FinanceReconcileService::runDaily，写审计 reconcile.run）。
 */
class ReconcileTaskService
{
    public const SORT_FIELDS = ['task_id', 'started_at', 'created_at'];
    public const STATUS_ENUM = ['running', 'success', 'failed'];
    public const PROVIDER_ENUM = FinanceReconcileService::PROVIDERS;
    public const TIMEZONE = 'Asia/Shanghai';

    /**
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'task_id',
        string $sortDir = 'desc'
    ): array {
        if (!in_array($sortField, self::SORT_FIELDS, true)) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('reconcile_task');

        $provider = $filters['provider'] ?? '';
        if ($provider !== null && $provider !== '') {
            $query->where('provider', InputValidator::enumValue('provider', $provider, self::PROVIDER_ENUM));
        }

        $bizDate = $filters['biz_date'] ?? '';
        if ($bizDate !== null && $bizDate !== '') {
            if (!is_string($bizDate) || !$this->isValidDate(trim($bizDate))) {
                InputValidator::failField('biz_date', 'biz_date 必须为 YYYY-MM-DD 合法日期');
            }
            $query->where('biz_date', trim($bizDate));
        }

        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }

        $total = (int) $query->count();
        $rows = $query->order($sortField, $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->format($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function detail(int $taskId): array
    {
        $row = Db::table('reconcile_task')->where('task_id', $taskId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '对账任务不存在');
        }

        return $this->format($row);
    }

    /**
     * 手动触发日对账：confirm=true 必填；biz_date 默认昨日（Asia/Shanghai）；provider 默认 wechat。
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function create(array $data, array $context): array
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }

        $bizDateRaw = $data['biz_date'] ?? null;
        if ($bizDateRaw === null || $bizDateRaw === '') {
            $tz = new \DateTimeZone(self::TIMEZONE);
            $bizDate = (new \DateTimeImmutable('now', $tz))->modify('-1 day')->format('Y-m-d');
        } else {
            if (!is_string($bizDateRaw) || !$this->isValidDate(trim($bizDateRaw))) {
                InputValidator::failField('biz_date', 'biz_date 必须为 YYYY-MM-DD 合法日期');
            }
            $bizDate = trim($bizDateRaw);
        }

        $providerRaw = $data['provider'] ?? null;
        if ($providerRaw === null || $providerRaw === '') {
            $provider = 'wechat';
        } else {
            if (!is_string($providerRaw) || !in_array($providerRaw, self::PROVIDER_ENUM, true)) {
                InputValidator::failField('provider', 'provider 枚举值非法', 40002);
            }
            $provider = $providerRaw;
        }
        if (!in_array($provider, FinanceReconcileService::RUNNABLE_PROVIDERS, true)) {
            InputValidator::failField('provider', '当前仅支持 wechat 日对账', 40002);
        }

        $adminId = (int) ($context['admin']['admin_id'] ?? 0);

        return (new FinanceReconcileService())->runDaily($bizDate, $provider, $adminId);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        $stats = null;
        if (isset($row['stats']) && $row['stats'] !== null && $row['stats'] !== '') {
            if (is_array($row['stats'])) {
                $stats = $row['stats'];
            } else {
                $decoded = json_decode((string) $row['stats'], true);
                $stats = is_array($decoded) ? $decoded : null;
            }
        }
        $triggeredBy = (int) ($row['triggered_by'] ?? 0);
        $finishedAt = $row['finished_at'] ?? null;

        return [
            'task_id'       => (int) $row['task_id'],
            'provider'      => (string) $row['provider'],
            'biz_date'      => $this->normalizeDate((string) $row['biz_date']),
            'attempt'       => (int) $row['attempt'],
            'status'        => (string) $row['status'],
            'mock'          => (int) ($row['mock'] ?? 0) === 1,
            'stats'         => $stats,
            'error_message' => (string) ($row['error_message'] ?? ''),
            'triggered_by'  => $triggeredBy > 0 ? $triggeredBy : null,
            'started_at'    => TimeFormat::rfc3339((string) $row['started_at']),
            'finished_at'   => ($finishedAt !== null && $finishedAt !== '')
                ? TimeFormat::rfc3339((string) $finishedAt)
                : null,
            'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function normalizeDate(string $value): string
    {
        $value = trim($value);
        if (strlen($value) > 10) {
            $value = substr($value, 0, 10);
        }

        return $value;
    }

    private function isValidDate(string $value): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $dt = \DateTime::createFromFormat('Y-m-d', $value);

        return $dt !== false && $dt->format('Y-m-d') === $value;
    }
}
