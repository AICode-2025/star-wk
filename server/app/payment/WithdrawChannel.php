<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 提现打款渠道抽象：先提供 mock 实现（显式开关）。
 */
interface WithdrawChannel
{
    /**
     * @param array<string, mixed> $transfer 脱敏后的打款请求
     * @return array{success: bool, channel_tx_id: string, fail_reason: string, response: array<string, mixed>}
     */
    public function transfer(array $transfer): array;
}
