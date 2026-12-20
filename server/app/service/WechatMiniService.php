<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use think\facade\Log;

/**
 * 微信小程序 code2Session（jscode2session）。
 * 未配置 WECHAT_MINI_APPID/WECHAT_MINI_SECRET 时：
 * - 仅当 WECHAT_MINI_MOCK=true 且 APP_ENV !== 'production' 才允许 mock（固定 openid 并标记 mock=true）；
 * - 否则记错误日志并返回 500/50002（契约口径），不签发 JWT。
 */
class WechatMiniService
{
    public const MOCK_OPENID = 'mock_mp_weixin_openid';

    private string $appId;
    private string $secret;
    private bool $mockEnabled;
    private string $appEnv;

    public function __construct(
        ?string $appId = null,
        ?string $secret = null,
        ?bool $mockEnabled = null,
        ?string $appEnv = null
    ) {
        $this->appId = trim($appId ?? (string) env('WECHAT_MINI_APPID', ''));
        $this->secret = trim($secret ?? (string) env('WECHAT_MINI_SECRET', ''));
        if ($mockEnabled === null) {
            try {
                $mockEnabled = (bool) config('wechat.mock_enabled', false);
            } catch (\Throwable $e) {
                $mockEnabled = filter_var(env('WECHAT_MINI_MOCK', false), FILTER_VALIDATE_BOOL);
            }
        }
        $this->mockEnabled = $mockEnabled;
        $this->appEnv = strtolower(trim($appEnv ?? (string) env('APP_ENV', 'local')));
    }

    /**
     * @return array{openid: string, unionid: ?string, mock: bool}
     */
    public function code2Session(string $code): array
    {
        if ($this->appId === '' || $this->secret === '') {
            if (!$this->mockAllowed()) {
                Log::error('wechat mini login rejected: credentials missing and mock disabled (WECHAT_MINI_MOCK=false or production)');
                throw new BusinessException(500, 50002, '微信登录服务未配置');
            }
            Log::warning('wechat mini login running in mock mode (WECHAT_MINI_MOCK=true)');

            return [
                'openid'  => self::MOCK_OPENID,
                'unionid' => null,
                'mock'    => true,
            ];
        }

        $url = 'https://api.weixin.qq.com/sns/jscode2session?' . http_build_query([
            'appid'      => $this->appId,
            'secret'     => $this->secret,
            'js_code'    => $code,
            'grant_type' => 'authorization_code',
        ]);

        try {
            $raw = $this->httpGet($url);
        } catch (\Throwable $e) {
            Log::warning('wechat jscode2session request failed');
            throw new BusinessException(500, 50002, '微信登录上游异常');
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            Log::warning('wechat jscode2session invalid response');
            throw new BusinessException(500, 50002, '微信登录上游异常');
        }

        $errcode = isset($decoded['errcode']) ? (int) $decoded['errcode'] : 0;
        if ($errcode !== 0) {
            if (in_array($errcode, [40029, 40163], true)) {
                throw new BusinessException(422, 40001, '登录凭证无效或已使用');
            }
            Log::warning(sprintf('wechat jscode2session error errcode=%d', $errcode));
            throw new BusinessException(500, 50002, '微信登录上游异常');
        }

        $openid = isset($decoded['openid']) && is_string($decoded['openid']) ? trim($decoded['openid']) : '';
        if ($openid === '') {
            Log::warning('wechat jscode2session missing openid');
            throw new BusinessException(500, 50002, '微信登录上游异常');
        }
        $unionid = isset($decoded['unionid']) && is_string($decoded['unionid']) && trim($decoded['unionid']) !== ''
            ? trim($decoded['unionid'])
            : null;

        return [
            'openid'  => $openid,
            'unionid' => $unionid,
            'mock'    => false,
        ];
    }

    private function mockAllowed(): bool
    {
        if (!$this->mockEnabled) {
            return false;
        }

        return !in_array($this->appEnv, ['production', 'prod'], true);
    }

    private function httpGet(string $url): string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_HTTPGET        => true,
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body === false || $status < 200 || $status >= 300) {
                throw new \RuntimeException('wechat http error');
            }

            return (string) $body;
        }

        $context = stream_context_create([
            'http' => [
                'method'  => 'GET',
                'timeout' => 5,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            throw new \RuntimeException('wechat http error');
        }

        return (string) $body;
    }
}
