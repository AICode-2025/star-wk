<?php
declare(strict_types=1);

namespace app\payment;

use app\support\InputValidator;

/**
 * 支付通道工厂：按 provider + scene 分发到微信（小程序/公众号 JSAPI/MWEB）或支付宝（WAP）。
 * 非法 provider/scene 返回 422/40002（字段 scene）。
 */
final class PaymentChannelFactory
{
    public const CHANNELS = [
        'wechat' => ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb'],
        'alipay' => ['h5_alipay_wap'],
    ];

    public static function make(string $provider, string $scene): PaymentProvider
    {
        self::assertSupported($provider, $scene);
        if ($provider === 'alipay') {
            return new AlipayClient();
        }

        return new WechatPayClient(null, $scene);
    }

    public static function assertSupported(string $provider, string $scene): void
    {
        $scenes = self::CHANNELS[$provider] ?? null;
        if ($scenes === null || !in_array($scene, $scenes, true)) {
            InputValidator::failField('scene', '支付渠道或场景不支持', 40002);
        }
    }
}
