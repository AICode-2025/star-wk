<?php
declare(strict_types=1);

/**
 * 运行态验收：健康检查、request_id、统一响应、校验错误、异常脱敏、CORS、占位控制器。
 * 用法：php tests/acceptance.php [http://127.0.0.1:8899]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8899', '/');
$passed = 0;
$failed = 0;

function httpRequest(string $method, string $url, ?array $json = null, array $headers = []): array
{
    $ch = curl_init($url);
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$respHeaders) {
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $respHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
            return strlen($line);
        },
    ]);
    $reqHeaders = $headers;
    if ($json !== null) {
        $reqHeaders['Content-Type'] = 'application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json, JSON_UNESCAPED_UNICODE));
    }
    if ($reqHeaders) {
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_map(
            fn ($k, $v) => $k . ': ' . $v,
            array_keys($reqHeaders),
            array_values($reqHeaders)
        ));
    }
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) {
        throw new RuntimeException("curl error: {$err}");
    }
    return [
        'status'  => $status,
        'headers' => $respHeaders,
        'body'    => $body,
        'json'    => json_decode($body, true),
    ];
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

function isUnified(mixed $json): bool
{
    return is_array($json)
        && array_key_exists('code', $json)
        && array_key_exists('message', $json)
        && array_key_exists('data', $json)
        && array_key_exists('request_id', $json)
        && is_int($json['code'])
        && is_string($json['message'])
        && is_string($json['request_id']);
}

try {
    // 1. 健康检查 + 统一响应 + request_id
    $r = httpRequest('GET', $base . '/health');
    $json = $r['json'];
    $rid = is_array($json) ? ($json['request_id'] ?? '') : '';
    check('health HTTP 200', $r['status'] === 200, 'status=' . $r['status']);
    check('health 统一响应结构', isUnified($json));
    check('health code=0/message=ok/data 存在', is_array($json)
        && $json['code'] === 0
        && $json['message'] === 'ok'
        && is_array($json['data'])
        && ($json['data']['status'] ?? null) === 'ok');
    check('request_id 格式', (bool) preg_match('/^req_\d{8}_[0-9a-f]{16}$/', (string) $rid), (string) $rid);
    check('响应头 X-Request-Id 与 body 一致', ($r['headers']['x-request-id'] ?? '') === $rid);

    // 2. request_id 每次唯一
    $r2 = httpRequest('GET', $base . '/health');
    $rid2 = $r2['json']['request_id'] ?? '';
    check('request_id 每次唯一', $rid2 !== '' && $rid2 !== $rid, "{$rid} vs {$rid2}");

    // 3. api 占位控制器
    $r = httpRequest('GET', $base . '/api/ping');
    check('api ping 统一响应', $r['status'] === 200 && isUnified($r['json'])
        && $r['json']['code'] === 0
        && ($r['json']['data']['module'] ?? null) === 'api');
    check('api ping request_id 头体一致', ($r['headers']['x-request-id'] ?? '') === ($r['json']['request_id'] ?? null));

    // 4. admin 占位控制器
    $r = httpRequest('GET', $base . '/adminapi/ping');
    check('adminapi ping 占位', $r['status'] === 200 && isUnified($r['json'])
        && $r['json']['code'] === 0
        && ($r['json']['data']['module'] ?? null) === 'admin'
        && ($r['json']['data']['placeholder'] ?? null) === true);

    // 5. 404 统一响应（无堆栈）
    $r = httpRequest('GET', $base . '/api/not-exist');
    check('404 HTTP 状态', $r['status'] === 404, 'status=' . $r['status']);
    check('404 统一响应 code=40401', isUnified($r['json'])
        && $r['json']['code'] === 40401
        && $r['json']['data'] === null
        && $r['json']['message'] !== ''
        && !str_contains($r['body'], 'Stack trace')
        && !str_contains($r['body'], '/workspace'));
    check('404 request_id 头体一致', ($r['headers']['x-request-id'] ?? '') === ($r['json']['request_id'] ?? null));

    // 6. 验证器（HTTP）成功
    $r = httpRequest('POST', $base . '/api/demo/validate', ['name' => '星辰微库', 'age' => 18]);
    check('验证器合法入参 200', $r['status'] === 200 && isUnified($r['json'])
        && $r['json']['code'] === 0
        && ($r['json']['data']['name'] ?? null) === '星辰微库');

    // 7. 验证器（HTTP）失败 -> 422 + code 40001
    $r = httpRequest('POST', $base . '/api/demo/validate', ['name' => 'x', 'age' => 0]);
    check('验证器非法入参 422', $r['status'] === 422, 'status=' . $r['status']);
    check('验证器错误码 40001', isUnified($r['json']) && $r['json']['code'] === 40001 && $r['json']['data'] === null);

    // 8. 未捕获异常脱敏 -> 500 + code 50000
    $r = httpRequest('GET', $base . '/api/demo/boom');
    check('异常 HTTP 500', $r['status'] === 500, 'status=' . $r['status']);
    check('异常统一响应且脱敏', isUnified($r['json'])
        && $r['json']['code'] === 50000
        && $r['json']['data'] === null
        && !str_contains($r['body'], 'RuntimeException')
        && !str_contains($r['body'], 'Stack trace')
        && !str_contains($r['body'], '/workspace'));
    check('异常 request_id 头体一致', ($r['headers']['x-request-id'] ?? '') === ($r['json']['request_id'] ?? null));

    // 9. CORS 预检
    $r = httpRequest('OPTIONS', $base . '/api/ping', null, [
        'Origin'                         => 'https://h5.example.com',
        'Access-Control-Request-Method'  => 'POST',
        'Access-Control-Request-Headers' => 'authorization,x-request-id',
    ]);
    check('CORS 预检状态', in_array($r['status'], [200, 204], true), 'status=' . $r['status']);
    check('CORS Allow-Origin', isset($r['headers']['access-control-allow-origin']));
    check('CORS Allow-Methods 含 POST', str_contains(strtoupper($r['headers']['access-control-allow-methods'] ?? ''), 'POST'));
    check('CORS Allow-Headers 含 Authorization', str_contains(strtolower($r['headers']['access-control-allow-headers'] ?? ''), 'authorization'));

    // 10. 普通请求带 CORS 与 Expose
    $r = httpRequest('GET', $base . '/health', null, ['Origin' => 'https://h5.example.com']);
    check('CORS 响应头存在', isset($r['headers']['access-control-allow-origin']));
    check('Expose X-Request-Id', str_contains(strtolower($r['headers']['access-control-expose-headers'] ?? ''), 'x-request-id'));
} catch (Throwable $e) {
    $failed++;
    echo '[FAIL] 验收脚本异常: ' . $e->getMessage() . PHP_EOL;
}

echo PHP_EOL . "验收汇总: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
