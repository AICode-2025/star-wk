<?php
declare(strict_types=1);

namespace app\payment;

/**
 * 提现打款 mock 渠道：仅在 config/withdraw.php mock_channel=true（WITHDRAW_MOCK_CHANNEL=true）时由服务调用。
 * 约定：收款账号含 FAIL 标记时返回失败，用于失败分支/测试；不接触真实资金、不写死任何密钥。
 */
class MockWithdrawChannel implements WithdrawChannel
{
    public function transfer(array $transfer): array
    {
        $accountNo = (string) ($transfer['account_no'] ?? '');
        if (str_contains(strtoupper($accountNo), 'FAIL')) {
            return [
                'success'       => false,
                'channel_tx_id' => '',
                'fail_reason'   => 'mock_channel_rejected',
                'response'      => ['mock' => true, 'result' => 'failed'],
            ];
        }

        return [
            'success'       => true,
            'channel_tx_id' => 'MOCK' . date('YmdHis') . strtoupper(bin2hex(random_bytes(4))),
            'fail_reason'   => '',
            'response'      => ['mock' => true, 'result' => 'success'],
        ];
    }
}
