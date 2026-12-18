<?php
declare(strict_types=1);

namespace app\support;

/**
 * 广告位目录与默认值（contracts/admin.yaml AdSlotPosition/AdSlotType/AdSlotConfig）。
 * 固定 6 个位置；ad_type 由 slot 固定映射推导；配置存 setting.key=ad_slots（type=json）。
 * 默认关闭：全局 enabled=false、各位置 enabled=false、ad_unit_id=""；
 * 频控默认：激励视频 daily_limit_per_user=5 / min_interval_seconds=0，
 * 插屏 2 / 300，Banner 与原生模板 0 / 0。
 */
final class AdSlotCatalog
{
    public const POSITIONS = [
        'reward_download',
        'reward_netdisk',
        'banner_resource_list',
        'banner_resource_detail',
        'interstitial_transition',
        'native_resource_list',
    ];

    public const TYPE_BY_SLOT = [
        'reward_download'        => 'reward_video',
        'reward_netdisk'         => 'reward_video',
        'banner_resource_list'   => 'banner',
        'banner_resource_detail' => 'banner',
        'interstitial_transition' => 'interstitial',
        'native_resource_list'   => 'native',
    ];

    public const REWARD_SLOTS = [
        'reward_download',
        'reward_netdisk',
    ];

    public const DISPLAY_SLOTS = [
        'banner_resource_list',
        'banner_resource_detail',
        'interstitial_transition',
        'native_resource_list',
    ];

    public const DEFAULT_DAILY_LIMIT = [
        'reward_download'        => 5,
        'reward_netdisk'         => 5,
        'banner_resource_list'   => 0,
        'banner_resource_detail' => 0,
        'interstitial_transition' => 2,
        'native_resource_list'   => 0,
    ];

    public const DEFAULT_MIN_INTERVAL = [
        'reward_download'        => 0,
        'reward_netdisk'         => 0,
        'banner_resource_list'   => 0,
        'banner_resource_detail' => 0,
        'interstitial_transition' => 300,
        'native_resource_list'   => 0,
    ];

    public static function adTypeOf(string $slot): string
    {
        return self::TYPE_BY_SLOT[$slot] ?? '';
    }

    public static function isRewardSlot(string $slot): bool
    {
        return in_array($slot, self::REWARD_SLOTS, true);
    }

    public static function isDisplaySlot(string $slot): bool
    {
        return in_array($slot, self::DISPLAY_SLOTS, true);
    }

    /**
     * @return array{slot: string, ad_type: string, enabled: bool, ad_unit_id: string, daily_limit_per_user: int, min_interval_seconds: int}
     */
    public static function defaultSlot(string $slot): array
    {
        return [
            'slot'                  => $slot,
            'ad_type'               => self::adTypeOf($slot),
            'enabled'               => false,
            'ad_unit_id'            => '',
            'daily_limit_per_user'  => self::DEFAULT_DAILY_LIMIT[$slot] ?? 0,
            'min_interval_seconds'  => self::DEFAULT_MIN_INTERVAL[$slot] ?? 0,
        ];
    }

    /**
     * @return array<int, array{slot: string, ad_type: string, enabled: bool, ad_unit_id: string, daily_limit_per_user: int, min_interval_seconds: int}>
     */
    public static function defaultSlots(): array
    {
        $slots = [];
        foreach (self::POSITIONS as $slot) {
            $slots[] = self::defaultSlot($slot);
        }

        return $slots;
    }
}
