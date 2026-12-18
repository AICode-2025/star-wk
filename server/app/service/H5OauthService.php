<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * H5 微信网页授权登录（openapi.yaml）。
 * - authorize：生成一次性 state（默认 600s，使用即删，存 file/redis cache）并返回微信官方授权地址；
 * - callback：校验 state → code 换 openid/unionid/userinfo → 按 unionid 优先、openid 分端 upsert user_auth(platform=h5) → 30 天 JWT；
 * - state/code 失败 422/42211，上游异常 500/50002；凭据仅来自 env 占位，mock 必须显式开启；
 * - 不返回/不落盘 openid、unionid、AppSecret、access_token；写审计 auth.h5_oauth。
 */
class H5OauthService
{
    public const PLATFORM_H5 = 'h5';
    public const MOCK_OPENID = 'mock_h5_weixin_openid';
    public const SCOPE = 'snsapi_userinfo';
    public const AUTHORIZE_URL = 'https://open.weixin.qq.com/connect/oauth2/authorize';
    public const API_BASE = 'https://api.weixin.qq.com';
    private const STATE_PREFIX = 'oauth:h5:state:';
    private const STATE_TTL_DEFAULT = 600;
    private const STATE_TTL_MIN = 60;
    private const STATE_TTL_MAX = 1800;

    /** @var array<string, mixed> */
    private array $config;
    /** @var callable(string): string|null */
    private $httpGet;
    private ?object $cache;

    /**
     * @param array<string, mixed>|null $config
     * @param callable(string): string|null $httpGet 便于测试注入 HTTP 替身
     * @param object|null $cache 便于测试注入缓存（需 get/set/delete）
     */
    public function __construct(?array $config = null, ?callable $httpGet = null, ?object $cache = null)
    {
        $this->config = $config ?? $this->loadConfig();
        $this->httpGet = $httpGet;
        $this->cache = $cache;
    }

    /**
     * @return array{authorize_url: string, state: string, scope: string, expires_at: string, expires_in: int}
     */
    public function authorize(): array
    {
        $appId = trim((string) ($this->config['app_id'] ?? ''));
        $redirectUri = trim((string) ($this->config['redirect_uri'] ?? ''));
        $secret = trim((string) ($this->config['app_secret'] ?? ''));
        $mock = $this->isMock();
        if (!$mock && ($appId === '' || $secret === '' || $redirectUri === '')) {
            Log::error('h5 oauth config missing: configure WECHAT_OAUTH_APPID/WECHAT_OAUTH_SECRET/WECHAT_OAUTH_REDIRECT_URI');
            throw new BusinessException(500, 50002, '微信 H5 授权未配置');
        }
        if ($mock) {
            if ($appId === '') {
                $appId = 'mock_oauth_appid';
            }
            if ($redirectUri === '') {
                $redirectUri = rtrim((string) ($this->config['app_url'] ?? 'http://127.0.0.1'), '/')
                    . '/h5/oauth-callback';
            }
        }

        $ttl = $this->stateTtl();
        $now = time();
        $state = bin2hex(random_bytes(24));
        $key = self::STATE_PREFIX . hash('sha256', $state);
        $stored = $this->store()->set($key, [
            'platform'   => self::PLATFORM_H5,
            'app_id'     => $appId,
            'created_at' => $now,
        ], $ttl);
        if ($stored === false) {
            Log::error('h5 oauth state cache write failed');
            throw new BusinessException(500, 50002, '微信 H5 授权暂不可用');
        }

        $authorizeBase = trim((string) ($this->config['authorize_url'] ?? '')) ?: self::AUTHORIZE_URL;
        $query = http_build_query([
            'appid'         => $appId,
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => self::SCOPE,
            'state'         => $state,
        ]);

        return [
            'authorize_url' => $authorizeBase . '?' . $query . '#wechat_redirect',
            'state'         => $state,
            'scope'         => self::SCOPE,
            'expires_at'    => date('c', $now + $ttl),
            'expires_in'    => $ttl,
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function callback(array $data, string $platform, string $os): array
    {
        $code = InputValidator::requireString($data, 'code', 128);
        $state = InputValidator::requireString($data, 'state', 128);

        $store = $this->store();
        $key = self::STATE_PREFIX . hash('sha256', $state);
        $stateData = $store->get($key);
        if (!is_array($stateData) || (string) ($stateData['platform'] ?? '') !== self::PLATFORM_H5) {
            throw new BusinessException(422, 42211, '微信授权已失效，请重新授权');
        }
        // 一次性 state：校验后立即删除，禁止同一 code 重试
        $store->delete($key);
        $createdAt = (int) ($stateData['created_at'] ?? 0);
        if ($createdAt <= 0 || time() - $createdAt > $this->stateTtl()) {
            throw new BusinessException(422, 42211, '微信授权已失效，请重新授权');
        }

        $appId = trim((string) ($this->config['app_id'] ?? ''));
        $secret = trim((string) ($this->config['app_secret'] ?? ''));
        $redirectUri = trim((string) ($this->config['redirect_uri'] ?? ''));
        $mock = $this->isMock();
        if ($mock) {
            $profile = [
                'openid'   => self::MOCK_OPENID,
                'unionid'  => null,
                'nickname' => '',
                'avatar'   => '',
                'mock'     => true,
            ];
        } else {
            if ($appId === '' || $secret === '' || $redirectUri === '') {
                Log::error('h5 oauth config missing during callback');
                throw new BusinessException(500, 50002, '微信 H5 授权未配置');
            }
            if ((string) ($stateData['app_id'] ?? '') !== $appId) {
                throw new BusinessException(422, 42211, '微信授权上下文不匹配，请重新授权');
            }
            $profile = $this->fetchUserProfile($code, $appId, $secret);
        }

        $openid = (string) $profile['openid'];
        $unionid = $profile['unionid'] !== null && $profile['unionid'] !== ''
            ? (string) $profile['unionid']
            : null;
        $now = date('Y-m-d H:i:s');
        $isNewUser = false;
        $userId = 0;
        $user = null;

        Db::startTrans();
        try {
            $authByUnionid = null;
            if ($unionid !== null) {
                $authByUnionid = Db::table('user_auth')
                    ->where('unionid', $unionid)
                    ->order('auth_id', 'asc')
                    ->find();
            }
            $authByOpenid = Db::table('user_auth')
                ->where('platform', self::PLATFORM_H5)
                ->where('openid', $openid)
                ->find();

            if ($authByUnionid !== null) {
                $userId = (int) $authByUnionid['user_id'];
                if ($authByOpenid === null) {
                    Db::table('user_auth')->insert([
                        'user_id'    => $userId,
                        'platform'   => self::PLATFORM_H5,
                        'openid'     => $openid,
                        'unionid'    => $unionid,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $patch = ['updated_at' => $now];
                    if ((int) $authByOpenid['user_id'] !== $userId) {
                        $patch['user_id'] = $userId;
                    }
                    if ((string) ($authByOpenid['unionid'] ?? '') !== (string) $unionid) {
                        $patch['unionid'] = $unionid;
                    }
                    Db::table('user_auth')->where('auth_id', (int) $authByOpenid['auth_id'])->update($patch);
                }
            } elseif ($authByOpenid !== null) {
                $userId = (int) $authByOpenid['user_id'];
                if ($unionid !== null && (string) ($authByOpenid['unionid'] ?? '') !== $unionid) {
                    Db::table('user_auth')->where('auth_id', (int) $authByOpenid['auth_id'])->update([
                        'unionid'    => $unionid,
                        'updated_at' => $now,
                    ]);
                }
            } else {
                $userId = (int) Db::table('user')->insertGetId([
                    'nickname'   => (string) ($profile['nickname'] ?? ''),
                    'avatar'     => (string) ($profile['avatar'] ?? ''),
                    'status'     => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                Db::table('user_auth')->insert([
                    'user_id'    => $userId,
                    'platform'   => self::PLATFORM_H5,
                    'openid'     => $openid,
                    'unionid'    => $unionid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $isNewUser = true;
            }

            $user = Db::table('user')->where('user_id', $userId)->find();
            if ($user === null) {
                throw new BusinessException(401, 40101, '账号不可用');
            }
            if ((int) $user['status'] !== 1) {
                throw new BusinessException(401, 40101, '账号已禁用');
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        (new AuditService())->write(
            $userId,
            'auth.h5_oauth',
            'user',
            (string) $userId,
            null,
            [
                'platform'    => self::PLATFORM_H5,
                'is_new_user' => $isNewUser,
                'mock'        => $mock,
            ]
        );

        $ttl = max(1, (int) config('jwt.ttl', 2592000));
        $token = (new JwtService())->issue($userId);

        return [
            'token'       => $token,
            'expires_at'  => date('c', time() + $ttl),
            'expires_in'  => $ttl,
            'user'        => (new WechatAuthService())->formatUser($user),
            'is_new_user' => $isNewUser,
            'purchase'    => PurchaseGuidance::forContext($platform, $os),
            'mock'        => $mock,
        ];
    }

    /**
     * code 换 access_token/openid/unionid → 拉取用户信息（失败 422/42211，上游异常 500/50002）。
     *
     * @return array{openid: string, unionid: ?string, nickname: string, avatar: string, mock: bool}
     */
    private function fetchUserProfile(string $code, string $appId, string $secret): array
    {
        $apiBase = rtrim(trim((string) ($this->config['api_base'] ?? '')) ?: self::API_BASE, '/');
        $tokenUrl = $apiBase . '/sns/oauth2/access_token?' . http_build_query([
            'appid'      => $appId,
            'secret'     => $secret,
            'code'       => $code,
            'grant_type' => 'authorization_code',
        ]);
        $tokenResp = $this->requestJson($tokenUrl, 'access_token');
        $errcode = isset($tokenResp['errcode']) ? (int) $tokenResp['errcode'] : 0;
        if ($errcode !== 0) {
            if (in_array($errcode, [40029, 40163, 40030, 40125], true)) {
                throw new BusinessException(422, 42211, '微信授权凭证无效或已使用');
            }
            Log::warning(sprintf('h5 oauth access_token error errcode=%d', $errcode));
            throw new BusinessException(500, 50002, '微信 H5 授权上游异常');
        }
        $openid = isset($tokenResp['openid']) && is_string($tokenResp['openid']) ? trim($tokenResp['openid']) : '';
        $accessToken = isset($tokenResp['access_token']) && is_string($tokenResp['access_token'])
            ? trim($tokenResp['access_token'])
            : '';
        if ($openid === '' || $accessToken === '') {
            Log::warning('h5 oauth access_token missing openid/access_token');
            throw new BusinessException(500, 50002, '微信 H5 授权上游异常');
        }
        $unionid = isset($tokenResp['unionid']) && is_string($tokenResp['unionid']) && trim($tokenResp['unionid']) !== ''
            ? trim($tokenResp['unionid'])
            : null;

        $infoUrl = $apiBase . '/sns/userinfo?' . http_build_query([
            'access_token' => $accessToken,
            'openid'       => $openid,
            'lang'         => 'zh_CN',
        ]);
        $infoResp = $this->requestJson($infoUrl, 'userinfo');
        $infoErr = isset($infoResp['errcode']) ? (int) $infoResp['errcode'] : 0;
        if ($infoErr !== 0) {
            Log::warning(sprintf('h5 oauth userinfo error errcode=%d', $infoErr));
            throw new BusinessException(422, 42211, '获取微信用户信息失败');
        }
        if (
            $unionid === null
            && isset($infoResp['unionid'])
            && is_string($infoResp['unionid'])
            && trim($infoResp['unionid']) !== ''
        ) {
            $unionid = trim($infoResp['unionid']);
        }

        return [
            'openid'   => $openid,
            'unionid'  => $unionid,
            'nickname' => isset($infoResp['nickname']) && is_string($infoResp['nickname'])
                ? trim($infoResp['nickname'])
                : '',
            'avatar'   => isset($infoResp['headimgurl']) && is_string($infoResp['headimgurl'])
                ? trim($infoResp['headimgurl'])
                : '',
            'mock'     => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function requestJson(string $url, string $step): array
    {
        try {
            if ($this->httpGet !== null) {
                $raw = (string) ($this->httpGet)($url);
            } else {
                $raw = $this->httpGetDefault($url);
            }
        } catch (\Throwable $e) {
            Log::warning('h5 oauth ' . $step . ' request failed');
            throw new BusinessException(500, 50002, '微信 H5 授权上游异常');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            Log::warning('h5 oauth ' . $step . ' invalid response');
            throw new BusinessException(500, 50002, '微信 H5 授权上游异常');
        }

        return $decoded;
    }

    private function httpGetDefault(string $url): string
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
                throw new \RuntimeException('wechat oauth http error');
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
            throw new \RuntimeException('wechat oauth http error');
        }

        return (string) $body;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadConfig(): array
    {
        $loaded = [];
        try {
            $raw = config('wechat.oauth');
            if (is_array($raw)) {
                $loaded = $raw;
            }
        } catch (\Throwable $e) {
            $loaded = [];
        }

        return array_merge([
            'app_id'        => '',
            'app_secret'    => '',
            'redirect_uri'  => '',
            'scope'         => self::SCOPE,
            'state_ttl'     => self::STATE_TTL_DEFAULT,
            'mock_enabled'  => false,
            'authorize_url' => self::AUTHORIZE_URL,
            'api_base'      => self::API_BASE,
        ], $loaded);
    }

    private function isMock(): bool
    {
        if (!filter_var($this->config['mock_enabled'] ?? false, FILTER_VALIDATE_BOOL)) {
            return false;
        }
        $appEnv = strtolower((string) env('APP_ENV', 'local'));

        return !in_array($appEnv, ['production', 'prod'], true);
    }

    private function stateTtl(): int
    {
        $ttl = (int) ($this->config['state_ttl'] ?? self::STATE_TTL_DEFAULT);
        if ($ttl < self::STATE_TTL_MIN) {
            return self::STATE_TTL_MIN;
        }
        if ($ttl > self::STATE_TTL_MAX) {
            return self::STATE_TTL_MAX;
        }

        return $ttl;
    }

    private function store(): object
    {
        return $this->cache ?? Cache::store();
    }
}
