<?php
declare(strict_types=1);

return [
    'commands' => [
        'db:migrate'    => \app\command\DbMigrate::class,
        'db:seed'       => \app\command\DbSeed::class,
        'audit:archive' => \app\command\AuditArchive::class,
        'pay:reconcile' => \app\command\PayReconcile::class,
        'finance:reconcile' => \app\command\FinanceReconcile::class,
        'import:run'    => \app\command\ImportRun::class,
        'compliance:rescan' => \app\command\ComplianceRescan::class,
        'netdisk:check'     => \app\command\NetdiskCheckRun::class,
        'attribution:cleanup' => \app\command\AttributionCleanup::class,
    ],
];
