<?php
declare(strict_types=1);

return [
    // 未支付订单预计关闭时间（展示估算；待确认）
    'pay_timeout_minutes' => max(1, (int) env('ORDER_PAY_TIMEOUT_MINUTES', 30)),
    // Idempotency-Key 结果缓存时长（秒，推荐 24h）
    'idempotency_ttl'     => max(60, (int) env('IDEMPOTENCY_TTL', 86400)),
];
