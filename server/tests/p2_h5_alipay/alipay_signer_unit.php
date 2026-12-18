<?php
declare(strict_types=1);

/**
 * AlipaySigner 单元测试（纯 PHP + openssl，不依赖框架/数据库）。
 * 使用测试时临时生成的 RSA 2048 密钥对，不包含任何真实密钥。
 * 用法：php server/tests/p2_h5_alipay/alipay_signer_unit.php
 */

require_once dirname(__DIR__, 2) . '/app/payment/AlipaySigner.php';

use app\payment\AlipaySigner;

$passed = 0;
$failed = 0;

function asAssert(bool $cond, string $name, string $detail = ''): void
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

$res = openssl_pkey_new([
    'private_key_bits' => 2048,
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
]);
if ($res === false) {
    echo "[SKIP] openssl 无法生成测试密钥对" . PHP_EOL;
    exit(2);
}
openssl_pkey_export($res, $privatePem);
$details = openssl_pkey_get_details($res);
$publicPem = (string) ($details['key'] ?? '');
asAssert(str_contains($privatePem, 'PRIVATE KEY') && str_contains($publicPem, 'PUBLIC KEY'), '临时生成测试 RSA 密钥对');

// 待签串：按 key 升序，排除 sign/sign_type 与空值
$params = [
    'app_id'      => '2021000000000000',
    'method'      => 'alipay.trade.wap.pay',
    'sign'        => 'should-be-removed',
    'sign_type'   => 'RSA2',
    'empty'       => '',
    'biz_content' => '{"out_trade_no":"T1","total_amount":"12.34"}',
    'charset'     => 'utf-8',
];
$content = AlipaySigner::signContent($params);
$expected = 'app_id=2021000000000000&biz_content={"out_trade_no":"T1","total_amount":"12.34"}&charset=utf-8&method=alipay.trade.wap.pay';
asAssert($content === $expected, 'signContent 排序并排除 sign/sign_type/空值', $content);

$signature = AlipaySigner::rsa2Sign($content, $privatePem);
asAssert($signature !== '' && base64_decode($signature, true) !== false, 'rsa2Sign 输出 base64 签名');
asAssert(AlipaySigner::rsa2Verify($content, $signature, $publicPem), 'rsa2Verify 正确签名通过');
asAssert(!AlipaySigner::rsa2Verify($content . 'x', $signature, $publicPem), 'rsa2Verify 篡改内容失败');
asAssert(!AlipaySigner::rsa2Verify($content, base64_encode('bad'), $publicPem), 'rsa2Verify 非法签名失败');
asAssert(!AlipaySigner::rsa2Verify($content, $signature, 'not-a-key'), 'rsa2Verify 非法公钥失败');
asAssert(AlipaySigner::rsa2Sign('', $privatePem) === '', '空内容不签名');
asAssert(AlipaySigner::rsa2Sign($content, 'not-a-key') === '', '非法私钥不签名');

echo PHP_EOL . "alipay_signer_unit: {$passed} passed, {$failed} failed" . PHP_EOL;
exit($failed === 0 ? 0 : 1);
