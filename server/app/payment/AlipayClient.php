<?php
declare(strict_types=1);

namespace app\payment;

use app\exception\BusinessException;
use think\facade\Db;
use think\facade\Log;

/**
 * 支付宝开放平台客户端（手机网站支付 alipay.trade.wap.pay / 异步通知验签 / 主动查单 alipay.trade.query）。
 * 凭据优先读环境变量（ALIPAY_*），缺失时回退 payment_config + SecretStore；
 * 任一必要凭据缺失视为 mock 候选，仅当配置开关 PAYMENT_MOCK_ENABLED 开启时允许 mock，
 * 否则抛 422/42209（生产禁止静默 mock）。
 * 应用私钥/支付宝公钥只在本类内部使用，不写日志、不进响应。
 */
class AlipayClient implements PaymentProvider
{
    public const PROVIDER = 'alipay';
    public const SCENE = 'h5_alipay_wap';
    private const GATEWAY_DEFAULT = 'https://openapi.alipay.com/gateway.do';

    /** @var array<string, mixed>|null */
    private ?array $config = null;
    private bool $dbLoaded = false;
    /** @var array<string, mixed>|null */
    private ?array $dbRow = null;

    /**
     * @param array<string, mixed>|null $overrides 测试注入用覆盖项（不得含真实生产密钥）
     */
    public function __construct(?array $overrides = null)
    {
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
        return self::SCENE;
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

        return $c['app_id'] === '' || $c['private_key'] === '' || $c['public_key'] === '';
    }

    public function isMockAllowed(): bool
    {
        $appEnv = strtolower(trim((string) env('APP_ENV', 'local')));
        if (in_array($appEnv, ['production', 'prod'], true)) {
            return false;
        }

        return (bool) config('payment.mock_enabled', false);
    }

    public function appId(): string
    {
        return (string) $this->config()['app_id'];
    }

    public function notifyUrl(): string
    {
        return (string) $this->config()['notify_url'];
    }

    public function gateway(): string
    {
        return (string) $this->config()['gateway'];
    }

    public function assertConfigUsable(): void
    {
        $row = $this->dbRow();
        if ($row !== null) {
            if ((int) ($row['is_enabled'] ?? 0) !== 1) {
                throw new BusinessException(422, 42209, '支付配置未启用');
            }
            $platforms = json_decode((string) ($row['enabled_platforms'] ?? '[]'), true);
            if (is_array($platforms) && $platforms !== [] && !in_array('h5', $platforms, true)) {
                throw new BusinessException(422, 42209, '支付配置未启用当前端');
            }
        }
        if ($this->isMock() && !$this->isMockAllowed()) {
            throw new BusinessException(422, 42209, '支付配置缺失/未启用');
        }
    }

    /**
     * 生成 alipay.trade.wap.pay 签名跳转地址（GET 方式携带完整参数）。
     * total_amount 由订单整数分精确转元字符串，禁止浮点。
     */
    public function buildWapPayUrl(
        string $outTradeNo,
        int $amountCents,
        string $subject,
        string $timeExpire,
        string $notifyUrl,
        string $returnUrl = ''
    ): string {
        if ($this->isMock()) {
            throw new BusinessException(500, 50002, '支付宝支付凭据未配置');
        }
        if ($outTradeNo === '' || $amountCents <= 0) {
            throw new BusinessException(422, 42206, '订单金额或订单号不合法');
        }
        $c = $this->config();
        $biz = [
            'out_trade_no' => $outTradeNo,
            'total_amount' => PaymentAmount::yuanFromCents($amountCents),
            'subject'      => mb_substr($subject !== '' ? $subject : '星辰微库订单', 0, 127),
            'product_code' => 'QUICK_WAP_WAY',
        ];
        $expireTs = strtotime($timeExpire);
        if ($expireTs !== false) {
            $biz['time_expire'] = date('Y-m-d H:i:s', $expireTs);
        }
        $bizJson = json_encode($biz, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($bizJson === false) {
            throw new BusinessException(500, 50002, '支付宝预下单失败');
        }
        $params = [
            'app_id'      => (string) $c['app_id'],
            'method'      => 'alipay.trade.wap.pay',
            'format'      => 'JSON',
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'notify_url'  => $notifyUrl !== '' ? $notifyUrl : (string) $c['notify_url'],
            'biz_content' => $bizJson,
        ];
        if ($returnUrl !== '') {
            $params['return_url'] = $returnUrl;
        }
        $signature = AlipaySigner::rsa2Sign(AlipaySigner::signContent($params), (string) $c['private_key']);
        if ($signature === '') {
            throw new BusinessException(500, 50002, '支付宝预下单签名失败');
        }
        $params['sign'] = $signature;
        $gateway = (string) $c['gateway'];

        return $gateway . (str_contains($gateway, '?') ? '&' : '?')
            . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * 支付宝异步通知 RSA2 验签（仅校验签名；业务字段由 PaymentService 校验）。
     *
     * @param array<string, mixed> $params
     */
    public function verifyNotify(array $params): bool
    {
        $signType = strtoupper(trim((string) ($params['sign_type'] ?? '')));
        $sign = trim((string) ($params['sign'] ?? ''));
        if ($signType !== 'RSA2' || $sign === '') {
            return false;
        }
        $publicKey = (string) ($this->config()['public_key'] ?? '');
        if ($publicKey === '') {
            return false;
        }

        return AlipaySigner::rsa2Verify(AlipaySigner::signContent($params), $sign, $publicKey);
    }

    /**
     * 按 out_trade_no 调用 alipay.trade.query；缺少凭据时返回 mock 结果（不改本地状态）。
     *
     * @return array<string, mixed>
     */
    public function queryByOutTradeNo(string $outTradeNo): array
    {
        if ($this->isMock()) {
            return [
                'mock'           => true,
                'found'          => false,
                'trade_status'   => null,
                'transaction_id' => '',
                'amount_cents'   => null,
                'currency'       => null,
                'app_id'         => '',
                'success_time'   => null,
            ];
        }
        $c = $this->config();
        $bizJson = json_encode(['out_trade_no' => $outTradeNo], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($bizJson === false) {
            throw new BusinessException(500, 50002, '支付宝查单失败');
        }
        $params = [
            'app_id'      => (string) $c['app_id'],
            'method'      => 'alipay.trade.query',
            'format'      => 'JSON',
            'charset'     => 'utf-8',
            'sign_type'   => 'RSA2',
            'timestamp'   => date('Y-m-d H:i:s'),
            'version'     => '1.0',
            'biz_content' => $bizJson,
        ];
        $signature = AlipaySigner::rsa2Sign(AlipaySigner::signContent($params), (string) $c['private_key']);
        if ($signature === '') {
            throw new BusinessException(500, 50002, '支付宝查单签名失败');
        }
        $params['sign'] = $signature;
        $form = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        [$status, $responseBody] = $this->httpRequest(
            'POST',
            (string) $c['gateway'],
            ['Content-Type: application/x-www-form-urlencoded;charset=utf-8', 'Accept: application/json'],
            $form
        );
        $decoded = json_decode($responseBody, true);
        $payload = is_array($decoded) && isset($decoded['alipay_trade_query_response']) && is_array($decoded['alipay_trade_query_response'])
            ? $decoded['alipay_trade_query_response']
            : null;
        if ($payload === null) {
            Log::warning(sprintf('alipay query failed http=%d invalid body', $status));
            throw new BusinessException(500, 50002, '支付宝查单失败');
        }
        $code = (string) ($payload['code'] ?? '');
        $subCode = (string) ($payload['sub_code'] ?? '');
        if ($code === '40004' && $subCode === 'ACQ.TRADE_NOT_EXIST') {
            return [
                'mock'           => false,
                'found'          => false,
                'trade_status'   => null,
                'transaction_id' => '',
                'amount_cents'   => null,
                'currency'       => null,
                'app_id'         => '',
                'success_time'   => null,
            ];
        }
        if ($code !== '10000') {
            Log::warning(sprintf('alipay query business error http=%d code=%s sub_code=%s', $status, $code, $subCode));
            throw new BusinessException(500, 50002, '支付宝查单失败');
        }
        $totalAmount = isset($payload['total_amount']) ? (string) $payload['total_amount'] : '';
        $amountCents = $totalAmount !== '' ? PaymentAmount::yuanToCents($totalAmount) : null;

        return [
            'mock'           => false,
            'found'          => true,
            'trade_status'   => isset($payload['trade_status']) ? (string) $payload['trade_status'] : null,
            'transaction_id' => isset($payload['trade_no']) ? (string) $payload['trade_no'] : '',
            'amount_cents'   => $amountCents,
            'currency'       => 'CNY',
            'app_id'         => (string) $this->config()['app_id'],
            'success_time'   => isset($payload['gmt_payment']) ? (string) $payload['gmt_payment'] : null,
        ];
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
        $privateRaw = $this->envString('ALIPAY_PRIVATE_KEY');
        if ($privateRaw === '') {
            $privateRaw = $this->envString('ALIPAY_PRIVATE_KEY_PATH');
        }
        if ($privateRaw === '') {
            $privateRaw = (string) ($secrets['private_key_pem'] ?? '');
        }
        $publicRaw = $this->envString('ALIPAY_PUBLIC_KEY');
        if ($publicRaw === '') {
            $publicRaw = $this->envString('ALIPAY_PUBLIC_KEY_PATH');
        }
        if ($publicRaw === '') {
            $publicRaw = (string) ($secrets['alipay_public_key_pem'] ?? '');
        }
        $notifyUrl = $this->envString('ALIPAY_NOTIFY_URL');
        if ($notifyUrl === '' && $row !== null) {
            $notifyUrl = (string) ($row['notify_url'] ?? '');
        }
        if ($notifyUrl === '') {
            $notifyUrl = rtrim($this->envString('APP_URL'), '/') . '/api/payments/alipay/notify';
        }
        $gateway = $this->envString('ALIPAY_GATEWAY');

        return [
            'app_id'      => $this->envString('ALIPAY_APP_ID') !== ''
                ? $this->envString('ALIPAY_APP_ID')
                : (string) ($row['app_id'] ?? ''),
            'private_key' => $this->resolvePem($privateRaw),
            'public_key'  => $this->resolvePem($publicRaw),
            'notify_url'  => $notifyUrl,
            'gateway'     => $gateway !== '' ? $gateway : self::GATEWAY_DEFAULT,
            'seller_id'   => $this->envString('ALIPAY_SELLER_ID'),
        ];
    }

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
                ->where('provider', self::PROVIDER)
                ->where('scene', self::SCENE)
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

    /**
     * @param string[] $headers
     * @return array{0: int, 1: string}
     */
    private function httpRequest(string $method, string $url, array $headers, string $body): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST  => strtoupper($method),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_POSTFIELDS     => $body,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 15,
            ]);
            $response = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            if ($response === false || $status === 0) {
                Log::warning('alipay http request failed: ' . $error);
                throw new BusinessException(500, 50002, '支付宝上游异常');
            }

            return [$status, (string) $response];
        }
        $context = stream_context_create([
            'http' => [
                'method'        => strtoupper($method),
                'header'        => implode("\r\n", $headers),
                'content'       => $body,
                'timeout'       => 15,
                'ignore_errors' => true,
            ],
        ]);
        $response = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        if (isset($responseHeaders[0]) && preg_match('#HTTP/\S+\s+(\d+)#', (string) $responseHeaders[0], $m) === 1) {
            $status = (int) $m[1];
        }
        if ($response === false || $status === 0) {
            Log::warning('alipay http request failed (stream)');
            throw new BusinessException(500, 50002, '支付宝上游异常');
        }

        return [$status, (string) $response];
    }
}
