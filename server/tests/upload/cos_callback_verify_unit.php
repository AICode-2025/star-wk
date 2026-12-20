<?php
declare(strict_types=1);

/**
 * COS 回调 headObject 校验单测（假 SDK Result 对象，不连真实桶，无需数据库）。
 * 覆盖：成功 / 对象不存在 / 大小不符 / 校验和不符 / 缺元数据。
 * 用法：cd server && php tests/upload/cos_callback_verify_unit.php
 */

require __DIR__ . '/../../app/storage/CosObjectInspector.php';

use app\storage\CosObjectInspector;

$passed = 0;
$failed = 0;

function cosAssert(bool $cond, string $name, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "[PASS] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    } else {
        $failed++;
        echo "[FAIL] {$name}" . ($detail !== '' ? " — {$detail}" : '') . PHP_EOL;
    }
}

/** 模拟 GuzzleHttp\Command\Result：对象 + toArray()，不是数组。 */
class CosFakeResult
{
    private array $data;

    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function toArray(): array
    {
        return $this->data;
    }
}

class CosFakeNotFound extends RuntimeException
{
    public function getStatusCode(): int
    {
        return 404;
    }
}

class CosFakeClient
{
    private $result;
    private ?Throwable $error;

    public function __construct($result, ?Throwable $error = null)
    {
        $this->result = $result;
        $this->error = $error;
    }

    public function headObject(array $params)
    {
        if ($this->error !== null) {
            throw $this->error;
        }

        return $this->result;
    }
}

$config = [
    'region'     => 'ap-guangzhou',
    'bucket'     => 'test-bucket-1250000000',
    'secret_id'  => 'fake-id',
    'secret_key' => 'fake-key',
];
$key = 'uploads/2026/12/20/demo.pdf';
$sha256 = hash('sha256', 'hello-cos-object');
$size = 16;

// 1. 成功：ContentLength 与元数据 x-cos-meta-sha256 均一致
$inspector = new CosObjectInspector($config, new CosFakeClient(new CosFakeResult([
    'ContentLength' => $size,
    'Metadata'      => ['x-cos-meta-sha256' => $sha256],
])));
$result = $inspector->verify($key, $size, $sha256);
cosAssert(($result['ok'] ?? false) === true, '成功：大小与元数据 sha256 一致', json_encode($result) ?: '');

// 2. 对象不存在：按状态码 404 识别
$inspector = new CosObjectInspector($config, new CosFakeClient(null, new CosFakeNotFound('fake 404')));
$result = $inspector->verify($key, $size, $sha256);
cosAssert(
    ($result['ok'] ?? true) === false
        && ($result['reason'] ?? '') === 'object_missing'
        && ($result['http_status'] ?? 0) === 422
        && ($result['biz_code'] ?? 0) === 40001,
    '对象不存在：404 → object_missing 422/40001',
    json_encode($result) ?: ''
);

// 3. 大小不符
$inspector = new CosObjectInspector($config, new CosFakeClient(new CosFakeResult([
    'ContentLength' => $size + 1,
    'Metadata'      => ['x-cos-meta-sha256' => $sha256],
])));
$result = $inspector->verify($key, $size, $sha256);
cosAssert(
    ($result['ok'] ?? true) === false
        && ($result['reason'] ?? '') === 'size_mismatch'
        && ($result['field'] ?? '') === 'size_bytes',
    '大小不符：size_mismatch 422/40001',
    json_encode($result) ?: ''
);

// 4. 校验和不符
$inspector = new CosObjectInspector($config, new CosFakeClient(new CosFakeResult([
    'ContentLength' => $size,
    'Metadata'      => ['x-cos-meta-sha256' => hash('sha256', 'tampered-object')],
])));
$result = $inspector->verify($key, $size, $sha256);
cosAssert(
    ($result['ok'] ?? true) === false
        && ($result['reason'] ?? '') === 'checksum_mismatch'
        && ($result['field'] ?? '') === 'checksum_sha256',
    '校验和不符：checksum_mismatch 422/40001',
    json_encode($result) ?: ''
);

// 5. 缺元数据：拒绝，不下载原件
$inspector = new CosObjectInspector($config, new CosFakeClient(new CosFakeResult([
    'ContentLength' => $size,
    'Metadata'      => [],
])));
$result = $inspector->verify($key, $size, $sha256);
cosAssert(
    ($result['ok'] ?? true) === false
        && ($result['reason'] ?? '') === 'metadata_missing'
        && ($result['field'] ?? '') === 'checksum_sha256',
    '缺元数据：metadata_missing 422/40001（fail-closed）',
    json_encode($result) ?: ''
);

echo PHP_EOL . "cos_callback_verify_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
