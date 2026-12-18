<?php
declare(strict_types=1);

namespace app\support;

/**
 * 网盘适配器注册表（域名识别、分享标识提取、外链规范化哈希）。
 * 当前仅启用百度网盘与夸克网盘；其余平台域名统一识别为 unsupported_domain（不探测、不落检测结果）。
 * 边界：只做纯解析，不发起网络请求、不写库、不写日志；不返回/不记录原始 URL 与提取码到结果表。
 */
final class NetdiskAdapterRegistry
{
    public const ADAPTER_VERSION = '1.0';

    public const PLATFORM_BAIDU = 'baidu';
    public const PLATFORM_QUARK = 'quark';

    public const PLATFORMS = [
        self::PLATFORM_BAIDU,
        self::PLATFORM_QUARK,
    ];

    public const SKIP_REASONS = ['unsupported_domain', 'missing_link', 'invalid_url'];

    /**
     * 域名注册表（按 host 精确或子域匹配；同一处维护，结果写 adapter_version 便于溯源）。
     * 仅包含当前启用的百度网盘与夸克网盘；未登记域名返回 unsupported_domain。
     */
    public const DOMAINS = [
        self::PLATFORM_BAIDU => ['pan.baidu.com', 'yun.baidu.com'],
        self::PLATFORM_QUARK => ['pan.quark.cn'],
    ];

    /**
     * 解析外链：识别平台、提取分享标识与提取码（仅内存使用）、计算规范化 link_hash。
     *
     * @return array{
     *   ok: bool,
     *   skip_reason: ?string,
     *   platform: ?string,
     *   host: string,
     *   link_hash: ?string,
     *   share_id: ?string,
     *   code: ?string,
     *   url: string
     * }
     */
    public static function analyze(?string $rawUrl): array
    {
        $result = [
            'ok'          => false,
            'skip_reason' => null,
            'platform'    => null,
            'host'        => '',
            'link_hash'   => null,
            'share_id'    => null,
            'code'        => null,
            'url'         => '',
        ];

        $url = trim((string) $rawUrl);
        if ($url === '') {
            $result['skip_reason'] = 'missing_link';

            return $result;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            $result['skip_reason'] = 'invalid_url';

            return $result;
        }
        $scheme = isset($parts['scheme']) ? strtolower(trim((string) $parts['scheme'])) : '';
        $host = isset($parts['host']) ? strtolower(rtrim(trim((string) $parts['host']), '.')) : '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || strlen($host) > 128) {
            $result['skip_reason'] = 'invalid_url';

            return $result;
        }
        // 拒绝携带 userinfo 的外链，避免凭据出现在探测请求中
        if (isset($parts['user']) || isset($parts['pass'])) {
            $result['skip_reason'] = 'invalid_url';

            return $result;
        }

        $result['host'] = $host;
        $result['url'] = $url;

        $platform = self::platformForHost($host);
        if ($platform === null) {
            $result['skip_reason'] = 'unsupported_domain';

            return $result;
        }

        $share = self::extractShare($platform, $parts);
        if ($share === null) {
            $result['skip_reason'] = 'invalid_url';

            return $result;
        }

        $result['ok'] = true;
        $result['platform'] = $platform;
        $result['share_id'] = $share['share_id'];
        $result['code'] = $share['code'];
        $result['link_hash'] = self::hashUrl($parts);

        return $result;
    }

    public static function platformForHost(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        if ($host === '') {
            return null;
        }
        foreach (self::DOMAINS as $platform => $domains) {
            foreach ($domains as $domain) {
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    return $platform;
                }
            }
        }

        return null;
    }

    public static function isSupportedHost(string $host): bool
    {
        return self::platformForHost($host) !== null;
    }

    /**
     * 规范化外链 URL：小写 scheme/host、去 host 尾点、去 fragment；计算 SHA-256。
     * 结果表只存哈希与 host，不存原始 URL 与提取码。
     */
    public static function hashUrl(array $parts): string
    {
        $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : 'https';
        $host = isset($parts['host']) ? strtolower(rtrim((string) $parts['host'], '.')) : '';
        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';
        $query = isset($parts['query']) && is_string($parts['query']) ? $parts['query'] : '';

        $normalized = $scheme . '://' . $host;
        if ($port !== null && !(($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443))) {
            $normalized .= ':' . $port;
        }
        $normalized .= $path;
        if ($query !== '') {
            $normalized .= '?' . $query;
        }

        return hash('sha256', $normalized);
    }

    /**
     * @param array<string, mixed> $parts
     * @return array{share_id: string, code: ?string}|null
     */
    private static function extractShare(string $platform, array $parts): ?array
    {
        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '';
        $query = [];
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            parse_str($parts['query'], $query);
        }

        $code = self::firstQueryString($query, ['pwd', 'passcode', 'password']);
        $shareId = null;

        if ($platform === self::PLATFORM_BAIDU) {
            if (preg_match('#^/s/([A-Za-z0-9_-]+)#', $path, $m) === 1) {
                $shareId = $m[1];
            } elseif (preg_match('#^/share/init#', $path) === 1 && isset($query['surl']) && is_string($query['surl']) && $query['surl'] !== '') {
                $surl = trim($query['surl']);
                $shareId = str_starts_with($surl, '1') ? $surl : '1' . $surl;
            } elseif (preg_match('#^/share/link#', $path) === 1
                && isset($query['shareid'], $query['uk'])
                && is_scalar($query['shareid']) && is_scalar($query['uk'])
            ) {
                $shareId = (string) $query['shareid'] . ':' . (string) $query['uk'];
            } elseif (isset($query['surl']) && is_string($query['surl']) && $query['surl'] !== '') {
                $surl = trim($query['surl']);
                $shareId = str_starts_with($surl, '1') ? $surl : '1' . $surl;
            }
        } else {
            if (preg_match('#^/s/([A-Za-z0-9_-]+)#', $path, $m) === 1) {
                $shareId = $m[1];
            }
        }

        if ($shareId === null || $shareId === '') {
            return null;
        }

        return [
            'share_id' => $shareId,
            'code'     => $code !== '' ? $code : null,
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param string[] $keys
     */
    private static function firstQueryString(array $query, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (!isset($query[$key]) || !is_scalar($query[$key])) {
                continue;
            }
            $value = trim((string) $query[$key]);
            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }
}
