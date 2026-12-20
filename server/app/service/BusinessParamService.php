<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Db;

/**
 * 业务数值配置读取（D-047，setting.key=business_params，JSON 对象）。
 * 未配置（无 setting 行 / JSON 非法 / 字段缺失 / 类型非法）一律返回 null，
 * 不得以 0 或 false 代替；比例类为整数万分比（*_bps）。
 */
class BusinessParamService
{
    public const SETTING_KEY = 'business_params';

    /**
     * 读取积分域相关业务参数。
     *
     * @return array{
     *   sign_in_score: ?int,
     *   sign_video_required: ?bool,
     *   unlock_daily_limit: ?int,
     *   creation_reward_score: ?int
     * }
     */
    public function scoreParams(): array
    {
        $params = $this->rawParams();

        return [
            'sign_in_score'         => $this->intOrNull($params['sign_in_score'] ?? null, 0),
            'sign_video_required'   => $this->boolOrNull($params['sign_video_required'] ?? null),
            'unlock_daily_limit'    => $this->intOrNull($params['unlock_daily_limit'] ?? null, 0),
            'creation_reward_score' => $this->intOrNull($params['creation_reward_score'] ?? null, 0),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function rawParams(): array
    {
        $row = Db::table('setting')->where('key', self::SETTING_KEY)->find();
        if (!is_array($row)) {
            return [];
        }
        $raw = trim((string) ($row['value'] ?? ''));
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }

        return $decoded;
    }

    private function intOrNull(mixed $value, int $min): ?int
    {
        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1) {
            $number = (int) trim($value);
        } else {
            return null;
        }

        return $number >= $min ? $number : null;
    }

    private function boolOrNull(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === 1 || $value === '1') {
            return true;
        }
        if ($value === 0 || $value === '0') {
            return false;
        }

        return null;
    }
}
