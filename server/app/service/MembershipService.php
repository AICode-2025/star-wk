<?php
declare(strict_types=1);

namespace app\service;

use app\support\VipPlanDuration;
use think\facade\Db;

/**
 * 会员口径：
 * - 会员不解锁全部付费内容，仅通过显式 entitlement 解锁会员专区（access_mode=membership/both）；
 * - 单篇购买会员按 member_discount_percent 折扣（默认 80 = 8 折；整数分四舍五入，不与活动价叠加）；
 * - 每月免费额度可配置（setting 三键：membership_monthly_free_quota + membership_free_quota_enabled，默认 0/false）；
 *   当前仅提供状态展示，领取/消耗/自动抵扣规则待决；
 * - 无免费试用、不自动续费（手动续费按当前有效期末叠加）、退款人工。
 */
class MembershipService
{
    /**
     * @return array{member_discount_percent: int, monthly_free_quota: int, free_quota_enabled: bool}
     */
    public function settings(): array
    {
        try {
            $setting = (new SettingService())->getMembershipSettings();
            $percent = (int) $setting['member_discount_percent'];
            if ($percent < 1 || $percent > 100) {
                $percent = 80;
            }

            return [
                'member_discount_percent' => $percent,
                'monthly_free_quota'      => max(0, (int) $setting['monthly_free_quota']),
                'free_quota_enabled'      => (bool) $setting['free_quota_enabled'],
            ];
        } catch (\Throwable $e) {
            $percent = (int) config('membership.discount_percent', 80);
            if ($percent < 1 || $percent > 100) {
                $percent = 80;
            }
            $quota = max(0, (int) config('membership.monthly_free_quota', 0));
            $enabled = (bool) config('membership.free_quota_enabled', false);

            return [
                'member_discount_percent' => $percent,
                'monthly_free_quota'      => $quota,
                'free_quota_enabled'      => $enabled,
            ];
        }
    }

    /**
     * @return array{is_member: bool, plan_id: ?int, plan_name: ?string, expire_at: ?string}|null
     */
    public function activeMembership(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }
        $now = date('Y-m-d H:i:s');

        $entitlement = Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('source_type', 'membership')
            ->where('status', 'active')
            ->whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])
            ->orderRaw('(`expire_at` IS NULL) DESC, `expire_at` DESC, `entitlement_id` DESC')
            ->find();
        if ($entitlement !== null) {
            $expireAt = isset($entitlement['expire_at']) && $entitlement['expire_at'] !== null
                ? (string) $entitlement['expire_at']
                : null;

            return $this->infoFromEntitlement($entitlement, $expireAt);
        }

        // 兜底：无会员专区资源时逐资源 entitlement 可能为空，按已履约会员订单 + 周期顺序叠加推导会员状态
        $orders = Db::table('order')
            ->where('user_id', $userId)
            ->where('biz_type', 'vip')
            ->where('status', 'fulfilled')
            ->order('order_id', 'asc')
            ->select()
            ->toArray();
        $current = null;
        $latestPlan = null;
        foreach ($orders as $order) {
            $plan = Db::table('vip_plan')->where('plan_id', (int) $order['biz_id'])->find();
            if (!is_array($plan)) {
                continue;
            }
            $orderId = (int) $order['order_id'];
            $paidAt = Db::table('payment_record')
                ->where('order_id', $orderId)
                ->where('status', 'success')
                ->order('payment_id', 'desc')
                ->value('paid_at');
            $base = is_string($paidAt) && $paidAt !== '' ? $paidAt : (string) ($order['updated_at'] ?? '');
            $latestPlan = $plan;
            if (VipPlanDuration::isLifetime($plan)) {
                return [
                    'is_member' => true,
                    'plan_id'   => (int) $plan['plan_id'],
                    'plan_name' => (string) $plan['name'],
                    'expire_at' => null,
                ];
            }
            if ($current !== null && $current > $base) {
                $base = $current;
            }
            $current = VipPlanDuration::expiryFrom($base, $plan);
        }
        if ($current !== null && $current > $now && is_array($latestPlan)) {
            return [
                'is_member' => true,
                'plan_id'   => (int) $latestPlan['plan_id'],
                'plan_name' => (string) $latestPlan['name'],
                'expire_at' => $current,
            ];
        }

        return null;
    }

    public function isActiveMember(int $userId): bool
    {
        return $this->activeMembership($userId) !== null;
    }

    public function discountPercent(): int
    {
        return (int) $this->settings()['member_discount_percent'];
    }

    /**
     * 单篇会员折扣：整数分四舍五入，不与活动价叠加（当前无活动价字段，仅有基础价）。
     */
    public function applySinglePurchaseDiscount(int $priceCents): int
    {
        if ($priceCents <= 0) {
            return 0;
        }
        $percent = $this->discountPercent();
        if ($percent >= 100) {
            return $priceCents;
        }

        return intdiv($priceCents * $percent + 50, 100);
    }

    /**
     * 每月免费额度（篇数）：配置值，0 表示未配置/关闭。
     */
    public function monthlyFreeQuota(): int
    {
        return (int) $this->settings()['monthly_free_quota'];
    }

    public function freeQuotaEnabled(): bool
    {
        return (bool) $this->settings()['free_quota_enabled'];
    }

    /**
     * 生效中的每月免费额度：开关关闭时为 0。
     */
    public function effectiveMonthlyFreeQuota(): int
    {
        $settings = $this->settings();
        if (!$settings['free_quota_enabled']) {
            return 0;
        }

        return max(0, (int) $settings['monthly_free_quota']);
    }

    /**
     * C 端会员状态返回的免费额度摘要（MembershipSummary）。
     * 注意：当前未定义领取/消耗/自动抵扣规则，也没有真实消耗数据，free_quota_used 固定返回 0（不伪造）；
     * 未启用/额度为 0 时 monthly_free_quota/free_quota_remaining 为 0、free_quota_reset_at 为 null；
     * 启用且有额度时 reset_at 为下月 1 日 00:00:00（Asia/Shanghai，重置边界待定）。
     *
     * @return array{monthly_free_quota: int, free_quota_used: int, free_quota_remaining: int, free_quota_reset_at: ?string}
     */
    public function freeQuotaSummary(int $userId = 0): array
    {
        $quota = $this->effectiveMonthlyFreeQuota();
        $used = 0;
        $resetAt = null;
        if ($quota > 0) {
            $resetAt = (new \DateTimeImmutable('first day of next month 00:00:00', new \DateTimeZone('Asia/Shanghai')))->format('c');
        }

        return [
            'monthly_free_quota'   => $quota,
            'free_quota_used'      => $used,
            'free_quota_remaining' => max(0, $quota - $used),
            'free_quota_reset_at'  => $resetAt,
        ];
    }

    public function freeTrialEnabled(): bool
    {
        return false;
    }

    public function autoRenewEnabled(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed> $entitlement
     * @return array{is_member: bool, plan_id: ?int, plan_name: ?string, expire_at: ?string}
     */
    private function infoFromEntitlement(array $entitlement, ?string $expireAt): array
    {
        $planId = null;
        $planName = null;
        $orderId = (int) ($entitlement['source_id'] ?? 0);
        if ($orderId > 0) {
            $order = Db::table('order')->where('order_id', $orderId)->find();
            if ($order !== null && (string) $order['biz_type'] === 'vip') {
                $planId = (int) $order['biz_id'];
                $name = Db::table('vip_plan')->where('plan_id', $planId)->value('name');
                if (is_string($name) && $name !== '') {
                    $planName = $name;
                }
            }
        }

        return [
            'is_member' => true,
            'plan_id'   => $planId,
            'plan_name' => $planName,
            'expire_at' => $expireAt,
        ];
    }
}
