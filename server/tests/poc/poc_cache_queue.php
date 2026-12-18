<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/lib.php';

use app\job\ExampleJob;
use think\facade\Cache;
use think\facade\Queue;

$key = 'poc:cache:' . bin2hex(random_bytes(4));

try {
    // file 缓存
    Cache::store('file')->set($key, ['driver' => 'file', 'n' => 1], 60);
    $v = Cache::store('file')->get($key);
    pocAssert(($v['driver'] ?? null) === 'file', 'file 缓存 set/get');
    Cache::store('file')->delete($key);
    pocAssert(Cache::store('file')->get($key) === null, 'file 缓存 delete');

    // redis 缓存
    Cache::store('redis')->set($key, ['driver' => 'redis', 'n' => 2], 60);
    $v = Cache::store('redis')->get($key);
    pocAssert(($v['driver'] ?? null) === 'redis', 'redis 缓存 set/get');
    Cache::store('redis')->delete($key);
    pocAssert(Cache::store('redis')->get($key) === null, 'redis 缓存 delete');

    // redis 队列（topthink/think-queue）
    $markerKey = 'poc:queue:last';
    Cache::store('file')->delete($markerKey);
    $queue = 'poc_default';
    $pushed = Queue::connection('redis')->push(ExampleJob::class, ['marker_key' => $markerKey, 'message' => 'queue-ok'], $queue);
    pocAssert($pushed !== false && $pushed !== null, 'think-queue 推送到 redis', 'jobId=' . var_export($pushed, true));

    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/think')
        . ' queue:work redis --queue=' . escapeshellarg($queue) . ' --once --tries=1 2>&1';
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    echo 'worker 输出: ' . trim(implode(' | ', $out)) . PHP_EOL;
    $result = Cache::store('file')->get($markerKey);
    pocAssert($code === 0 && is_array($result) && ($result['message'] ?? null) === 'queue-ok', 'queue worker 消费任务成功', json_encode($result, JSON_UNESCAPED_UNICODE) ?: 'null');
    Cache::store('file')->delete($markerKey);
} catch (Throwable $e) {
    pocAssert(false, '缓存 / 队列 POC 异常', get_class($e) . ': ' . $e->getMessage());
}

pocSummary('缓存 / 队列 POC');
