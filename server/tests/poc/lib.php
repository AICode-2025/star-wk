<?php
declare(strict_types=1);

$GLOBALS['poc_passed'] = 0;
$GLOBALS['poc_failed'] = 0;

function pocAssert(bool $condition, string $name, string $detail = ''): void
{
    if ($condition) {
        $GLOBALS['poc_passed']++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $GLOBALS['poc_failed']++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function pocSummary(string $title): void
{
    echo PHP_EOL . "{$title}: {$GLOBALS['poc_passed']} passed, {$GLOBALS['poc_failed']} failed" . PHP_EOL;
    exit($GLOBALS['poc_failed'] === 0 ? 0 : 1);
}
