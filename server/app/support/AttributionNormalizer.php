<?php
declare(strict_types=1);

namespace app\support;

/**
 * 流量来源归因归一化与校验。
 * - visit_id 格式校验（16-32 位 [A-Za-z0-9_-]），非法统一 422/42215（data.fields）
 * - UTM 白名单键归一化：小写、仅保留 [a-z0-9._-]、超长截断、全非法丢弃不报错
 * - referrer_host 仅接受 hostname（不落库）；scene 仅脱敏 token（[A-Za-z0-9_-]{1,64}）
 * - 来源优先级：UTM → scene → referrer 分类 → direct
 * - IP 脱敏：IPv4 /24 最后一段置 0，IPv6 保留 /64 前缀
 * 不接收/不保存原始 IP、UA、完整 referrer URL、页面路径或任何个人信息。
 */
final class AttributionNormalizer
{
    public const CHANNELS = ['pc', 'h5', 'mp', 'app', 'web'];
    public const SOURCE_TYPES = ['utm', 'referrer', 'scene', 'direct'];
    public const REFERRERS = ['baidu', 'bing', 'doubao', 'deepseek', 'qwen', 'wechat', 'other', 'direct'];

    private const VISIT_ID_PATTERN = '/^[A-Za-z0-9_-]{16,32}$/';
    private const REFERRER_HOST_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9.-]*[A-Za-z0-9])?$/';
    private const SCENE_PATTERN = '/^[A-Za-z0-9_-]+$/';

    private const DEFAULT_REFERRER_DOMAINS = [
        'baidu'    => ['baidu.com'],
        'bing'     => ['bing.com'],
        'doubao'   => ['doubao.com'],
        'deepseek' => ['deepseek.com'],
        'qwen'     => ['qwen.ai', 'tongyi.aliyun.com', 'qianwen.com'],
        'wechat'   => ['weixin.qq.com', 'wx.qq.com'],
    ];

    private const DEFAULT_SCENE_TOKENS = [
        'baidu'    => 'baidu',
        'bing'     => 'bing',
        'doubao'   => 'doubao',
        'deepseek' => 'deepseek',
        'qwen'     => 'qwen',
        'tongyi'   => 'qwen',
        'wechat'   => 'wechat',
        'wx'       => 'wechat',
    ];

    private const DEFAULT_SCENE_PREFIXES = [
        'baidu_'    => 'baidu',
        'bing_'     => 'bing',
        'doubao_'   => 'doubao',
        'deepseek_' => 'deepseek',
        'qwen_'     => 'qwen',
        'tongyi_'   => 'qwen',
        'wechat_'   => 'wechat',
        'wx_'       => 'wechat',
    ];

    /**
     * 必填 visit_id：缺失/非字符串/格式非法统一 422/42215。
     */
    public static function requireVisitId(array $data, string $field = 'visit_id'): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            InputValidator::failField($field, "{$field} 必填且为 16-32 位 [A-Za-z0-9_-]", 42215);
        }

        return self::validateVisitId($data[$field], $field);
    }

    /**
     * 可选 visit_id：未提供/null 返回空串；一旦提供必须为 16-32 位 [A-Za-z0-9_-]。
     */
    public static function optionalVisitId(mixed $value, string $field = 'visit_id'): string
    {
        if ($value === null) {
            return '';
        }

        return self::validateVisitId($value, $field);
    }

    public static function validateVisitId(mixed $value, string $field = 'visit_id'): string
    {
        if (!is_string($value) || preg_match(self::VISIT_ID_PATTERN, $value) !== 1) {
            InputValidator::failField($field, "{$field} 必须为 16-32 位 [A-Za-z0-9_-]", 42215);
        }

        return $value;
    }

    /**
     * UTM 值归一化：trim、小写、仅保留 [a-z0-9._-]、超长截断；全非法/空视为未提供。
     */
    public static function normalizeUtm(mixed $value, string $field, int $maxLen): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            InputValidator::failField($field, "{$field} 必须为字符串", 42215);
        }
        $normalized = strtolower(trim($value));
        $normalized = preg_replace('/[^a-z0-9._-]/', '', $normalized) ?? '';
        if ($normalized === '') {
            return '';
        }

        return substr($normalized, 0, max(1, $maxLen));
    }

    /**
     * referrer_host 仅接受 hostname（不带 scheme/path/query/userinfo/port），非法 422/42215。
     */
    public static function optionalReferrerHost(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            InputValidator::failField('referrer_host', 'referrer_host 必须为字符串', 42215);
        }
        $host = trim($value);
        if ($host === '') {
            return '';
        }
        if (mb_strlen($host) > 128) {
            InputValidator::failField('referrer_host', 'referrer_host 长度不能超过 128', 42215);
        }
        if (preg_match(self::REFERRER_HOST_PATTERN, $host) !== 1) {
            InputValidator::failField('referrer_host', 'referrer_host 仅接受 hostname', 42215);
        }

        return strtolower($host);
    }

    /**
     * 小程序 scene：仅脱敏 token，长度 ≤64、字符集 [A-Za-z0-9_-]，非法 422/42215。
     */
    public static function optionalScene(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value)) {
            InputValidator::failField('scene', 'scene 必须为字符串', 42215);
        }
        $scene = trim($value);
        if ($scene === '') {
            return '';
        }
        if (mb_strlen($scene) > 64 || preg_match(self::SCENE_PATTERN, $scene) !== 1) {
            InputValidator::failField('scene', 'scene 仅接受 1-64 位 [A-Za-z0-9_-] token', 42215);
        }

        return $scene;
    }

    /**
     * 来源分类：referrer host → baidu/bing/doubao/deepseek/qwen/wechat/other/direct。
     * 仅返回分类枚举，不保留 host 原文。
     */
    public static function classifyReferrer(string $host): string
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return 'direct';
        }
        $domains = config('attribution.referrer_domains');
        if (!is_array($domains) || $domains === []) {
            $domains = self::DEFAULT_REFERRER_DOMAINS;
        }
        foreach ($domains as $category => $list) {
            if (!is_string($category) || !in_array($category, self::REFERRERS, true)) {
                continue;
            }
            if ($category === 'other' || $category === 'direct' || !is_array($list)) {
                continue;
            }
            foreach ($list as $domain) {
                if (!is_string($domain) || $domain === '') {
                    continue;
                }
                $domain = strtolower(trim($domain));
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    return $category;
                }
            }
        }

        return 'other';
    }

    /**
     * 小程序 scene 分类：已知 token/前缀命中返回分类，否则 other。
     */
    public static function classifyScene(string $scene): string
    {
        $scene = strtolower(trim($scene));
        if ($scene === '') {
            return 'other';
        }
        $tokens = config('attribution.scene_tokens');
        if (!is_array($tokens) || $tokens === []) {
            $tokens = self::DEFAULT_SCENE_TOKENS;
        }
        if (isset($tokens[$scene]) && is_string($tokens[$scene])) {
            return $tokens[$scene];
        }
        $prefixes = config('attribution.scene_prefixes');
        if (!is_array($prefixes) || $prefixes === []) {
            $prefixes = self::DEFAULT_SCENE_PREFIXES;
        }
        foreach ($prefixes as $prefix => $category) {
            if (!is_string($prefix) || $prefix === '' || !is_string($category)) {
                continue;
            }
            if (str_starts_with($scene, strtolower($prefix))) {
                return $category;
            }
        }
        $parts = preg_split('/[_-]/', $scene) ?: [];
        $head = $parts[0] ?? '';
        if ($head !== '' && isset($tokens[$head]) && is_string($tokens[$head])) {
            return $tokens[$head];
        }

        return 'other';
    }

    /**
     * 从 Referer 头解析 hostname（仅用于服务端分类，不落库；解析失败返回空串）。
     */
    public static function refererHostFromHeader(string $referer): string
    {
        $referer = trim($referer);
        if ($referer === '') {
            return '';
        }
        $host = parse_url($referer, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        $host = strtolower(trim($host));
        if (mb_strlen($host) > 128 || preg_match(self::REFERRER_HOST_PATTERN, $host) !== 1) {
            return '';
        }

        return $host;
    }

    /**
     * 来源优先级：归一化 utm_source → scene 分类 → referrer 分类 → direct。
     *
     * @return array{source_type: string, source: string, referrer_source: string}
     */
    public static function resolveSource(string $utmSource, string $scene, string $referrerHost): array
    {
        $referrerSource = self::classifyReferrer($referrerHost);
        if ($utmSource !== '') {
            return [
                'source_type'     => 'utm',
                'source'          => $utmSource,
                'referrer_source' => $referrerSource,
            ];
        }
        if ($scene !== '') {
            return [
                'source_type'     => 'scene',
                'source'          => self::classifyScene($scene),
                'referrer_source' => $referrerSource,
            ];
        }
        if ($referrerSource !== 'direct') {
            return [
                'source_type'     => 'referrer',
                'source'          => $referrerSource,
                'referrer_source' => $referrerSource,
            ];
        }

        return [
            'source_type'     => 'direct',
            'source'          => 'direct',
            'referrer_source' => 'direct',
        ];
    }

    /**
     * IP 脱敏：IPv4 掩码最后一段为 0（/24）；IPv6 保留 /64 前缀，其余置零。
     * 入参为空/非法返回空串，不保存原始 IP。
     */
    public static function maskIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        if (str_starts_with(strtolower($ip), '::ffff:')) {
            $mapped = substr($ip, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $ip = $mapped;
            }
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $ip);
            if (count($parts) !== 4) {
                return '';
            }
            $parts[3] = '0';

            return implode('.', $parts);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $binary = @inet_pton($ip);
            if (!is_string($binary) || strlen($binary) !== 16) {
                return '';
            }
            $masked = substr($binary, 0, 8) . str_repeat("\0", 8);
            $text = @inet_ntop($masked);

            return is_string($text) ? $text : '';
        }

        return '';
    }
}
