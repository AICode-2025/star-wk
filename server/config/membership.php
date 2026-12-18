<?php
declare(strict_types=1);

/**
 * 会员业务配置。
 * 价格与周期由后台配置（vip_plan），不在代码或种子写死；
 * 会员不解锁全部付费内容：仅解锁会员专区（access_mode=membership/both）的显式权益；
 * 单篇购买会员折扣（setting.key=membership_discount_percent，默认 80 表示 8 折，不与活动价叠加）；
 * 每月免费额度（setting.key=membership_monthly_free_quota + membership_free_quota_enabled）；
 * 无免费试用；不自动续费；退款人工。
 */
$discount = (int) env('MEMBERSHIP_DISCOUNT_PERCENT', 80);
if ($discount < 1 || $discount > 100) {
    $discount = 80;
}
$quota = (int) env('MEMBERSHIP_MONTHLY_FREE_QUOTA', 0);
if ($quota < 0) {
    $quota = 0;
}

return [
    // 会员单篇折扣缺省值（百分比，80 = 8 折）；运行时以 setting.key=membership_discount_percent 优先；整数计算，禁止浮点
    'discount_percent'        => $discount,
    // 每月免费额度缺省值（0 = 关闭；运营数量待补，运行时以 setting.key=membership_monthly_free_quota 优先）
    'monthly_free_quota'      => $quota,
    'free_quota_enabled'      => false,
    'membership_setting_keys' => [
        'discount_percent' => 'membership_discount_percent',
        'monthly_free_quota' => 'membership_monthly_free_quota',
        'free_quota_enabled' => 'membership_free_quota_enabled',
    ],
    // 业务口径固定：不提供免费试用、不自动续费（手动续费）、退款人工处理
    'free_trial_enabled'      => false,
    'auto_renew_enabled'      => false,
    // 会员专区访问模式（显式授予 membership 权益）
    'zone_access_modes'       => ['membership', 'both'],
];
