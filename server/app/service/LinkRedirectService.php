<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\LinkWhitelist;
use app\support\TimeFormat;
use think\facade\Log;

/**
 * 外链短时签名跳转（契约 contracts/admin.yaml / openapi.yaml）。
 * - 仅 link_only 可签发；响应只返回相对签名地址与过期时间，绝不返回真实 link_url/提取码；
 * - 签名 HMAC-SHA256 绑定 resource_id + exp（Unix 秒）；过期/伪造返回 403/40305；
 * - 外链缺失/非法/白名单未命中 422/42203；link_status invalid/removed/expired 或过 link_expire_at 422/42202；
 * - C 端沿用「免费 → 有效权益 → 拒绝」：未登录 401/40101、无权益 422/42201。
 */
class LinkRedirectService
{
    public const LINK_STATUS_ENUM = ['valid', 'invalid', 'expired', 'removed'];
    public const DEFAULT_TTL = 120;
    public const MIN_TTL = 60;
    public const MAX_TTL = 600;

    private ?string $secret;
    private ?int $ttl;
    private ?LinkWhitelist $whitelist;

    public function __construct(?string $secret = null, ?int $ttl = null, ?LinkWhitelist $whitelist = null)
    {
        $this->secret = $secret;
        $this->ttl = $ttl;
        $this->whitelist = $whitelist;
    }

    /**
     * 签发短时签名跳转地址（不含真实外链/提取码）。
     *
     * @return array{url: string, resource_id: int, expires_at: string, expires_in: int}
     */
    public function issue(int $resourceId): array
    {
        $ttl = $this->resolveTtl();
        $expiresAt = time() + $ttl;
        $sig = $this->sign($resourceId, $expiresAt);
        $url = '/api/link/' . $resourceId . '?sig=' . rawurlencode($sig) . '&exp=' . $expiresAt;

        return [
            'url'         => $url,
            'resource_id' => $resourceId,
            'expires_at'  => date('c', $expiresAt),
            'expires_in'  => $ttl,
        ];
    }

    public function sign(int $resourceId, int $expiresAt): string
    {
        return hash_hmac('sha256', "link_redirect\n{$resourceId}\n{$expiresAt}", $this->requireSecret());
    }

    public function verifySignature(int $resourceId, string $sig, int $expiresAt): bool
    {
        $expected = $this->sign($resourceId, $expiresAt);

        return hash_equals($expected, $sig);
    }

    /**
     * 管理端预览/核验签发：resource.view + 数据范围；仅 link_only。
     *
     * @return array{url: string, resource_id: int, expires_at: string, expires_in: int}
     */
    public function adminLinkRedirectUrl(int $resourceId, array $context): array
    {
        $resourceService = new ResourceService();
        $row = $resourceService->getRow($resourceId);
        $resourceService->assertAccess($row, $context);
        if ((string) ($row['storage_kind'] ?? '') !== 'link_only') {
            throw new BusinessException(422, 42202, '非外链资源不提供签名跳转');
        }
        $this->validateExternalAvailable($row);

        return $this->issue($resourceId);
    }

    /**
     * C 端签发：可见性 + 仅 link_only + 外链可用 + 权益判定。
     *
     * @return array{url: string, resource_id: int, expires_at: string, expires_in: int}
     */
    public function publicLinkUrl(int $resourceId, array $viewer): array
    {
        $row = (new PublicResourceService())->findVisibleRowForDownload($resourceId, $viewer);
        if ($row === null) {
            throw new BusinessException(404, 40401, '资源不存在');
        }
        $channel = (string) ($viewer['channel'] ?? 'h5');
        if ($channel === 'mp-weixin' && (string) ($row['storage_kind'] ?? '') === 'link_only') {
            throw new BusinessException(404, 40401, '资源不存在');
        }
        if ((string) ($row['storage_kind'] ?? '') !== 'link_only') {
            throw new BusinessException(422, 42202, '非外链资源不提供签名跳转');
        }
        $this->validateExternalAvailable($row);

        if ((string) ($row['access_mode'] ?? '') !== 'free' || (int) ($row['is_paid'] ?? 0) === 1) {
            $userId = (int) ($viewer['user_id'] ?? 0);
            if ($userId <= 0) {
                throw new BusinessException(401, 40101, '未登录');
            }
            if (!(new EntitlementService())->hasValidResourceEntitlement($userId, $resourceId)) {
                throw new BusinessException(422, 42201, '未解锁，请购买或开通会员');
            }
        }

        $result = $this->issue($resourceId);

        // 登录用户签发成功时写入外链跳转记录；游客不记录；不存真实 URL/提取码；失败不阻断签发。
        $userId = (int) ($viewer['user_id'] ?? 0);
        if ($userId > 0) {
            (new DownloadRecordService())->recordIssued(
                $userId,
                $resourceId,
                'link',
                0,
                DownloadRecordService::channelFromViewer($viewer),
                DownloadRecordService::visitIdFromViewer($viewer),
                (string) ($row['title'] ?? '')
            );
        }

        return $result;
    }

    /**
     * 校验签名/过期/资源可见/外链可用，返回 302 目标真实外链（仅服务端内部使用，不写响应体/日志）。
     */
    public function follow(int $resourceId, mixed $sigRaw, mixed $expRaw, array $viewer): string
    {
        if ($resourceId <= 0) {
            InputValidator::failField('resource_id', 'resource_id 必须为大于等于 1 的整数');
        }
        if (!is_string($sigRaw) || trim($sigRaw) === '') {
            InputValidator::failField('sig', 'sig 必填');
        }
        $sig = trim($sigRaw);
        if (strlen($sig) < 16 || strlen($sig) > 512) {
            InputValidator::failField('sig', 'sig 长度非法');
        }
        $expiresAt = InputValidator::intValue('exp', $expRaw, 1);
        if ($expiresAt <= time() || !$this->verifySignature($resourceId, $sig, $expiresAt)) {
            throw new BusinessException(403, 40305, '外链签名无效或已过期');
        }

        $row = (new PublicResourceService())->findVisibleRowForDownload($resourceId, $viewer);
        if ($row === null) {
            throw new BusinessException(404, 40401, '资源不存在');
        }
        $channel = (string) ($viewer['channel'] ?? 'h5');
        if ($channel === 'mp-weixin' && (string) ($row['storage_kind'] ?? '') === 'link_only') {
            throw new BusinessException(404, 40401, '资源不存在');
        }
        if ((string) ($row['storage_kind'] ?? '') !== 'link_only') {
            throw new BusinessException(422, 42202, '外链不可用');
        }

        return $this->validateExternalAvailable($row);
    }

    /**
     * 校验 extra.link_url 存在/合法/命中白名单与 link_status/有效期；返回真实外链（仅供服务端跳转/探测，不输出）。
     */
    public function validateExternalAvailable(array $row): string
    {
        $extra = self::decodeExtra($row['extra'] ?? null);
        $url = $extra['link_url'] ?? null;
        if (!is_string($url) || trim($url) === '') {
            throw new BusinessException(422, 42203, '外链不可用', [
                'fields' => ['extra.link_url' => ['外链 URL 缺失']],
            ]);
        }
        $url = trim($url);
        try {
            $this->whitelist()->assertUrlAllowed($url);
        } catch (BusinessException $e) {
            if ($e->getBizCode() === 42203) {
                throw $e;
            }
            throw new BusinessException(422, 42203, '外链不可用', [
                'fields' => ['extra.link_url' => ['外链 URL 缺失或格式非法']],
            ]);
        }

        $status = $extra['link_status'] ?? null;
        if (is_string($status) && in_array($status, ['invalid', 'removed', 'expired'], true)) {
            throw new BusinessException(422, 42202, '外链不可用');
        }
        $expireRaw = $extra['link_expire_at'] ?? null;
        if (is_string($expireRaw) && trim($expireRaw) !== '') {
            $expireTs = strtotime(trim($expireRaw));
            if ($expireTs === false || $expireTs <= time()) {
                throw new BusinessException(422, 42202, '外链已过期或不可用');
            }
        }

        return $url;
    }

    /**
     * C 端 ResourceLinkSummary（仅 link_only；不含 URL/提取码）。
     *
     * @return array{available: bool, status: ?string, expires_at: ?string, requires_code: bool}|null
     */
    public static function linkSummary(array $row, string $channel = 'h5'): ?array
    {
        if ((string) ($row['storage_kind'] ?? '') !== 'link_only') {
            return null;
        }
        $extra = self::decodeExtra($row['extra'] ?? null);
        $status = null;
        if (isset($extra['link_status']) && is_string($extra['link_status'])
            && in_array($extra['link_status'], self::LINK_STATUS_ENUM, true)) {
            $status = $extra['link_status'];
        }
        $expiresAt = null;
        $expired = false;
        $expireRaw = $extra['link_expire_at'] ?? null;
        if (is_string($expireRaw) && trim($expireRaw) !== '') {
            $expireTs = strtotime(trim($expireRaw));
            if ($expireTs === false) {
                $expired = true;
            } else {
                $expiresAt = TimeFormat::rfc3339(trim($expireRaw));
                if ($expireTs <= time()) {
                    $expired = true;
                }
            }
        }
        $available = (string) ($row['status'] ?? '') === 'published'
            && $channel !== 'mp-weixin'
            && $status === 'valid'
            && !$expired;
        $linkCode = $extra['link_code'] ?? null;

        return [
            'available'     => $available,
            'status'        => $status,
            'expires_at'    => $expiresAt,
            'requires_code' => is_string($linkCode) && trim($linkCode) !== '',
        ];
    }

    private function resolveTtl(): int
    {
        $ttl = $this->ttl;
        if ($ttl === null) {
            try {
                $ttl = (int) config('link.redirect_ttl', self::DEFAULT_TTL);
            } catch (\Throwable $e) {
                $ttl = self::DEFAULT_TTL;
            }
        }
        if ($ttl < self::MIN_TTL) {
            return self::MIN_TTL;
        }
        if ($ttl > self::MAX_TTL) {
            return self::MAX_TTL;
        }

        return $ttl;
    }

    private function requireSecret(): string
    {
        $secret = $this->resolveSecret();
        if ($secret === '') {
            Log::error('link sign secret missing: configure LINK_SIGN_SECRET (fail-closed)');
            throw new BusinessException(500, 50000, '外链签名密钥未配置');
        }

        return $secret;
    }

    private function resolveSecret(): string
    {
        $secret = $this->secret;
        if ($secret === null || $secret === '') {
            try {
                $secret = (string) config('link.sign_secret', '');
            } catch (\Throwable $e) {
                $secret = '';
            }
        }

        return trim((string) $secret);
    }

    private function whitelist(): LinkWhitelist
    {
        return $this->whitelist ?? LinkWhitelist::fromSetting();
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeExtra(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw;
        }
        if ($raw === null || $raw === '') {
            return [];
        }
        $decoded = json_decode((string) $raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
