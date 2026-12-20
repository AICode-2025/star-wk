<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\AttributionNormalizer;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\TimeFormat;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * C 端订单：创建（幂等 24h）、我的订单、详情、轻量状态。
 * 金额接口整数分 amount_cents ↔ 库表 decimal(10,2)；业务分派仅依赖 biz_type，不解析 order_no 前缀。
 * 本批不实现支付回调/查单/权益发放（第二批）；订单履约前 entitlement_granted=false。
 */
class OrderService
{
    public const STATUS_ENUM = ['created', 'paid', 'fulfilled', 'closed', 'refunding', 'refunded'];
    public const BIZ_TYPE_ENUM = ['resource', 'vip'];
    public const TRADE_STATE_ENUM = [
        'SUCCESS', 'REFUND', 'NOTPAY', 'CLOSED', 'REVOKED', 'USERPAYING', 'PAYERROR',
        'WAIT_BUYER_PAY', 'TRADE_CLOSED', 'TRADE_SUCCESS', 'TRADE_FINISHED',
    ];
    public const WECHAT_QUERY_SCENES = ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb'];

    /**
     * @return array<string, mixed>
     */
    public function create(
        int $userId,
        array $data,
        string $platform,
        string $os,
        ?string $idempotencyKey
    ): array {
        PurchaseGuidance::assertPurchasable($platform, $os);

        // 可选 visit_id；格式非法 422/42215，不阻断其他校验前先做字段校验。
        $visitId = AttributionNormalizer::optionalVisitId($data['visit_id'] ?? null, 'visit_id');

        $idemKey = null;
        $cacheKey = null;
        $requestHash = null;
        if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
            $key = trim($idempotencyKey);
            if (strlen($key) < 8 || strlen($key) > 64) {
                InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
            }
            $idemKey = $key;
            $cacheKey = 'order_create:' . $userId . ':' . hash('sha256', $key);
            $requestHash = hash('sha256', (string) json_encode([
                'biz_type' => $data['biz_type'] ?? null,
                'biz_id'   => $data['biz_id'] ?? null,
                'visit_id' => $visitId !== '' ? $visitId : null,
            ]));
            $cached = Cache::store()->get($cacheKey);
            if (is_array($cached) && isset($cached['request_hash'], $cached['data'])) {
                if (hash_equals((string) $cached['request_hash'], $requestHash)) {
                    return $cached['data'];
                }
                throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
            }
        }

        $bizType = InputValidator::requireEnum($data, 'biz_type', self::BIZ_TYPE_ENUM);
        if (!array_key_exists('biz_id', $data) || $data['biz_id'] === null || $data['biz_id'] === '') {
            InputValidator::failField('biz_id', 'biz_id 必填');
        }
        $bizId = InputValidator::intValue('biz_id', $data['biz_id'], 1);

        $amountCents = 0;
        if ($bizType === 'resource') {
            [$amountCents] = $this->resolveResource($userId, $bizId, $platform);
        } else {
            [$amountCents] = $this->resolveVipPlan($bizId);
        }

        $now = date('Y-m-d H:i:s');
        $orderId = 0;
        Db::startTrans();
        try {
            $orderNo = $this->generateOrderNo();
            $orderId = (int) Db::table('order')->insertGetId([
                'order_no'         => $orderNo,
                'user_id'          => $userId,
                'biz_type'         => $bizType,
                'biz_id'           => $bizId,
                'amount'           => InputValidator::decimalFromCents($amountCents),
                'status'           => 'created',
                'idempotency_key'  => $idemKey,
                'idempotency_hash' => $requestHash,
                'created_at'       => $now,
                'updated_at'       => $now,
            ]);
            // 订单归因快照与订单创建同事务；归因失败不阻断下单。
            try {
                (new AttributionService())->snapshotOrder($orderId, $userId, $visitId, $now, $now);
            } catch (\Throwable $e) {
                Log::warning(sprintf(
                    'attribution snapshot skipped order_id=%d class=%s',
                    $orderId,
                    get_class($e)
                ));
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            // 唯一键 (user_id, idempotency_key) 冲突：并发同 key 请求已先建单，回读既有订单并校验请求哈希
            if ($idemKey !== null && $requestHash !== null && $this->isDuplicateKey($e)) {
                $existing = Db::table('order')
                    ->where('user_id', $userId)
                    ->where('idempotency_key', $idemKey)
                    ->find();
                if ($existing !== null) {
                    $storedHash = (string) ($existing['idempotency_hash'] ?? '');
                    if (!hash_equals($storedHash, $requestHash)) {
                        throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
                    }
                    $detail = $this->detailForUser($userId, (int) $existing['order_id']);
                    $this->storeCreateIdempotencyCache($cacheKey, $requestHash, $detail);

                    return $detail;
                }
            }
            throw $e;
        }

        $detail = $this->detailForUser($userId, $orderId);
        $this->storeCreateIdempotencyCache($cacheKey, $requestHash, $detail);

        return $detail;
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $code = (string) $e->getCode();
        if ($code === '23000' || $code === '42S21') {
            return true;
        }
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry') || str_contains($message, '1062');
    }

    private function storeCreateIdempotencyCache(?string $cacheKey, ?string $requestHash, array $detail): void
    {
        if ($cacheKey === null || $requestHash === null) {
            return;
        }
        $ttl = (int) config('order.idempotency_ttl', 86400);
        Cache::store()->set($cacheKey, [
            'request_hash' => $requestHash,
            'data'         => $detail,
        ], $ttl);
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function resolveResource(int $userId, int $resourceId, string $platform): array
    {
        $resource = Db::table('resource')->where('resource_id', $resourceId)->find();
        if ($resource === null) {
            InputValidator::failField('biz_id', '资源不存在', 40002);
        }
        if ((string) $resource['status'] !== 'published') {
            InputValidator::failField('biz_id', '资源未发布或不可购买', 40002);
        }
        $channel = $this->channelOfPlatform($platform);
        $visible = (new PublicResourceService())->findVisibleRowForDownload(
            $resourceId,
            ['platform' => $platform, 'channel' => $channel]
        );
        if ($visible === null) {
            InputValidator::failField('biz_id', '资源在当前端不可见', 40002);
        }
        if ($platform === 'mp-weixin' && (string) $resource['storage_kind'] === 'link_only') {
            InputValidator::failField('biz_id', '外链资源不可在小程序购买', 40002);
        }
        $accessMode = (string) $resource['access_mode'];
        if (!in_array($accessMode, ['single_purchase', 'both'], true)) {
            InputValidator::failField('biz_id', '该资源不支持单篇购买');
        }

        $now = date('Y-m-d H:i:s');
        $owned = Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('resource_id', $resourceId)
            ->where('status', 'active')
            ->whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])
            ->count();
        if ((int) $owned > 0) {
            throw new BusinessException(409, 40902, '已拥有该资源权益，无需重复购买');
        }

        $priceCents = InputValidator::centsFromDecimal((string) ($resource['price'] ?? '0.00'));
        // 会员单篇按 member_discount_percent 折扣（整数分四舍五入），不与活动价叠加（当前资源只有基础价，无活动价字段）
        $membership = new MembershipService();
        if ($membership->isActiveMember($userId)) {
            $priceCents = $membership->applySinglePurchaseDiscount($priceCents);
        }

        return [
            $priceCents,
            (string) $resource['title'],
        ];
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function resolveVipPlan(int $planId): array
    {
        $plan = Db::table('vip_plan')->where('plan_id', $planId)->find();
        if ($plan === null) {
            InputValidator::failField('biz_id', '会员计划不存在', 40002);
        }
        if ((int) $plan['is_on_sale'] !== 1) {
            throw new BusinessException(422, 42205, '会员计划不可购买');
        }

        return [
            InputValidator::centsFromDecimal((string) ($plan['price'] ?? '0.00')),
            (string) $plan['name'],
        ];
    }

    public function listMine(int $userId, array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('order')->where('user_id', $userId);
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::enumValue('status', $status, self::STATUS_ENUM));
        }
        $bizType = $filters['biz_type'] ?? '';
        if ($bizType !== null && $bizType !== '') {
            $query->where('biz_type', InputValidator::enumValue('biz_type', $bizType, self::BIZ_TYPE_ENUM));
        }

        $total = (int) $query->count();
        $rows = $query->order('order_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        $titles = $this->bizTitles($rows);
        $paidMap = $this->paidAtMap($rows);

        $list = [];
        foreach ($rows as $row) {
            $id = (int) $row['order_id'];
            $list[] = $this->formatOrder($row, $titles[$id] ?? null, $paidMap[$id] ?? null);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function detailForUser(int $userId, int $orderId): array
    {
        return $this->formatDetail($this->findOwnedOrFail($userId, $orderId));
    }

    public function statusForUser(int $userId, int $orderId): array
    {
        $row = $this->findOwnedOrFail($userId, $orderId);
        if ((string) $row['status'] === 'created') {
            try {
                (new PaymentService())->syncOrderOnQuery($orderId);
            } catch (\Throwable $e) {
                Log::warning(sprintf(
                    'order status query sync skipped order_id=%d class=%s',
                    $orderId,
                    get_class($e)
                ));
            }
            $row = $this->findOwnedOrFail($userId, $orderId);
        }
        $paidAt = $this->paidAtMap([$row]);
        $orderIdValue = (int) $row['order_id'];

        return [
            'order_id'            => $orderIdValue,
            'order_no'            => (string) $row['order_no'],
            'status'              => (string) $row['status'],
            'paid_at'             => $paidAt[$orderIdValue] ?? null,
            'entitlement_granted' => $this->isEntitlementGranted($row),
            'updated_at'          => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * POST /api/orders/{order_id}/query（契约 OrderSyncData）：
     * 先校验订单归属（非本人 404/40401），再按 provider/scene 复用 PaymentService::syncOrderOnQuery 主动查单补单，
     * 返回最新订单详情 + 渠道交易状态摘要。同步错误（金额不一致 422/42206、上游 500/50002）按契约抛出。
     *
     * @return array<string, mixed>
     */
    public function queryForUser(
        int $userId,
        int $orderId,
        string $provider = 'wechat',
        string $scene = 'mp_weixin_jsapi',
        ?string $idempotencyKey = null
    ): array {
        $this->findOwnedOrFail($userId, $orderId);
        if ($provider === 'alipay') {
            if ($scene !== 'h5_alipay_wap') {
                InputValidator::failField('scene', '支付宝查单场景仅支持 h5_alipay_wap', 40002);
            }
        } elseif ($provider === 'wechat') {
            if (!in_array($scene, self::WECHAT_QUERY_SCENES, true)) {
                InputValidator::failField('scene', '微信查单场景非法', 40002);
            }
        } else {
            InputValidator::failField('provider', '支付渠道不支持', 40002);
        }

        $idem = $this->beginQueryIdempotency($provider, $userId, $orderId, $idempotencyKey);
        if ($idem['cached'] !== null) {
            return $idem['cached'];
        }

        $sync = (new PaymentService())->syncOrderOnQuery($orderId, $provider, $scene);
        $row = $this->findOwnedOrFail($userId, $orderId);

        $tradeState = $sync['provider_trade_state'] ?? null;
        if (!is_string($tradeState) || !in_array($tradeState, self::TRADE_STATE_ENUM, true)) {
            $tradeState = null;
        }

        $result = [
            'order'                => $this->formatDetail($row),
            'provider'             => $provider,
            'provider_trade_state' => $tradeState,
            'entitlement_granted'  => $this->isEntitlementGranted($row),
            'synced_at'            => date('c'),
        ];
        $this->finishQueryIdempotency($idem, $result);

        return $result;
    }

    /**
     * POST /api/payments/alipay/query（contract alipayQuery）：支付宝主动查单，返回 OrderSyncData（provider=alipay）。
     *
     * @return array<string, mixed>
     */
    public function alipayQueryForUser(int $userId, int $orderId, ?string $idempotencyKey = null): array
    {
        return $this->queryForUser($userId, $orderId, 'alipay', 'h5_alipay_wap', $idempotencyKey);
    }

    /**
     * @return array{cache_key: ?string, request_hash: ?string, cached: ?array}
     */
    private function beginQueryIdempotency(string $provider, int $userId, int $orderId, ?string $key): array
    {
        if ($key === null || trim($key) === '') {
            return ['cache_key' => null, 'request_hash' => null, 'cached' => null];
        }
        $key = trim($key);
        if (strlen($key) < 8 || strlen($key) > 64) {
            InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
        }
        $route = $provider === 'alipay' ? 'alipay_query' : 'order_query';
        $cacheKey = 'idem:' . $route . ':' . $userId . ':' . hash('sha256', $key);
        $requestHash = hash('sha256', (string) json_encode(['order_id' => $orderId]));
        $cached = Cache::store()->get($cacheKey);
        if (is_array($cached) && isset($cached['request_hash'], $cached['data'])) {
            if (!hash_equals((string) $cached['request_hash'], $requestHash)) {
                throw new BusinessException(409, 40901, 'Idempotency-Key 冲突：请求体不一致');
            }

            return ['cache_key' => $cacheKey, 'request_hash' => $requestHash, 'cached' => $cached['data']];
        }

        return ['cache_key' => $cacheKey, 'request_hash' => $requestHash, 'cached' => null];
    }

    /**
     * @param array{cache_key: ?string, request_hash: ?string, cached: ?array} $idem
     * @param array<string, mixed> $data
     */
    private function finishQueryIdempotency(array $idem, array $data): void
    {
        $cacheKey = $idem['cache_key'] ?? null;
        if ($cacheKey === null) {
            return;
        }
        $ttl = max(60, (int) config('order.idempotency_ttl', 86400));
        Cache::store()->set((string) $cacheKey, [
            'request_hash' => (string) ($idem['request_hash'] ?? ''),
            'data'         => $data,
        ], $ttl);
    }

    private function findOwnedOrFail(int $userId, int $orderId): array
    {
        $row = Db::table('order')
            ->where('order_id', $orderId)
            ->where('user_id', $userId)
            ->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '订单不存在');
        }

        return $row;
    }

    private function formatDetail(array $row): array
    {
        $orderId = (int) $row['order_id'];
        $titles = $this->bizTitles([$row]);
        $paidMap = $this->paidAtMap([$row]);
        $out = $this->formatOrder($row, $titles[$orderId] ?? null, $paidMap[$orderId] ?? null);

        $paymentRow = Db::table('payment_record')
            ->where('order_id', $orderId)
            ->order('payment_id', 'desc')
            ->find();
        $out['payment'] = $paymentRow === null ? null : [
            'provider' => (string) $paymentRow['provider'],
            'status'   => (string) $paymentRow['status'],
            'paid_at'  => isset($paymentRow['paid_at']) && $paymentRow['paid_at'] !== null
                ? TimeFormat::rfc3339((string) $paymentRow['paid_at'])
                : null,
        ];
        $out['entitlement_granted'] = $this->isEntitlementGranted($row);
        $entitlement = Db::table('entitlement')
            ->whereIn('source_type', ['order', 'membership'])
            ->where('source_id', $orderId)
            ->order('entitlement_id', 'desc')
            ->find();
        $out['entitlement_expire_at'] = ($entitlement !== null && isset($entitlement['expire_at']) && $entitlement['expire_at'] !== null)
            ? TimeFormat::rfc3339((string) $entitlement['expire_at'])
            : null;

        return $out;
    }

    private function formatOrder(array $row, ?string $bizTitle, ?string $paidAt): array
    {
        $status = (string) $row['status'];
        $expiresAt = null;
        if ($status === 'created') {
            $minutes = (int) config('order.pay_timeout_minutes', 30);
            $createdTs = strtotime((string) $row['created_at']);
            if ($createdTs !== false) {
                $expiresAt = date('c', $createdTs + $minutes * 60);
            }
        }

        return [
            'order_id'     => (int) $row['order_id'],
            'order_no'     => (string) $row['order_no'],
            'biz_type'     => (string) $row['biz_type'],
            'biz_id'       => (int) $row['biz_id'],
            'biz_title'    => $bizTitle,
            'amount_cents' => InputValidator::centsFromDecimal((string) ($row['amount'] ?? '0.00')),
            'status'       => $status,
            'created_at'   => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'   => TimeFormat::rfc3339((string) $row['updated_at']),
            'paid_at'      => $paidAt,
            'expires_at'   => $expiresAt,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function bizTitles(array $rows): array
    {
        $resourceIds = [];
        $planIds = [];
        foreach ($rows as $row) {
            if ((string) $row['biz_type'] === 'resource') {
                $resourceIds[] = (int) $row['biz_id'];
            } elseif ((string) $row['biz_type'] === 'vip') {
                $planIds[] = (int) $row['biz_id'];
            }
        }
        $map = [];
        if ($resourceIds !== []) {
            foreach (Db::table('resource')->whereIn('resource_id', array_values(array_unique($resourceIds)))
                ->field('resource_id,title')->select()->toArray() as $r) {
                $map['resource:' . (int) $r['resource_id']] = (string) $r['title'];
            }
        }
        if ($planIds !== []) {
            foreach (Db::table('vip_plan')->whereIn('plan_id', array_values(array_unique($planIds)))
                ->field('plan_id,name')->select()->toArray() as $p) {
                $map['vip:' . (int) $p['plan_id']] = (string) $p['name'];
            }
        }
        $out = [];
        foreach ($rows as $row) {
            $key = (string) $row['biz_type'] . ':' . (int) $row['biz_id'];
            $out[(int) $row['order_id']] = $map[$key] ?? null;
        }

        return $out;
    }

    /**
     * @return array<int, string>
     */
    private function paidAtMap(array $rows): array
    {
        $ids = array_values(array_unique(array_map(fn ($r) => (int) $r['order_id'], $rows)));
        if ($ids === []) {
            return [];
        }
        $records = Db::table('payment_record')
            ->whereIn('order_id', $ids)
            ->where('status', 'success')
            ->whereNotNull('paid_at')
            ->order('payment_id', 'desc')
            ->select()
            ->toArray();
        $map = [];
        foreach ($records as $record) {
            $oid = (int) $record['order_id'];
            if (!isset($map[$oid]) && $record['paid_at'] !== null) {
                $map[$oid] = TimeFormat::rfc3339((string) $record['paid_at']);
            }
        }

        return $map;
    }

    private function isEntitlementGranted(array $order): bool
    {
        if ((string) $order['status'] === 'fulfilled') {
            return true;
        }
        $orderId = (int) $order['order_id'];

        return (int) Db::table('entitlement')
            ->whereIn('source_type', ['order', 'membership'])
            ->where('source_id', $orderId)
            ->count() > 0;
    }

    private function generateOrderNo(): string
    {
        return date('YmdHis') . strtoupper(bin2hex(random_bytes(5)));
    }

    private function channelOfPlatform(string $platform): string
    {
        return match ($platform) {
            'mp-weixin' => 'mp-weixin',
            'ios', 'android', 'harmony' => 'app',
            default => 'h5',
        };
    }
}
