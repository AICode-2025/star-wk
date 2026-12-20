<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Cache;
use think\facade\Db;

/**
 * C 端积分签到域（openapi.yaml 2.0.0，/score 3 path / 3 op，JWT 仅本人）。
 * - 业务数值（sign_in_score/sign_video_required/unlock_daily_limit/creation_reward_score）
 *   统一读 setting.key=business_params（D-047），未配置为 null，不以 0 兜底；
 * - 签到按 Asia/Shanghai 自然日一人一次（user_signin 唯一键 user_id+sign_date）；
 *   签到记录、积分账户余额、score_record 流水同事务写入，balance_after 等于变动后余额；
 * - 未配置签到所需业务参数返回 422/42218，不写签到与积分流水。
 */
class ScoreService
{
    public const TYPE_ENUM = [
        'sign_in',
        'resource_purchase',
        'referral',
        'membership_open',
        'resource_unlock',
        'membership_upgrade',
        'author_publish',
        'topic_unlock',
    ];
    public const SORT_ENUM = ['created_at:desc', 'created_at:asc'];
    public const TIMEZONE = 'Asia/Shanghai';

    private BusinessParamService $businessParams;

    public function __construct(?BusinessParamService $businessParams = null)
    {
        $this->businessParams = $businessParams ?? new BusinessParamService();
    }

    /**
     * GET /api/score/summary：积分与签到状态概览（仅本人）。
     *
     * @return array<string, mixed>
     */
    public function summary(int $userId): array
    {
        $now = $this->now();
        $today = $now->format('Y-m-d');
        $dayStart = $now->setTime(0, 0, 0)->format('Y-m-d H:i:s');
        $dayEnd = $now->setTime(0, 0, 0)->modify('+1 day')->format('Y-m-d H:i:s');
        $params = $this->businessParams->scoreParams();

        $userScore = (int) (Db::table('user_score_account')->where('user_id', $userId)->value('balance') ?? 0);
        $todayScore = (int) Db::table('score_record')
            ->where('user_id', $userId)
            ->where('score', '>', 0)
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $dayEnd)
            ->sum('score');
        $todaySigned = (int) Db::table('user_signin')
            ->where('user_id', $userId)
            ->where('sign_date', $today)
            ->count() > 0;
        $signDays = (int) Db::table('user_signin')->where('user_id', $userId)->count();
        $todayUnlockCount = (int) Db::table('score_record')
            ->where('user_id', $userId)
            ->where('type', 'resource_unlock')
            ->where('created_at', '>=', $dayStart)
            ->where('created_at', '<', $dayEnd)
            ->count();

        return [
            'user_score'            => max(0, $userScore),
            'today_score'           => max(0, $todayScore),
            'today_signed'          => $todaySigned,
            'sign_days'             => $signDays,
            'sign_score'            => $params['sign_in_score'],
            'sign_video_required'   => $params['sign_video_required'],
            'today_unlock_count'    => $todayUnlockCount,
            'today_unlock_limit'    => $params['unlock_daily_limit'],
            'creation_reward_score' => $params['creation_reward_score'],
            'updated_at'            => $now->format('c'),
        ];
    }

    /**
     * POST /api/score/sign：每日签到（Asia/Shanghai 自然日一人一次）。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function signIn(int $userId, array $data, ?string $idempotencyKey = null): array
    {
        $isVideoFinish = $this->parseIsVideoFinish($data);

        $idem = $this->beginIdempotency($userId, $idempotencyKey, [
            'is_video_finish' => $isVideoFinish,
        ]);
        if ($idem['cached'] !== null) {
            return $idem['cached'];
        }

        $params = $this->businessParams->scoreParams();
        $signScore = $params['sign_in_score'];
        $videoRequired = $params['sign_video_required'];
        if ($signScore === null || $videoRequired === null) {
            throw new BusinessException(422, 42218, '业务参数未配置');
        }
        if ($videoRequired && $isVideoFinish !== 1) {
            throw new BusinessException(422, 42217, '签到需完成激励视频');
        }

        $now = $this->now();
        $today = $now->format('Y-m-d');
        $nowSql = $now->format('Y-m-d H:i:s');
        $dayStart = $now->setTime(0, 0, 0)->format('Y-m-d H:i:s');
        $dayEnd = $now->setTime(0, 0, 0)->modify('+1 day')->format('Y-m-d H:i:s');
        $balanceAfter = 0;
        $todayScore = 0;

        Db::startTrans();
        try {
            // 以 user 行锁串行化同一用户的签到/积分账户变更（先锁后读；user 为登录态已存在用户）
            Db::table('user')->where('user_id', $userId)->lock(true)->find();

            $already = Db::table('user_signin')
                ->where('user_id', $userId)
                ->where('sign_date', $today)
                ->find();
            if (is_array($already)) {
                throw new BusinessException(409, 40902, '今日已签到');
            }

            try {
                Db::table('user_signin')->insert([
                    'user_id'    => $userId,
                    'sign_date'  => $today,
                    'score'      => $signScore,
                    'created_at' => $nowSql,
                ]);
            } catch (\Throwable $e) {
                if ($this->isDuplicateKey($e)) {
                    throw new BusinessException(409, 40902, '今日已签到');
                }
                throw $e;
            }

            $account = Db::table('user_score_account')
                ->where('user_id', $userId)
                ->lock(true)
                ->find();
            if (!is_array($account)) {
                $balanceAfter = $signScore;
                Db::table('user_score_account')->insert([
                    'user_id'    => $userId,
                    'balance'    => $balanceAfter,
                    'created_at' => $nowSql,
                    'updated_at' => $nowSql,
                ]);
            } else {
                $balanceAfter = (int) $account['balance'] + $signScore;
                Db::table('user_score_account')
                    ->where('user_id', $userId)
                    ->update([
                        'balance'    => $balanceAfter,
                        'updated_at' => $nowSql,
                    ]);
            }

            Db::table('score_record')->insert([
                'user_id'       => $userId,
                'type'          => 'sign_in',
                'score'         => $signScore,
                'balance_after' => $balanceAfter,
                'remark'        => '每日签到',
                'resource_id'   => null,
                'order_no'      => null,
                'created_at'    => $nowSql,
            ]);

            $todayScore = (int) Db::table('score_record')
                ->where('user_id', $userId)
                ->where('score', '>', 0)
                ->where('created_at', '>=', $dayStart)
                ->where('created_at', '<', $dayEnd)
                ->sum('score');

            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $result = [
            'score'       => $signScore,
            'user_score'  => $balanceAfter,
            'today_score' => max(0, $todayScore),
            'signed_date' => $today,
            'created_at'  => $now->format('c'),
        ];
        $this->finishIdempotency($idem, $result);

        return $result;
    }

    /**
     * GET /api/score/records：当前用户积分流水分页（默认 created_at:desc）。
     *
     * @return array<string, mixed>
     */
    public function listRecords(
        int $userId,
        mixed $typeRaw,
        mixed $sortRaw,
        int $page,
        int $pageSize
    ): array {
        $type = $this->parseTypeFilter($typeRaw);
        [$sortField, $sortDir] = $this->parseSort($sortRaw);

        $query = Db::table('score_record')->where('user_id', $userId);
        if ($type !== null) {
            $query->where('type', $type);
        }
        $total = (int) $query->count();
        $rows = $query->order($sortField, $sortDir)
            ->order('score_record_id', $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $list = [];
        foreach ($rows as $row) {
            $list[] = [
                'score_record_id' => (int) $row['score_record_id'],
                'type'            => (string) $row['type'],
                'score'           => (int) $row['score'],
                'remark'          => (string) ($row['remark'] ?? ''),
                'resource_id'     => $row['resource_id'] !== null ? (int) $row['resource_id'] : null,
                'order_no'        => ($row['order_no'] !== null && $row['order_no'] !== '')
                    ? (string) $row['order_no']
                    : null,
                'created_at'      => (string) TimeFormat::rfc3339((string) $row['created_at']),
            ];
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function parseIsVideoFinish(array $data): int
    {
        if (!array_key_exists('is_video_finish', $data) || $data['is_video_finish'] === null) {
            return 0;
        }
        $raw = $data['is_video_finish'];
        if (is_int($raw) && ($raw === 0 || $raw === 1)) {
            return $raw;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '0' || $trimmed === '1') {
                return (int) $trimmed;
            }
        }
        InputValidator::failField('is_video_finish', 'is_video_finish 必须为 0 或 1', 40002);

        return 0;
    }

    private function parseTypeFilter(mixed $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw)) {
            InputValidator::failField('type', 'type 枚举值非法', 40002);
        }
        $type = trim($raw);
        if ($type === '') {
            return null;
        }
        if (!in_array($type, self::TYPE_ENUM, true)) {
            InputValidator::failField('type', 'type 枚举值非法', 40002);
        }

        return $type;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function parseSort(mixed $raw): array
    {
        if ($raw === null || $raw === '') {
            return ['created_at', 'desc'];
        }
        if (!is_string($raw)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $sort = trim($raw);
        if ($sort === '') {
            return ['created_at', 'desc'];
        }
        if (!in_array($sort, self::SORT_ENUM, true)) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        [$field, $dir] = explode(':', $sort, 2);

        return [$field, $dir];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{cache_key: ?string, request_hash: ?string, cached: ?array<string, mixed>}
     */
    private function beginIdempotency(int $userId, ?string $key, array $payload): array
    {
        if ($key === null || trim($key) === '') {
            return ['cache_key' => null, 'request_hash' => null, 'cached' => null];
        }
        $key = trim($key);
        if (strlen($key) < 8 || strlen($key) > 64) {
            InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
        }
        $cacheKey = 'idem:score_sign:' . $userId . ':' . hash('sha256', $key);
        $requestHash = hash('sha256', (string) json_encode($payload));
        $cached = Cache::store()->get($cacheKey);
        if (is_array($cached) && isset($cached['request_hash'], $cached['data'])) {
            if (!hash_equals((string) $cached['request_hash'], $requestHash)) {
                throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
            }

            return ['cache_key' => $cacheKey, 'request_hash' => $requestHash, 'cached' => $cached['data']];
        }

        return ['cache_key' => $cacheKey, 'request_hash' => $requestHash, 'cached' => null];
    }

    /**
     * @param array{cache_key: ?string, request_hash: ?string, cached: ?array<string, mixed>} $idem
     * @param array<string, mixed> $data
     */
    private function finishIdempotency(array $idem, array $data): void
    {
        $cacheKey = $idem['cache_key'] ?? null;
        if ($cacheKey === null) {
            return;
        }
        $ttl = max(60, (int) config('order.idempotency_ttl', 86400));
        Cache::store()->set((string) $cacheKey, [
            'request_hash' => (string) ($idem['request_hash'] ?? ''),
            'data'         => $data,
        ], $ttl);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone(self::TIMEZONE));
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
