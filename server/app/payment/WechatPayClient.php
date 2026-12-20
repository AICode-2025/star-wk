<?php
declare(strict_types=1);

namespace app\payment;

use app\exception\BusinessException;
use think\facade\Db;
use think\facade\Log;

/**
 * 微信支付 API v3 客户端（JSAPI + 微信公众号 JSAPI/MWEB / 回调验签解密 / 主动查单 / 账单下载）。
 * 凭据优先读环境变量（WECHAT_PAY_* / WECHAT_PAY_H5_*），缺失时回退 payment_config(provider=wechat, scene) + SecretStore；
 * 任一必要凭据缺失视为 mock 候选，仅当配置开关 PAYMENT_MOCK_ENABLED 开启时允许 mock（isMockAllowed），
 * 否则由 assertConfigUsable 抛 422/42209；H5 场景禁止回落小程序 AppID。
 * 私钥/API v3 Key/平台公钥只在本类内部使用，不写日志、不进响应。
 */
class WechatPayClient implements PaymentProvider
{
    public const PROVIDER = 'wechat';
    public const SCENE_MP = 'mp_weixin_jsapi';
    public const SCENE_H5_JSAPI = 'h5_weixin_jsapi';
    public const SCENE_H5_MWEB = 'h5_weixin_mweb';
    public const SCENES = [self::SCENE_MP, self::SCENE_H5_JSAPI, self::SCENE_H5_MWEB];

    private const API_BASE_DEFAULT = 'https://api.mch.weixin.qq.com';
    private const HEADER_SIGNATURE = 'Wechatpay-Signature';
    private const HEADER_TIMESTAMP = 'Wechatpay-Timestamp';
    private const HEADER_NONCE = 'Wechatpay-Nonce';
    private const HEADER_SERIAL = 'Wechatpay-Serial';
    private const HEADER_SIGNATURE_TYPE = 'Wechatpay-Signature-Type';
    private const TIMESTAMP_TOLERANCE = 300;

    /** @var array<string, mixed>|null */
    private ?array $config = null;
    private bool $dbLoaded = false;
    /** @var array<string, mixed>|null */
    private ?array $dbRow = null;
    private string $scene;

    /**
     * @param array<string, mixed>|null $overrides 测试注入用覆盖项（不得含真实生产密钥）
     * @param string $scene 微信支付场景（mp_weixin_jsapi / h5_weixin_jsapi / h5_weixin_mweb）
     */
    public function __construct(?array $overrides = null, string $scene = self::SCENE_MP)
    {
        if (!in_array($scene, self::SCENES, true)) {
            throw new BusinessException(422, 40002, '微信支付场景非法');
        }
        $this->scene = $scene;
        if ($overrides !== null) {
            $this->config = array_merge($this->loadConfig(), $overrides);
            $this->dbLoaded = true;
        }
    }

    public function provider(): string
    {
        return self::PROVIDER;
    }

    public function scene(): string
    {
        return $this->scene;
    }

    public function isH5(): bool
    {
        return $this->scene === self::SCENE_H5_JSAPI || $this->scene === self::SCENE_H5_MWEB;
    }

    public function isMockAllowed(): bool
    {
        $appEnv = strtolower(trim((string) env('APP_ENV', 'local')));
        if (in_array($appEnv, ['production', 'prod'], true)) {
            return false;
        }

        return (bool) config('payment.mock_enabled', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function config(): array
    {
        if ($this->config === null) {
            $this->config = $this->loadConfig();
        }

        return $this->config;
    }

    public function isMock(): bool
    {
        $c = $this->config();

        return $c['mch_id'] === ''
            || $c['serial_no'] === ''
            || $c['private_key'] === ''
            || $c['api_v3_key'] === ''
            || $c['app_id'] === '';
    }

    public function mchId(): string
    {
        return (string) $this->config()['mch_id'];
    }

    public function appId(): string
    {
        return (string) $this->config()['app_id'];
    }

    public function serialNo(): string
    {
        return (string) $this->config()['serial_no'];
    }

    public function notifyUrl(): string
    {
        return (string) $this->config()['notify_url'];
    }

    public function apiV3Key(): string
    {
        return (string) $this->config()['api_v3_key'];
    }

    public function hasPlatformVerifyKey(): bool
    {
        return $this->platformPublicKey() !== null;
    }

    /**
     * 若库内存在对应 provider+scene 支付配置，则校验启用状态与启用端（H5 场景要求 h5）；
     * 凭据缺失（mock 候选）时仅允许在显式 mock 开关开启下继续，否则抛 422/42209。
     */
    public function assertConfigUsable(): void
    {
        $row = $this->dbRow();
        $platform = $this->isH5() ? 'h5' : 'mp-weixin';
        if ($row !== null) {
            if ((int) ($row['is_enabled'] ?? 0) !== 1) {
                throw new BusinessException(422, 42209, '支付配置未启用');
            }
            $platforms = json_decode((string) ($row['enabled_platforms'] ?? '[]'), true);
            if (is_array($platforms) && $platforms !== [] && !in_array($platform, $platforms, true)) {
                throw new BusinessException(422, 42209, '支付配置未启用当前端');
            }
        }
        if ($this->isMock()) {
            if (!$this->isMockAllowed()) {
                throw new BusinessException(422, 42209, '支付配置缺失/未启用');
            }
            Log::warning(sprintf('wechat pay %s running in mock mode (PAYMENT_MOCK_ENABLED=true)', $this->scene));
        }
    }

    /**
     * JSAPI 统一下单，返回 prepay_id。
     */
    public function prepayJsapi(
        string $outTradeNo,
        int $amountCents,
        string $description,
        string $openid,
        string $timeExpire,
        string $notifyUrl
    ): string {
        if ($this->isMock()) {
            throw new BusinessException(500, 50002, '微信支付凭据未配置');
        }
        $c = $this->config();
        $payload = [
            'appid'        => (string) $c['app_id'],
            'mchid'        => (string) $c['mch_id'],
            'description'  => mb_substr($description !== '' ? $description : '星辰微库订单', 0, 127),
            'out_trade_no' => $outTradeNo,
            'time_expire'  => $timeExpire,
            'notify_url'   => $notifyUrl !== '' ? $notifyUrl : (string) $c['notify_url'],
            'amount'       => [
                'total'    => $amountCents,
                'currency' => 'CNY',
            ],
            'payer'        => [
                'openid' => $openid,
            ],
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new BusinessException(500, 50002, '微信支付预下单失败');
        }
        [$status, $responseBody] = $this->requestWithAuth('POST', '/v3/pay/transactions/jsapi', $body);
        $decoded = json_decode($responseBody, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            Log::error(sprintf(
                'wechat pay jsapi prepay failed http=%d code=%s',
                $status,
                is_array($decoded) ? (string) ($decoded['code'] ?? '') : ''
            ));
            throw new BusinessException(500, 50002, '微信支付预下单失败');
        }
        $prepayId = isset($decoded['prepay_id']) && is_string($decoded['prepay_id'])
            ? trim($decoded['prepay_id'])
            : '';
        if ($prepayId === '') {
            Log::error(sprintf('wechat pay jsapi prepay missing prepay_id http=%d', $status));
            throw new BusinessException(500, 50002, '微信支付预下单失败');
        }

        return $prepayId;
    }

    /**
     * H5 MWEB 统一下单（POST /v3/pay/transactions/h5），返回 h5_url。
     */
    public function prepayMweb(
        string $outTradeNo,
        int $amountCents,
        string $description,
        string $clientIp,
        string $timeExpire,
        string $notifyUrl
    ): string {
        if ($this->isMock()) {
            throw new BusinessException(500, 50002, '微信支付凭据未配置');
        }
        if ($amountCents <= 0) {
            throw new BusinessException(422, 42206, '订单金额或订单号不合法');
        }
        $c = $this->config();
        $payload = [
            'appid'        => (string) $c['app_id'],
            'mchid'        => (string) $c['mch_id'],
            'description'  => mb_substr($description !== '' ? $description : '星辰微库订单', 0, 127),
            'out_trade_no' => $outTradeNo,
            'time_expire'  => $timeExpire,
            'notify_url'   => $notifyUrl !== '' ? $notifyUrl : (string) $c['notify_url'],
            'amount'       => [
                'total'    => $amountCents,
                'currency' => 'CNY',
            ],
            'scene_info'   => [
                'payer_client_ip' => $clientIp !== '' ? $clientIp : '127.0.0.1',
                'h5_info'         => [
                    'type' => 'Wap',
                ],
            ],
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new BusinessException(500, 50002, '微信支付预下单失败');
        }
        [$status, $responseBody] = $this->requestWithAuth('POST', '/v3/pay/transactions/h5', $body);
        $decoded = json_decode($responseBody, true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            Log::error(sprintf(
                'wechat pay mweb prepay failed http=%d code=%s',
                $status,
                is_array($decoded) ? (string) ($decoded['code'] ?? '') : ''
            ));
            throw new BusinessException(500, 50002, '微信支付预下单失败');
        }
        $h5Url = isset($decoded['h5_url']) && is_string($decoded['h5_url'])
            ? trim($decoded['h5_url'])
            : '';
        if ($h5Url === '') {
            Log::error(sprintf('wechat pay mweb prepay missing h5_url http=%d', $status));
            throw new BusinessException(500, 50002, '微信支付预下单失败');
        }

        return $h5Url;
    }

    /**
     * 生成小程序 wx.requestPayment 参数（键名与微信官方一致）。
     *
     * @return array{appId: string, timeStamp: string, nonceStr: string, package: string, signType: string, paySign: string}
     */
    public function jsapiPayParams(string $appId, string $prepayId): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $package = 'prepay_id=' . $prepayId;
        $message = $appId . "\n" . $timestamp . "\n" . $nonce . "\n" . $package . "\n";
        $sign = $this->sign($message);
        if ($sign === '') {
            throw new BusinessException(500, 50002, '微信支付签名失败');
        }

        return [
            'appId'     => $appId,
            'timeStamp' => $timestamp,
            'nonceStr'  => $nonce,
            'package'   => $package,
            'signType'  => 'RSA',
            'paySign'   => $sign,
        ];
    }

    /**
     * 回调验签：Wechatpay-Signature/时间戳/随机串/序列号 + 平台公钥/证书校验 `TIMESTAMP\nNONCE\nBODY\n`。
     *
     * @param array<string, mixed> $headers
     */
    public function verifyNotifySignature(array $headers, string $rawBody): bool
    {
        $signature = $this->headerValue($headers, self::HEADER_SIGNATURE);
        $timestamp = $this->headerValue($headers, self::HEADER_TIMESTAMP);
        $nonce = $this->headerValue($headers, self::HEADER_NONCE);
        $serial = $this->headerValue($headers, self::HEADER_SERIAL);
        $signatureType = $this->headerValue($headers, self::HEADER_SIGNATURE_TYPE);

        if ($signature === '' || $timestamp === '' || $nonce === '' || $serial === '') {
            return false;
        }
        if (preg_match('/^\d+$/', $timestamp) !== 1) {
            return false;
        }
        if (abs(time() - (int) $timestamp) > self::TIMESTAMP_TOLERANCE) {
            return false;
        }
        if ($signatureType !== '') {
            $type = strtoupper(trim($signatureType));
            if (!in_array($type, ['WECHATPAY2-SHA256-RSA2048', 'WECHATPAY2-SHA256-ECDSA'], true)) {
                return false;
            }
        }
        $configuredSerial = (string) ($this->config()['platform_serial'] ?? '');
        if ($configuredSerial !== '' && $serial !== $configuredSerial) {
            return false;
        }
        $publicKey = $this->platformPublicKey();
        if ($publicKey === null) {
            return false;
        }
        $rawSignature = base64_decode($signature, true);
        if ($rawSignature === false) {
            return false;
        }
        $message = $timestamp . "\n" . $nonce . "\n" . $rawBody . "\n";
        $verified = @openssl_verify($message, $rawSignature, $publicKey, OPENSSL_ALGO_SHA256);

        return $verified === 1;
    }

    /**
     * 解密回调 resource（AES-256-GCM，密文末尾 16 字节为 tag）。
     *
     * @param array<string, mixed> $resource
     * @return array<string, mixed>|null
     */
    public function decryptNotifyResource(array $resource): ?array
    {
        $algorithm = (string) ($resource['algorithm'] ?? '');
        if ($algorithm !== 'AEAD_AES_256_GCM') {
            return null;
        }
        $ciphertext = (string) ($resource['ciphertext'] ?? '');
        $nonce = (string) ($resource['nonce'] ?? '');
        $associatedData = (string) ($resource['associated_data'] ?? '');
        $key = $this->apiV3Key();
        if (strlen($key) !== 32 || $ciphertext === '' || $nonce === '') {
            return null;
        }
        $raw = base64_decode($ciphertext, true);
        if ($raw === false || strlen($raw) <= 16) {
            return null;
        }
        $tag = substr($raw, -16);
        $data = substr($raw, 0, -16);
        $plain = @openssl_decrypt($data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $associatedData);
        if ($plain === false) {
            return null;
        }
        $decoded = json_decode($plain, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * 按 out_trade_no 主动查单；缺少凭据时返回 mock 结果（不改本地状态）。
     *
     * @return array<string, mixed>
     */
    public function queryByOutTradeNo(string $outTradeNo): array
    {
        if ($this->isMock()) {
            return [
                'mock'           => true,
                'found'          => false,
                'trade_state'    => null,
                'transaction_id' => '',
                'amount_cents'   => null,
                'currency'       => null,
                'mchid'          => '',
                'appid'          => '',
                'success_time'   => null,
            ];
        }
        $c = $this->config();
        $path = '/v3/pay/transactions/out-trade-no/' . rawurlencode($outTradeNo)
            . '?mchid=' . rawurlencode((string) $c['mch_id']);
        [$status, $responseBody] = $this->requestWithAuth('GET', $path, '');
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        $code = (string) ($decoded['code'] ?? '');
        if ($status === 404 || $code === 'ORDERNOTEXIST') {
            return [
                'mock'           => false,
                'found'          => false,
                'trade_state'    => null,
                'transaction_id' => '',
                'amount_cents'   => null,
                'currency'       => null,
                'mchid'          => '',
                'appid'          => '',
                'success_time'   => null,
            ];
        }
        if ($status < 200 || $status >= 300) {
            Log::warning(sprintf('wechat pay query failed http=%d code=%s', $status, $code));
            throw new BusinessException(500, 50002, '微信支付查单失败');
        }

        return [
            'mock'           => false,
            'found'          => true,
            'trade_state'    => isset($decoded['trade_state']) ? (string) $decoded['trade_state'] : null,
            'transaction_id' => isset($decoded['transaction_id']) ? (string) $decoded['transaction_id'] : '',
            'amount_cents'   => isset($decoded['amount']['total']) ? (int) $decoded['amount']['total'] : null,
            'currency'       => isset($decoded['amount']['currency']) ? (string) $decoded['amount']['currency'] : null,
            'mchid'          => isset($decoded['mchid']) ? (string) $decoded['mchid'] : '',
            'appid'          => isset($decoded['appid']) ? (string) $decoded['appid'] : '',
            'success_time'   => isset($decoded['success_time']) ? (string) $decoded['success_time'] : null,
        ];
    }

    /**
     * 下载指定自然日交易账单 CSV（先申请 download_url，再下载并校验 hash_value）。
     */
    public function fetchTradeBillCsv(string $bizDate): string
    {
        if ($this->isMock()) {
            return '';
        }
        $path = '/v3/bill/tradebill?bill_date=' . rawurlencode($bizDate) . '&bill_type=ALL';
        [$status, $responseBody] = $this->requestWithAuth('GET', $path, '');
        $decoded = json_decode($responseBody, true);
        if (!is_array($decoded)) {
            $decoded = [];
        }
        if ($status < 200 || $status >= 300) {
            $code = (string) ($decoded['code'] ?? '');
            if ($code === 'NO_STATEMENT_EXIST') {
                return '';
            }
            Log::warning(sprintf('wechat bill tradebill failed http=%d code=%s', $status, $code));
            throw new BusinessException(500, 50002, '微信账单获取失败');
        }
        $downloadUrl = (string) ($decoded['download_url'] ?? '');
        if ($downloadUrl === '') {
            Log::warning('wechat bill tradebill missing download_url');
            throw new BusinessException(500, 50002, '微信账单获取失败');
        }
        [$downloadStatus, $csv] = $this->httpRequest('GET', $downloadUrl, [], null, true);
        if ($downloadStatus < 200 || $downloadStatus >= 300) {
            Log::warning(sprintf('wechat bill download failed http=%d', $downloadStatus));
            throw new BusinessException(500, 50002, '微信账单下载失败');
        }
        $hashValue = (string) ($decoded['hash_value'] ?? '');
        $hashType = strtoupper((string) ($decoded['hash_type'] ?? 'SHA1'));
        if ($hashValue !== '') {
            $algo = $hashType === 'SHA256' ? 'sha256' : ($hashType === 'MD5' ? 'md5' : 'sha1');
            $calculated = hash($algo, $csv);
            if (!hash_equals(strtolower($hashValue), strtolower($calculated))) {
                Log::warning('wechat bill hash mismatch');
                throw new BusinessException(500, 50002, '微信账单校验失败');
            }
        }

        return $csv;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        $row = $this->dbRow();
        $secrets = [];
        if ($row !== null && (string) ($row['secret_ref'] ?? '') !== '') {
            try {
                $secrets = SecretStoreFactory::make()->get((string) $row['secret_ref']);
            } catch (\Throwable $e) {
                $secrets = [];
            }
        }
        $privateKeyRaw = $this->envString('WECHAT_PAY_PRIVATE_KEY');
        if ($privateKeyRaw === '') {
            $privateKeyRaw = $this->envString('WECHAT_PAY_PRIVATE_KEY_PATH');
        }
        if ($privateKeyRaw === '') {
            $privateKeyRaw = (string) ($secrets['private_key_pem'] ?? '');
        }
        $apiV3Key = $this->envString('WECHAT_PAY_API_V3_KEY');
        if ($apiV3Key === '') {
            $apiV3Key = (string) ($secrets['api_v3_key'] ?? '');
        }
        $platformRaw = $this->envString('WECHAT_PAY_PLATFORM_PUBLIC_KEY');
        if ($platformRaw === '') {
            $platformRaw = $this->envString('WECHAT_PAY_PLATFORM_PUBLIC_KEY_PATH');
        }
        if ($platformRaw === '') {
            $platformRaw = $this->envString('WECHAT_PAY_PLATFORM_CERT');
        }
        if ($platformRaw === '') {
            $platformRaw = $this->envString('WECHAT_PAY_PLATFORM_CERT_PATH');
        }
        $notifyUrl = $this->isH5() ? $this->envString('WECHAT_PAY_H5_NOTIFY_URL') : '';
        if ($notifyUrl === '') {
            $notifyUrl = $this->envString('WECHAT_PAY_NOTIFY_URL');
        }
        if ($notifyUrl === '' && $row !== null) {
            $notifyUrl = (string) ($row['notify_url'] ?? '');
        }
        if ($notifyUrl === '') {
            $notifyUrl = rtrim($this->envString('APP_URL'), '/') . '/api/payments/wechat/notify';
        }
        $rowAppId = (string) ($row['app_id'] ?? '');
        // H5 场景必须使用服务号 AppID（环境变量或 payment_config 行），禁止回落小程序 AppID
        if ($this->isH5()) {
            $appId = $this->envString('WECHAT_PAY_H5_APPID');
            if ($appId === '') {
                $appId = $rowAppId;
            }
        } else {
            $appId = $this->envString('WECHAT_PAY_APPID');
            if ($appId === '') {
                $appId = $rowAppId;
            }
        }
        $mchId = $this->isH5() ? $this->envString('WECHAT_PAY_H5_MCHID') : '';
        if ($mchId === '') {
            $mchId = $this->envString('WECHAT_PAY_MCHID');
        }
        if ($mchId === '') {
            $mchId = (string) ($row['mch_id'] ?? '');
        }

        return [
            'mch_id'         => $mchId,
            'app_id'         => $appId,
            'serial_no'      => $this->resolveSerial($row),
            'private_key'    => $this->resolvePem($privateKeyRaw),
            'api_v3_key'     => $apiV3Key,
            'notify_url'     => $notifyUrl,
            'platform_key'   => $this->resolvePem($platformRaw),
            'platform_serial'=> $this->envString('WECHAT_PAY_PLATFORM_SERIAL'),
            'api_base'       => $this->envString('WECHAT_PAY_API_BASE') !== ''
                ? rtrim($this->envString('WECHAT_PAY_API_BASE'), '/')
                : self::API_BASE_DEFAULT,
        ];
    }

    /**
     * @param array<string, mixed>|null $row
     */
    private function resolveSerial(?array $row): string
    {
        $serial = $this->envString('WECHAT_PAY_SERIAL_NO');
        if ($serial === '') {
            $serial = $this->envString('WECHAT_PAY_CERT_SERIAL');
        }
        if ($serial === '' && $row !== null) {
            $serial = (string) ($row['cert_serial'] ?? '');
        }

        return $serial;
    }

    /**
     * 私钥/公钥/证书：支持直接 PEM 字符串或文件路径（相对项目根或绝对路径）。
     */
    private function resolvePem(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (str_contains($raw, '-----BEGIN')) {
            return $raw;
        }
        $candidates = [$raw];
        if (!str_starts_with($raw, '/')) {
            $candidates[] = root_path($raw);
        }
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $content = @file_get_contents($path);
                if ($content !== false && trim($content) !== '') {
                    return $content;
                }
            }
        }

        return '';
    }

    private function platformPublicKey(): mixed
    {
        $pem = (string) ($this->config()['platform_key'] ?? '');
        if ($pem === '') {
            return null;
        }
        if (str_contains($pem, 'CERTIFICATE')) {
            $cert = @openssl_x509_read($pem);
            if ($cert === false) {
                return null;
            }
            $key = @openssl_pkey_get_public($cert);

            return $key === false ? null : $key;
        }
        $key = @openssl_pkey_get_public($pem);

        return $key === false ? null : $key;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dbRow(): ?array
    {
        if ($this->dbLoaded) {
            return $this->dbRow;
        }
        $this->dbLoaded = true;
        try {
            $row = Db::table('payment_config')
                ->where('provider', 'wechat')
                ->where('scene', $this->scene)
                ->find();
            $this->dbRow = is_array($row) ? $row : null;
        } catch (\Throwable $e) {
            $this->dbRow = null;
        }

        return $this->dbRow;
    }

    private function envString(string $key): string
    {
        $value = env($key, '');
        if (is_string($value)) {
            return trim($value);
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }

    private function sign(string $message): string
    {
        $privateKey = (string) $this->config()['private_key'];
        if ($privateKey === '') {
            return '';
        }
        $key = @openssl_pkey_get_private($privateKey);
        if ($key === false) {
            return '';
        }
        $signature = '';
        $ok = @openssl_sign($message, $signature, $key, OPENSSL_ALGO_SHA256);
        if (!$ok) {
            return '';
        }

        return base64_encode($signature);
    }

    private function buildAuthorization(string $method, string $pathWithQuery, string $body): string
    {
        $c = $this->config();
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $message = strtoupper($method) . "\n" . $pathWithQuery . "\n" . $timestamp . "\n" . $nonce . "\n" . $body . "\n";
        $signature = $this->sign($message);
        if ($signature === '') {
            throw new BusinessException(500, 50002, '微信支付请求签名失败');
        }

        return sprintf(
            'WECHATPAY2-SHA256-RSA2048 mchid="%s",nonce_str="%s",timestamp="%s",serial_no="%s",signature="%s"',
            (string) $c['mch_id'],
            $nonce,
            $timestamp,
            (string) $c['serial_no'],
            $signature
        );
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function requestWithAuth(string $method, string $pathWithQuery, string $body): array
    {
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: star-wk-server/1.0',
            'Authorization: ' . $this->buildAuthorization($method, $pathWithQuery, $body),
        ];
        $url = (string) $this->config()['api_base'] . $pathWithQuery;

        return $this->httpRequest($method, $url, $headers, strtoupper($method) === 'GET' ? null : $body, false);
    }

    /**
     * @param string[] $headers
     * @return array{0: int, 1: string}
     */
    private function httpRequest(string $method, string $url, array $headers, ?string $body, bool $follow): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => strtoupper($method),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_FOLLOWLOCATION => $follow,
            ];
            if ($body !== null) {
                $options[CURLOPT_POSTFIELDS] = $body;
            }
            curl_setopt_array($ch, $options);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($response === false || $status === 0) {
                Log::warning('wechat pay http request failed: ' . $error);
                throw new BusinessException(500, 50002, '微信支付上游异常');
            }

            return [$status, (string) $response];
        }

        $contextOptions = [
            'http' => [
                'method'        => strtoupper($method),
                'header'        => implode("\r\n", $headers),
                'timeout'       => 15,
                'ignore_errors' => true,
            ],
        ];
        if ($body !== null) {
            $contextOptions['http']['content'] = $body;
        }
        $response = @file_get_contents($url, false, stream_context_create($contextOptions));
        $status = 0;
        if (isset($http_response_header[0]) && preg_match('#HTTP/\S+\s+(\d+)#', (string) $http_response_header[0], $m) === 1) {
            $status = (int) $m[1];
        }
        if ($response === false || $status === 0) {
            Log::warning('wechat pay http request failed (stream)');
            throw new BusinessException(500, 50002, '微信支付上游异常');
        }

        return [$status, (string) $response];
    }

    /**
     * @param array<string, mixed> $headers
     */
    private function headerValue(array $headers, string $name): string
    {
        $needle = str_replace('_', '-', strtolower($name));
        foreach ($headers as $key => $value) {
            $normalizedKey = str_replace('_', '-', strtolower((string) $key));
            if ($normalizedKey !== $needle) {
                continue;
            }
            if (is_array($value)) {
                $first = reset($value);

                return is_scalar($first) ? trim((string) $first) : '';
            }

            return is_scalar($value) ? trim((string) $value) : '';
        }

        return '';
    }
}
