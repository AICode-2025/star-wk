<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;
use app\service\SettingService;

/**
 * 外链域名白名单。
 * 真源：setting.key=link_domain_whitelist（JSON 字符串数组；运行时只读 setting，未配置/为空/JSON 非法 fail-closed）。
 * 规则：仅允许 http/https；host 归一为小写并去除末尾点；支持精确域名与 `*.example.com` 通配子域名（不匹配裸域）。
 * 错误码：缺失 link_url 返回 422/40001；URL 非法或域名不在白名单返回 422/42203；字段 extra.link_url。
 */
final class LinkWhitelist
{
    /** @var string[] */
    private array $rules = [];

    public function __construct(?array $domains = null)
    {
        if ($domains === null) {
            $domains = (new SettingService())->getLinkDomainWhitelist();
        }
        foreach ($domains as $domain) {
            if (!is_string($domain)) {
                continue;
            }
            $rule = $this->normalizeRule($domain);
            if ($rule !== null && !in_array($rule, $this->rules, true)) {
                $this->rules[] = $rule;
            }
        }
    }

    public static function fromSetting(): self
    {
        return new self();
    }

    /**
     * 兼容旧调用名：等价于 fromSetting()（不再读取 env 作为真源）。
     */
    public static function fromConfig(): self
    {
        return self::fromSetting();
    }

    /**
     * @return string[]
     */
    public function rules(): array
    {
        return $this->rules;
    }

    public function isHostAllowed(string $host): bool
    {
        $host = $this->normalizeHost($host);
        if ($host === '') {
            return false;
        }
        foreach ($this->rules as $rule) {
            if (str_starts_with($rule, '*.')) {
                $base = substr($rule, 2);
                if ($base !== '' && $host !== $base && str_ends_with($host, '.' . $base)) {
                    return true;
                }
            } elseif ($host === $rule) {
                return true;
            }
        }

        return false;
    }

    public function assertUrlAllowed(mixed $url, string $field = 'extra.link_url'): string
    {
        if (!is_string($url) || trim($url) === '') {
            throw new BusinessException(422, 40001, '外链 URL 必填', ['fields' => [$field => ['外链 URL 必填']]]);
        }
        $parts = parse_url(trim($url));
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            $this->fail($field, '外链 URL 缺失或格式非法');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            $this->fail($field, '外链 URL 仅支持 http/https');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $this->fail($field, '外链 URL 不允许包含用户信息');
        }
        $host = $this->normalizeHost((string) $parts['host']);
        if ($host === '' || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            $this->fail($field, '外链 URL 缺失或格式非法');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $this->fail($field, '外链 URL 不允许 IP 字面量');
        }
        if (!$this->isHostAllowed($host)) {
            $this->fail($field, '外链域名不在白名单');
        }

        return $host;
    }

    /**
     * 校验 extra.link_url（link_only 最小外链键；其他键不参与白名单判定）。
     */
    public function assertExtraAllowed(?array $extra, string $field = 'extra.link_url'): string
    {
        if (!is_array($extra) || !array_key_exists('link_url', $extra) || $extra['link_url'] === null || $extra['link_url'] === '') {
            throw new BusinessException(422, 40001, '外链 URL 必填', ['fields' => [$field => ['外链 URL 必填']]]);
        }

        return $this->assertUrlAllowed($extra['link_url'], $field);
    }

    private function normalizeRule(string $raw): ?string
    {
        $value = strtolower(trim($raw));
        if ($value === '') {
            return null;
        }
        if (str_contains($value, '://')) {
            $host = parse_url($value, PHP_URL_HOST);
            if (!is_string($host) || trim($host) === '') {
                return null;
            }
            $value = $host;
        }
        $value = $this->normalizeHost($value);
        if ($value === '') {
            return null;
        }
        if (str_starts_with($value, '*.')) {
            $base = substr($value, 2);

            return $base !== '' ? '*.' . $base : null;
        }

        return $value;
    }

    private function normalizeHost(string $host): string
    {
        return strtolower(rtrim(trim($host), '.'));
    }

    private function fail(string $field, string $reason): never
    {
        throw new BusinessException(422, 42203, $reason, ['fields' => [$field => [$reason]]]);
    }
}
