<?php
declare(strict_types=1);

return [
    // 版权投诉临时下架 SLA（小时）；契约默认 48 小时（Asia/Shanghai）
    'sla_hours'           => max(1, (int) env('TAKEDOWN_SLA_HOURS', 48)),
    // 不透明工单号前缀（仅展示/查询，不参与业务分派）
    'complaint_no_prefix' => trim((string) env('TAKEDOWN_NO_PREFIX', 'CP')),
];
