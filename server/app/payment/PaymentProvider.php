<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 支付通道抽象（在微信 JSAPI 基础上扩展，不推翻既有客户端结构）。
 * 每个实现绑定 provider + scene；凭据缺失时仅在显式 mock 开关开启下允许 mock。
 */
interface PaymentProvider
{
    public function provider(): string;

    public function scene(): string;

    public function isMock(): bool;

    public function isMockAllowed(): bool;

    /**
     * 校验支付配置可用性；缺失/未启用/端或场景不匹配抛 422/42209，mock 开关关闭时不得静默 mock。
     */
    public function assertConfigUsable(): void;
}
