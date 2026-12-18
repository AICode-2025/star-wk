<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;

/**
 * 购买入口可见性判定（openapi.yaml PurchaseGuidance）。
 * 页面只消费本结构，不自行写端判断；服务端下单/预支付同样按此拦截（422/42207）。
 * H5 开放 wechat_h5（公众号 JSAPI/MWEB）+ alipay_wap；App 端不支持购买；iOS 小程序继续隐藏。
 */
final class PurchaseGuidance
{
    public const PLATFORM_ENUM = ['mp-weixin', 'h5', 'ios', 'android', 'harmony'];
    public const OS_ENUM = ['ios', 'android', 'other'];

    /**
     * @return array{purchase_entry_visible: bool, purchase_channel: ?string, purchase_channels: string[], purchase_hidden_reason: ?string}
     */
    public static function forContext(string $platform, string $os): array
    {
        if ($platform === 'mp-weixin') {
            if ($os === 'ios') {
                return [
                    'purchase_entry_visible' => false,
                    'purchase_channel'       => null,
                    'purchase_channels'      => [],
                    'purchase_hidden_reason' => 'ios_mp_weixin',
                ];
            }

            return [
                'purchase_entry_visible' => true,
                'purchase_channel'       => 'wechat_jsapi',
                'purchase_channels'      => ['wechat_jsapi'],
                'purchase_hidden_reason' => null,
            ];
        }
        if ($platform === 'h5') {
            return [
                'purchase_entry_visible' => true,
                'purchase_channel'       => 'wechat_h5',
                'purchase_channels'      => ['wechat_h5', 'alipay_wap'],
                'purchase_hidden_reason' => null,
            ];
        }

        return [
            'purchase_entry_visible' => false,
            'purchase_channel'       => null,
            'purchase_channels'      => [],
            'purchase_hidden_reason' => 'platform_not_supported_in_stage2',
        ];
    }

    /**
     * 客户端头解析：X-Client-Platform 默认 h5，X-Client-OS 默认 other；非法返回 422/40002。
     *
     * @return array{platform: string, os: string, purchase: array}
     */
    public static function fromRequest(\think\Request $request): array
    {
        $platform = strtolower(trim((string) $request->header('x-client-platform', '')));
        if ($platform === '') {
            $platform = 'h5';
        }
        if (!in_array($platform, self::PLATFORM_ENUM, true)) {
            InputValidator::failField('X-Client-Platform', 'X-Client-Platform 枚举值非法', 40002);
        }

        $os = strtolower(trim((string) $request->header('x-client-os', '')));
        if ($os === '') {
            $os = 'other';
        }
        if (!in_array($os, self::OS_ENUM, true)) {
            InputValidator::failField('X-Client-OS', 'X-Client-OS 枚举值非法', 40002);
        }

        return [
            'platform' => $platform,
            'os'       => $os,
            'purchase' => self::forContext($platform, $os),
        ];
    }

    /**
     * 服务端兜底：仅 Android/未知 OS 的微信小程序与 H5 允许下单/预支付，其余（iOS 小程序/App/未开放端）422/42207。
     */
    public static function assertPurchasable(string $platform, string $os): void
    {
        if (!in_array($platform, ['mp-weixin', 'h5'], true)) {
            throw new BusinessException(422, 42207, '当前端不支持购买或支付');
        }
        if ($platform === 'mp-weixin' && $os === 'ios') {
            throw new BusinessException(422, 42207, 'iOS 微信小程序不支持购买或支付');
        }
    }

    /**
     * H5 支付（微信 H5 / 支付宝 WAP）仅允许 X-Client-Platform=h5，其余 422/42207。
     */
    public static function assertH5Purchasable(string $platform): void
    {
        if ($platform !== 'h5') {
            throw new BusinessException(422, 42207, '当前端不支持 H5 支付');
        }
    }
}
