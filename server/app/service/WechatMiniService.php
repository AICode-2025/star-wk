<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use think\facade\Log;

/**
 * 微信小程序 code2Session（jscode2session）。
 * 未配置 WECHAT_MINI_APPID/WECHAT_MINI_SECRET 时进入 mock 模式：固定 openid 并标记 mock=true。
 */
class WechatMiniService
{
    public const MOCK_OPENID = 'mock_mp_weixin_openid';

    private string $appId;
    private string $secret;

    public function __construct(?string $appId = null, ?string $secret = null)
    {
        $this->appId = trim($appId ?? (string) env('WECHAT_MINI_APPID', ''));
        $this->secret = trim($secret ?? (string) env('WECHAT_MINI_SECRET', ''));
    }

    /**
     * @return array{openid: string, unionid: ?string, mock: bool}
     */
    public function code2Session(string $code): array
    {
        if ($this->appId === '' || $this->secret === '') {
            Log::warning('wechat mini login running in mock mode (credentials not configured)');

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
