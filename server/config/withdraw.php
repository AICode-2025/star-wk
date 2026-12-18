<?php
declare(strict_types=1);

/**
 * 提现/分润配置（默认值先按草案默认，待契约与业务拍板；见待决事项）。
 * 第三方打款渠道目前只有 mock，必须显式设置 WITHDRAW_MOCK_CHANNEL=true 才允许打款。
 */
return [
    'mock_channel'             => filter_var(env('WITHDRAW_MOCK_CHANNEL', false), FILTER_VALIDATE_BOOLEAN),
    'min_amount_cents'         => (int) env('WITHDRAW_MIN_CENTS', 300),
    'fee_bps'                  => (int) env('WITHDRAW_FEE_BPS', 500),
    'creator_rate_bps'         => (int) env('PROFIT_CREATOR_RATE_BPS', 7000),
    'withdraw_no_prefix'       => 'WD',
    'transfer_no_prefix'       => 'WT',
];
