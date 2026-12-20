<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\payment\AlipayClient;
use app\payment\PaymentAmount;
use app\payment\PaymentChannelFactory;
use app\payment\PaymentProvider;
use app\payment\WechatPayClient;
use app\support\InputValidator;
use app\support\PurchaseGuidance;
use app\support\VipPlanDuration;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * 支付核心：微信小程序 JSAPI + 微信 H5（公众号 JSAPI/MWEB）与支付宝 WAP。
 * 下单/回调/查单按 provider + scene 经 PaymentChannelFactory 分发，不推翻既有结构；
 * 金额全程整数分；履约事务：payment_record(success, transaction_id 唯一) + order(fulfilled) + entitlement 同事务；
 * 重复回调/查单只履约一次；凭据缺失仅在 PAYMENT_MOCK_ENABLED=true 时走 mock 并显式标记 mock=true。
 */
class PaymentService
{
    public const PROVIDER = 'wechat';
    public const PROVIDER_ALIPAY = 'alipay';
    public const SCENE = 'mp_weixin_jsapi';
    public const SCENE_H5_JSAPI = 'h5_weixin_jsapi';
    public const SCENE_H5_MWEB = 'h5_weixin_mweb';
    public const SCENE_ALIPAY_WAP = 'h5_alipay_wap';
    public const WECHAT_H5_SCENES = [self::SCENE_H5_JSAPI, self::SCENE_H5_MWEB];
    public const ALIPAY_TRADE_STATE_ENUM = ['WAIT_BUYER_PAY', 'TRADE_CLOSED', 'TRADE_SUCCESS', 'TRADE_FINISHED'];

    private WechatPayClient $client;

    public function __construct(?WechatPayClient $client = null)
    {
        $this->client = $client ?? new WechatPayClient();
    }

    /**
     * POST /api/orders/{order_id}/jsapi （兼容契约 POST /api/payments/jsapi/prepay）。
     *
     * @return array<string, mixed>
     */
    public function jsapiPrepay(int $userId, int $orderId, string $platform, string $os): array
    {
        PurchaseGuidance::assertPurchasable($platform, $os);
        $this->client->assertConfigUsable();

        $order = $this->findOwnedOrderOrFail($userId, $orderId);
        $status = (string) $order['status'];
        if ($status !== 'created') {
            throw new BusinessException(409, 40902, '订单当前状态不可支付');
        }
        $expiresTs = $this->orderExpiresTs($order);
        if ($expiresTs <= time()) {
            throw new BusinessException(409, 40902, '订单已过期，不可支付');
        }

        $cacheKey = 'jsapi_prepay:' . $orderId;
        $cached = Cache::store()->get($cacheKey);
        if (is_array($cached) && isset($cached['expires_at']) && strtotime((string) $cached['expires_at']) > time()) {
            return $cached;
        }

        $amountCents = InputValidator::centsFromDecimal((string) $order['amount']);
        $expiresAt = date('c', $expiresTs);
        $mock = $this->client->isMock();
        if ($mock) {
            $appId = $this->client->appId() !== '' ? $this->client->appId() : 'mock_mp_weixin_appid';
            $prepayId = 'mock_prepay_' . $orderId . '_' . bin2hex(random_bytes(6));
            $params = $this->mockJsapiParams($appId, $prepayId);
            Log::warning(sprintf('wechat pay jsapi prepay mock mode order_id=%d', $orderId));
        } else {
            $openid = trim((string) Db::table('user_auth')
                ->where('user_id', $userId)
                ->where('platform', 'mp-weixin')
                ->value('openid'));
            if ($openid === '') {
                InputValidator::failField('openid', '用户未绑定微信小程序身份');
            }
            $description = $this->orderTitle($order);
            $prepayId = $this->client->prepayJsapi(
                (string) $order['order_no'],
                $amountCents,
                $description,
                $openid,
                $expiresAt,
                $this->client->notifyUrl()
            );
            $params = $this->client->jsapiPayParams($this->client->appId(), $prepayId);
        }

        $result = [
            'order_id'    => (int) $order['order_id'],
            'order_no'    => (string) $order['order_no'],
            'provider'    => self::PROVIDER,
            'scene'       => self::SCENE,
            'prepay_id'   => $prepayId,
            'jsapi_params'=> $params,
            'expires_at'  => $expiresAt,
            'mock'        => $mock,
        ];
        $ttl = max(60, $expiresTs - time());
        Cache::store()->set($cacheKey, $result, $ttl);
        $this->rememberPayScene($orderId, self::SCENE, $ttl);

        return $result;
    }

    /**
     * POST /api/payments/wechat/h5/prepay（contract wechatH5Prepay）：
     * scene=h5_weixin_jsapi（公众号 JSAPI，需 user_auth(platform=h5) openid）或 h5_weixin_mweb（无 openid）。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function wechatH5Prepay(
        int $userId,
        array $data,
        string $platform,
        string $os,
        ?string $idempotencyKey = null,
        string $clientIp = ''
    ): array {
        PurchaseGuidance::assertH5Purchasable($platform);
        if (!array_key_exists('order_id', $data) || $data['order_id'] === null || $data['order_id'] === '') {
            InputValidator::failField('order_id', 'order_id 必填');
        }
        $orderId = InputValidator::intValue('order_id', $data['order_id'], 1);
        $scene = InputValidator::requireEnum($data, 'scene', self::WECHAT_H5_SCENES);

        $idem = $this->beginIdempotency('wechat_h5_prepay', $userId, $idempotencyKey, [
            'order_id' => $orderId,
            'scene'    => $scene,
        ]);
        if ($idem['cached'] !== null) {
            return $idem['cached'];
        }

        $provider = PaymentChannelFactory::make(self::PROVIDER, $scene);
        if (!$provider instanceof WechatPayClient) {
            throw new BusinessException(422, 42207, '当前支付通道不可用');
        }
        $provider->assertConfigUsable();

        $order = $this->findOwnedOrderOrFail($userId, $orderId);
        $this->assertPayableOrder($order);
        $amountCents = $this->orderAmountCents($order);
        $expiresTs = $this->orderExpiresTs($order);
        $expiresAt = date('c', $expiresTs);

        $orderCacheKey = 'wechat_h5_prepay:' . $scene . ':' . $orderId;
        $cached = Cache::store()->get($orderCacheKey);
        if (is_array($cached) && isset($cached['expires_at']) && strtotime((string) $cached['expires_at']) > time()) {
            $this->finishIdempotency($idem, $cached);

            return $cached;
        }

        $mock = $provider->isMock();
        $jsapiParams = null;
        $mwebUrl = null;
        $prepayId = null;
        if ($scene === self::SCENE_H5_JSAPI) {
            $openid = trim((string) Db::table('user_auth')
                ->where('user_id', $userId)
                ->where('platform', 'h5')
                ->value('openid'));
            if ($openid === '') {
                InputValidator::failField('openid', '用户未完成 H5 微信授权，缺少公众号 openid', 42212);
            }
        } else {
            $openid = '';
        }

        if ($mock) {
            $appId = $provider->appId() !== '' ? $provider->appId() : 'mock_h5_weixin_appid';
            $prepayId = 'mock_prepay_' . $orderId . '_' . bin2hex(random_bytes(6));
            if ($scene === self::SCENE_H5_JSAPI) {
                $jsapiParams = $this->mockJsapiParams($appId, $prepayId);
            } else {
                $mwebUrl = 'https://wx.tenpay.com/cgi-bin/mmpayweb-bin/checkmweb?prepay_id='
                    . rawurlencode($prepayId) . '&mock=1';
            }
            Log::warning(sprintf('wechat pay h5 prepay mock mode order_id=%d scene=%s', $orderId, $scene));
        } else {
            $description = $this->orderTitle($order);
            if ($scene === self::SCENE_H5_JSAPI) {
                $prepayId = $provider->prepayJsapi(
                    (string) $order['order_no'],
                    $amountCents,
                    $description,
                    $openid,
                    $expiresAt,
                    $provider->notifyUrl()
                );
                $jsapiParams = $provider->jsapiPayParams($provider->appId(), $prepayId);
                $mwebUrl = null;
            } else {
                $prepayId = null;
                $jsapiParams = null;
                $mwebUrl = $provider->prepayMweb(
                    (string) $order['order_no'],
                    $amountCents,
                    $description,
                    $clientIp,
                    $expiresAt,
                    $provider->notifyUrl()
                );
            }
        }

        $result = [
            'order_id'     => (int) $order['order_id'],
            'order_no'     => (string) $order['order_no'],
            'provider'     => self::PROVIDER,
            'scene'        => $scene,
            'prepay_id'    => $prepayId,
            'jsapi_params' => $jsapiParams,
            'mweb_url'     => $mwebUrl,
            'expires_at'   => $expiresAt,
            'mock'         => $mock,
        ];
        $ttl = max(60, $expiresTs - time());
        Cache::store()->set($orderCacheKey, $result, $ttl);
        $this->rememberPayScene($orderId, $scene, $ttl);
        $this->finishIdempotency($idem, $result);

        return $result;
    }

    /**
     * POST /api/payments/alipay/wap/prepay（contract alipayWapPrepay）：支付宝手机网站支付。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function alipayWapPrepay(
        int $userId,
        array $data,
        string $platform,
        string $os,
        ?string $idempotencyKey = null
    ): array {
        PurchaseGuidance::assertH5Purchasable($platform);
        if (!array_key_exists('order_id', $data) || $data['order_id'] === null || $data['order_id'] === '') {
            InputValidator::failField('order_id', 'order_id 必填');
        }
        $orderId = InputValidator::intValue('order_id', $data['order_id'], 1);

        $idem = $this->beginIdempotency('alipay_wap_prepay', $userId, $idempotencyKey, [
            'order_id' => $orderId,
        ]);
        if ($idem['cached'] !== null) {
            return $idem['cached'];
        }

        $provider = PaymentChannelFactory::make(self::PROVIDER_ALIPAY, self::SCENE_ALIPAY_WAP);
        if (!$provider instanceof AlipayClient) {
            throw new BusinessException(422, 42207, '当前支付通道不可用');
        }
        $provider->assertConfigUsable();

        $order = $this->findOwnedOrderOrFail($userId, $orderId);
        $this->assertPayableOrder($order);
        $amountCents = $this->orderAmountCents($order);
        $expiresTs = $this->orderExpiresTs($order);
        $expiresAt = date('c', $expiresTs);

        $orderCacheKey = 'alipay_wap_prepay:' . $orderId;
        $cached = Cache::store()->get($orderCacheKey);
        if (is_array($cached) && isset($cached['expires_at']) && strtotime((string) $cached['expires_at']) > time()) {
            $this->finishIdempotency($idem, $cached);

            return $cached;
        }

        $mock = $provider->isMock();
        if ($mock) {
            $payUrl = 'https://mock.alipay.local/gateway.do?method=alipay.trade.wap.pay&out_trade_no='
                . rawurlencode((string) $order['order_no'])
                . '&amount_cents=' . $amountCents . '&mock=1';
            Log::warning(sprintf('alipay wap prepay mock mode order_id=%d', $orderId));
        } else {
            $payUrl = $provider->buildWapPayUrl(
                (string) $order['order_no'],
                $amountCents,
                $this->orderTitle($order),
                $expiresAt,
                $provider->notifyUrl()
            );
        }

        $result = [
            'order_id'   => (int) $order['order_id'],
            'order_no'   => (string) $order['order_no'],
            'provider'   => self::PROVIDER_ALIPAY,
            'scene'      => self::SCENE_ALIPAY_WAP,
            'pay_url'    => $payUrl,
            'expires_at' => $expiresAt,
            'mock'       => $mock,
        ];
        $ttl = max(60, $expiresTs - time());
        Cache::store()->set($orderCacheKey, $result, $ttl);
        $this->finishIdempotency($idem, $result);

        return $result;
    }

    /**
     * 微信支付 v3 回调：验签 → AES-256-GCM 解密 → 校验 → 幂等履约 → 审计。
     * 返回非统一 Envelope 的微信协议应答：{http_status, body:{code,message}}。
     *
     * @param array<string, mixed> $headers
     * @return array{http_status: int, body: array{code: string, message: string}}
     */
    public function handleWechatNotify(array $headers, string $rawBody): array
    {
        $notifyClient = $this->wechatNotifyClient();
        $mockMode = $notifyClient->isMock();
        if ($mockMode) {
            if (!$notifyClient->isMockAllowed()) {
                Log::warning('wechat notify rejected: mock mode is disabled');

                return $this->notifyAck(401, 'FAIL', '验签失败');
            }
            Log::warning('wechat notify mock mode accepted (PAYMENT_MOCK_ENABLED=true)');
        } elseif (!$notifyClient->verifyNotifySignature($headers, $rawBody)) {
            Log::warning('wechat notify signature verification failed');

            return $this->notifyAck(401, 'FAIL', '验签失败');
        }
        $body = json_decode($rawBody, true);
        if (!is_array($body)) {
            Log::warning('wechat notify invalid json body');

            return $this->notifyAck(400, 'FAIL', '报文非法');
        }
        if ($mockMode) {
            $resource = $body['resource'] ?? $body;
            $txn = is_array($resource) ? $resource : null;
            if (is_array($txn) && isset($txn['resource']) && is_array($txn['resource'])) {
                $txn = $txn['resource'];
            }
        } else {
            $eventType = (string) ($body['event_type'] ?? '');
            if ($eventType !== '' && $eventType !== 'TRANSACTION.SUCCESS') {
                Log::warning('wechat notify unexpected event_type');

                return $this->notifyAck(400, 'FAIL', '事件类型不支持');
            }
            $resource = $body['resource'] ?? null;
            if (!is_array($resource)) {
                Log::warning('wechat notify missing resource');

                return $this->notifyAck(400, 'FAIL', '报文非法');
            }
            $txn = $notifyClient->decryptNotifyResource($resource);
            if ($txn === null) {
                Log::warning('wechat notify resource decrypt failed');

                return $this->notifyAck(401, 'FAIL', '解密失败');
            }
        }
        if (!is_array($txn)) {
            Log::warning('wechat notify transaction payload missing');

            return $this->notifyAck(400, 'FAIL', '报文非法');
        }

        $outTradeNo = trim((string) ($txn['out_trade_no'] ?? ''));
        $transactionId = trim((string) ($txn['transaction_id'] ?? ''));
        $tradeState = strtoupper(trim((string) ($txn['trade_state'] ?? '')));
        $amountPayload = $txn['amount'] ?? null;
        $currency = is_array($amountPayload) ? strtoupper(trim((string) ($amountPayload['currency'] ?? ''))) : '';
        $total = is_array($amountPayload) && isset($amountPayload['total']) ? (int) $amountPayload['total'] : -1;
        $mchid = trim((string) ($txn['mchid'] ?? ''));
        $appid = trim((string) ($txn['appid'] ?? ''));
        if ($outTradeNo === '' || $transactionId === '' || $tradeState === '' || $total < 0) {
            Log::warning('wechat notify transaction payload invalid');

            return $this->notifyAck(400, 'FAIL', '报文非法');
        }
        if ($tradeState !== 'SUCCESS') {
            Log::warning('wechat notify trade_state not SUCCESS');

            return $this->notifyAck(400, 'FAIL', '支付状态非成功');
        }
        if ($currency !== 'CNY') {
            Log::warning('wechat notify currency mismatch');

            return $this->notifyAck(400, 'FAIL', '币种不一致');
        }

        $order = Db::table('order')->where('order_no', $outTradeNo)->find();
        if ($order === null) {
            Log::error(sprintf('wechat notify order not found order_no=%s', $outTradeNo));

            return $this->notifyAck(400, 'FAIL', '订单不存在');
        }
        $scene = $this->resolveWechatScene((int) $order['order_id'], $appid, $mchid, $mockMode);
        if ($scene === null) {
            Log::warning('wechat notify mchid/appid mismatch for configured scenes');

            return $this->notifyAck(400, 'FAIL', '商户号或 AppID 不一致');
        }
        $orderCents = PaymentAmount::centsFromDecimalStrict((string) $order['amount']) ?? -1;
        if ($orderCents <= 0 || $orderCents !== $total) {
            $this->recordRejected($order, $transactionId, $orderCents, $total, 'notify');

            return $this->notifyAck(400, 'FAIL', '金额不一致');
        }

        try {
            $result = $this->applyPaidTransaction(
                (int) $order['order_id'],
                $transactionId,
                $total,
                $currency,
                isset($txn['success_time']) ? (string) $txn['success_time'] : null,
                'notify',
                self::PROVIDER
            );
        } catch (BusinessException $e) {
            Log::error(sprintf(
                'wechat notify business reject order_id=%d biz_code=%d',
                (int) $order['order_id'],
                $e->getBizCode()
            ));
            if ($e->getBizCode() === 42206) {
                $this->recordRejected($order, $transactionId, $orderCents, $total, 'notify');
            }

            return $this->notifyAck(400, 'FAIL', '业务校验失败');
        } catch (\Throwable $e) {
            Log::error(sprintf(
                'wechat notify internal error order_id=%d class=%s',
                (int) $order['order_id'],
                get_class($e)
            ));

            return $this->notifyAck(500, 'FAIL', '系统异常');
        }

        if (!$result['duplicate']) {
            (new AuditService())->write(
                0,
                'payment.notify',
                'order',
                (string) $order['order_id'],
                null,
                [
                    'order_no'          => (string) $order['order_no'],
                    'provider'          => self::PROVIDER,
                    'scene'             => $scene,
                    'transaction_id'    => $transactionId,
                    'amount_cents'      => $total,
                    'order_status'      => 'fulfilled',
                    'entitlement_count' => (int) $result['entitlement_count'],
                    'source'            => 'notify',
                ]
            );
        }

        return $this->notifyAck(200, 'SUCCESS', '成功');
    }

    /**
     * 支付宝异步通知（application/x-www-form-urlencoded，外部协议）：
     * RSA2 验签 → app_id/金额/状态校验 → transaction_id 幂等履约 → 纯文本 success/fail。
     *
     * @param array<string, mixed> $params
     * @return array{http_status: int, body: string}
     */
    public function handleAlipayNotify(array $params): array
    {
        $client = PaymentChannelFactory::make(self::PROVIDER_ALIPAY, self::SCENE_ALIPAY_WAP);
        if (!$client instanceof AlipayClient) {
            return ['http_status' => 400, 'body' => 'fail'];
        }
        $mock = $client->isMock();
        if ($mock) {
            if (!$client->isMockAllowed() || (string) ($params['mock'] ?? '') !== '1') {
                Log::warning('alipay notify rejected: mock mode disabled or mock flag missing');

                return ['http_status' => 400, 'body' => 'fail'];
            }
            Log::warning('alipay notify mock mode accepted (PAYMENT_MOCK_ENABLED=true, mock=1)');
        } elseif (!$client->verifyNotify($params)) {
            Log::warning('alipay notify signature verification failed (mapped 422/42208)');

            return ['http_status' => 400, 'body' => 'fail'];
        }

        $outTradeNo = trim((string) ($params['out_trade_no'] ?? ''));
        $tradeNo = trim((string) ($params['trade_no'] ?? ''));
        $tradeStatus = strtoupper(trim((string) ($params['trade_status'] ?? '')));
        $totalAmount = trim((string) ($params['total_amount'] ?? ''));
        $appId = trim((string) ($params['app_id'] ?? ''));
        if ($outTradeNo === '' || $tradeNo === '' || $tradeStatus === '' || $totalAmount === '' || $appId === '') {
            Log::warning('alipay notify missing required fields');

            return ['http_status' => 400, 'body' => 'fail'];
        }
        $configuredApp = $client->appId();
        if ($configuredApp !== '' && $appId !== $configuredApp) {
            Log::warning('alipay notify app_id mismatch');

            return ['http_status' => 400, 'body' => 'fail'];
        }
        $order = Db::table('order')->where('order_no', $outTradeNo)->find();
        if ($order === null) {
            Log::error(sprintf('alipay notify order not found order_no=%s', $outTradeNo));

            return ['http_status' => 400, 'body' => 'fail'];
        }
        $orderCents = PaymentAmount::centsFromDecimalStrict((string) $order['amount']) ?? -1;
        $providerCents = PaymentAmount::yuanToCents($totalAmount);
        if ($orderCents <= 0 || $providerCents === null || $providerCents !== $orderCents) {
            $this->recordRejected(
                $order,
                $tradeNo,
                $orderCents,
                $providerCents ?? -1,
                'notify',
                'payment.alipay_notify_rejected',
                self::PROVIDER_ALIPAY
            );

            return ['http_status' => 400, 'body' => 'fail'];
        }
        if (!in_array($tradeStatus, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true)) {
            Log::info(sprintf('alipay notify non-success status=%s order_id=%d', $tradeStatus, (int) $order['order_id']));

            return ['http_status' => 200, 'body' => 'success'];
        }

        try {
            $result = $this->applyPaidTransaction(
                (int) $order['order_id'],
                $tradeNo,
                $orderCents,
                'CNY',
                isset($params['gmt_payment']) ? (string) $params['gmt_payment'] : null,
                'notify',
                self::PROVIDER_ALIPAY
            );
        } catch (BusinessException $e) {
            Log::error(sprintf(
                'alipay notify business reject order_id=%d biz_code=%d',
                (int) $order['order_id'],
                $e->getBizCode()
            ));
            if (in_array($e->getBizCode(), [42206, 40902], true)) {
                $this->recordRejected(
                    $order,
                    $tradeNo,
                    $orderCents,
                    $providerCents,
                    'notify',
                    'payment.alipay_notify_rejected',
                    self::PROVIDER_ALIPAY
                );
            }

            return ['http_status' => 400, 'body' => 'fail'];
        } catch (\Throwable $e) {
            Log::error(sprintf(
                'alipay notify internal error order_id=%d class=%s',
                (int) $order['order_id'],
                get_class($e)
            ));

            return ['http_status' => 500, 'body' => 'fail'];
        }

        if (!$result['duplicate']) {
            (new AuditService())->write(
                0,
                'payment.alipay_notify',
                'order',
                (string) $order['order_id'],
                null,
                [
                    'order_no'          => (string) $order['order_no'],
                    'provider'          => self::PROVIDER_ALIPAY,
                    'transaction_id'    => $tradeNo,
                    'amount_cents'      => $orderCents,
                    'order_status'      => 'fulfilled',
                    'entitlement_count' => (int) $result['entitlement_count'],
                    'source'            => 'notify',
                ]
            );
        }

        return ['http_status' => 200, 'body' => 'success'];
    }

    /**
     * 订单 pending(created/paid) 时主动查单：SUCCESS 履约、CLOSED 关闭；mock 模式不改状态。
     *
     * @return array<string, mixed>
     */
    public function syncOrderOnQuery(int $orderId, string $provider = self::PROVIDER, string $scene = self::SCENE): array
    {
        $order = Db::table('order')->where('order_id', $orderId)->find();
        if ($order === null) {
            throw new BusinessException(404, 40401, '订单不存在');
        }
        if ($provider === self::PROVIDER_ALIPAY) {
            return $this->syncAlipayOrderOnQuery($order, $scene);
        }
        if ($provider !== self::PROVIDER) {
            throw new BusinessException(422, 40002, '支付渠道不支持');
        }
        PaymentChannelFactory::assertSupported($provider, $scene);
        $client = $scene === self::SCENE
            ? $this->client
            : PaymentChannelFactory::make($provider, $scene);
        if (!$client instanceof WechatPayClient) {
            throw new BusinessException(422, 40002, '微信支付场景非法');
        }
        if ($client->isMock() && !$client->isMockAllowed()) {
            throw new BusinessException(422, 42209, '支付配置缺失/未启用');
        }
        $state = (string) $order['status'];
        if (!in_array($state, ['created', 'paid'], true)) {
            return [
                'order'              => $order,
                'provider'           => self::PROVIDER,
                'provider_trade_state' => null,
                'synced'             => false,
                'mock'               => $client->isMock(),
            ];
        }

        $result = $client->queryByOutTradeNo((string) $order['order_no']);
        if (!empty($result['mock'])) {
            Log::warning(sprintf('wechat query mock mode order_id=%d scene=%s', $orderId, $scene));

            return [
                'order'              => $order,
                'provider'           => self::PROVIDER,
                'provider_trade_state' => null,
                'synced'             => false,
                'mock'               => true,
            ];
        }
        if (empty($result['found'])) {
            return [
                'order'              => $order,
                'provider'           => self::PROVIDER,
                'provider_trade_state' => null,
                'synced'             => false,
                'mock'               => false,
            ];
        }

        $tradeState = $result['trade_state'] !== null ? (string) $result['trade_state'] : null;
        if ($tradeState === 'SUCCESS') {
            $transactionId = trim((string) ($result['transaction_id'] ?? ''));
            if ($transactionId === '') {
                throw new BusinessException(500, 50002, '微信支付查单缺少交易号');
            }
            $configuredMch = $client->mchId();
            $configuredApp = $client->appId();
            if ($configuredMch !== '' && (string) ($result['mchid'] ?? '') !== '' && (string) $result['mchid'] !== $configuredMch) {
                throw new BusinessException(422, 42206, '商户号不一致');
            }
            if ($configuredApp !== '' && (string) ($result['appid'] ?? '') !== '' && (string) $result['appid'] !== $configuredApp) {
                throw new BusinessException(422, 42206, 'AppID 不一致');
            }
            $orderCents = PaymentAmount::centsFromDecimalStrict((string) $order['amount']) ?? -1;
            $providerCents = $result['amount_cents'];
            $currency = strtoupper((string) ($result['currency'] ?? ''));
            if ($orderCents <= 0 || $providerCents === null || (int) $providerCents !== $orderCents || $currency !== 'CNY') {
                $this->recordRejected($order, $transactionId, $orderCents, (int) ($providerCents ?? -1), 'query');
                throw new BusinessException(422, 42206, '订单金额与支付金额不一致');
            }
            $applied = $this->applyPaidTransaction(
                $orderId,
                $transactionId,
                $orderCents,
                'CNY',
                isset($result['success_time']) ? (string) $result['success_time'] : null,
                'query',
                self::PROVIDER
            );
            if (!$applied['duplicate']) {
                (new AuditService())->write(
                    0,
                    'payment.query_sync',
                    'order',
                    (string) $orderId,
                    null,
                    [
                        'order_no'          => (string) $order['order_no'],
                        'provider'          => self::PROVIDER,
                        'scene'             => $scene,
                        'transaction_id'    => $transactionId,
                        'amount_cents'      => $orderCents,
                        'order_status'      => 'fulfilled',
                        'entitlement_count' => (int) $applied['entitlement_count'],
                        'source'            => 'query',
                    ]
                );
            }

            return [
                'order'              => $this->reloadOrder($orderId),
                'provider'           => self::PROVIDER,
                'provider_trade_state' => $tradeState,
                'synced'             => true,
                'duplicate'          => (bool) $applied['duplicate'],
                'mock'               => false,
            ];
        }

        if ($tradeState === 'CLOSED' && $state === 'created') {
            $now = date('Y-m-d H:i:s');
            Db::table('order')
                ->where('order_id', $orderId)
                ->where('status', 'created')
                ->update(['status' => 'closed', 'updated_at' => $now]);
            (new AuditService())->write(
                0,
                'payment.query_sync',
                'order',
                (string) $orderId,
                ['status' => 'created'],
                ['status' => 'closed', 'provider_trade_state' => 'CLOSED', 'source' => 'query']
            );

            return [
                'order'              => $this->reloadOrder($orderId),
                'provider'           => self::PROVIDER,
                'provider_trade_state' => $tradeState,
                'synced'             => true,
                'mock'               => false,
            ];
        }

        return [
            'order'              => $order,
            'provider'           => self::PROVIDER,
            'provider_trade_state' => $tradeState,
            'synced'             => false,
            'mock'               => false,
        ];
    }

    /**
     * 支付宝主动查单补单（alipay.trade.query）：成功履约、TRADE_CLOSED 关单、mock 不改状态。
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function syncAlipayOrderOnQuery(array $order, string $scene): array
    {
        $orderId = (int) $order['order_id'];
        $client = PaymentChannelFactory::make(self::PROVIDER_ALIPAY, $scene);
        if (!$client instanceof AlipayClient) {
            throw new BusinessException(422, 40002, '支付宝场景非法');
        }
        $client->assertConfigUsable();
        $state = (string) $order['status'];
        if (!in_array($state, ['created', 'paid'], true)) {
            return [
                'order'              => $order,
                'provider'           => self::PROVIDER_ALIPAY,
                'provider_trade_state' => null,
                'synced'             => false,
                'mock'               => $client->isMock(),
            ];
        }
        $result = $client->queryByOutTradeNo((string) $order['order_no']);
        if (!empty($result['mock'])) {
            Log::warning(sprintf('alipay query mock mode order_id=%d', $orderId));

            return [
                'order'              => $order,
                'provider'           => self::PROVIDER_ALIPAY,
                'provider_trade_state' => null,
                'synced'             => false,
                'mock'               => true,
            ];
        }
        if (empty($result['found'])) {
            return [
                'order'              => $order,
                'provider'           => self::PROVIDER_ALIPAY,
                'provider_trade_state' => null,
                'synced'             => false,
                'mock'               => false,
            ];
        }
        $tradeStatus = $result['trade_status'] !== null ? (string) $result['trade_status'] : null;
        if ($tradeStatus === 'TRADE_SUCCESS' || $tradeStatus === 'TRADE_FINISHED') {
            $transactionId = trim((string) ($result['transaction_id'] ?? ''));
            if ($transactionId === '') {
                throw new BusinessException(500, 50002, '支付宝查单缺少交易号');
            }
            $orderCents = PaymentAmount::centsFromDecimalStrict((string) $order['amount']) ?? -1;
            $providerCents = $result['amount_cents'];
            $currency = strtoupper((string) ($result['currency'] ?? ''));
            if ($orderCents <= 0 || $providerCents === null || (int) $providerCents !== $orderCents || $currency !== 'CNY') {
                $this->recordRejected(
                    $order,
                    $transactionId,
                    $orderCents,
                    (int) ($providerCents ?? -1),
                    'query',
                    'payment.alipay_query_rejected',
                    self::PROVIDER_ALIPAY
                );
                throw new BusinessException(422, 42206, '订单金额与支付金额不一致');
            }
            $applied = $this->applyPaidTransaction(
                $orderId,
                $transactionId,
                $orderCents,
                'CNY',
                isset($result['success_time']) ? (string) $result['success_time'] : null,
                'query',
                self::PROVIDER_ALIPAY
            );
            if (!$applied['duplicate']) {
                (new AuditService())->write(
                    0,
                    'payment.alipay_query_sync',
                    'order',
                    (string) $orderId,
                    null,
                    [
                        'order_no'          => (string) $order['order_no'],
                        'provider'          => self::PROVIDER_ALIPAY,
                        'transaction_id'    => $transactionId,
                        'amount_cents'      => $orderCents,
                        'order_status'      => 'fulfilled',
                        'entitlement_count' => (int) $applied['entitlement_count'],
                        'source'            => 'query',
                    ]
                );
            }

            return [
                'order'              => $this->reloadOrder($orderId),
                'provider'           => self::PROVIDER_ALIPAY,
                'provider_trade_state' => $tradeStatus,
                'synced'             => true,
                'duplicate'          => (bool) $applied['duplicate'],
                'mock'               => false,
            ];
        }
        if ($tradeStatus === 'TRADE_CLOSED' && $state === 'created') {
            $now = date('Y-m-d H:i:s');
            Db::table('order')
                ->where('order_id', $orderId)
                ->where('status', 'created')
                ->update(['status' => 'closed', 'updated_at' => $now]);
            (new AuditService())->write(
                0,
                'payment.alipay_query_sync',
                'order',
                (string) $orderId,
                ['status' => 'created'],
                ['status' => 'closed', 'provider_trade_state' => 'TRADE_CLOSED', 'provider' => self::PROVIDER_ALIPAY, 'source' => 'query']
            );

            return [
                'order'              => $this->reloadOrder($orderId),
                'provider'           => self::PROVIDER_ALIPAY,
                'provider_trade_state' => $tradeStatus,
                'synced'             => true,
                'mock'               => false,
            ];
        }

        return [
            'order'              => $order,
            'provider'           => self::PROVIDER_ALIPAY,
            'provider_trade_state' => $tradeStatus,
            'synced'             => false,
            'mock'               => false,
        ];
    }

    /**
     * 同事务履约：payment_record(success, transaction_id 唯一) + order(fulfilled) + entitlement。
     *
     * @return array{duplicate: bool, order: array<string, mixed>, entitlement_count: int}
     */
    private function applyPaidTransaction(
        int $orderId,
        string $transactionId,
        int $amountCents,
        string $currency,
        ?string $successTime,
        string $source,
        string $provider = self::PROVIDER
    ): array {
        if (strtoupper($currency) !== 'CNY') {
            throw new BusinessException(422, 42206, '币种不一致');
        }
        if ($transactionId === '') {
            throw new BusinessException(422, 42208, '支付交易号缺失');
        }

        Db::startTrans();
        try {
            $order = Db::table('order')->where('order_id', $orderId)->lock(true)->find();
            if ($order === null) {
                throw new BusinessException(404, 40401, '订单不存在');
            }
            $orderCents = PaymentAmount::centsFromDecimalStrict((string) $order['amount']) ?? -1;
            if ($orderCents <= 0 || $amountCents !== $orderCents) {
                throw new BusinessException(422, 42206, '订单金额与支付金额不一致');
            }

            $existingByTxn = Db::table('payment_record')->where('transaction_id', $transactionId)->find();
            if ($existingByTxn !== null && (int) $existingByTxn['order_id'] !== $orderId) {
                Log::error(sprintf(
                    'payment transaction_id conflict order_id=%d existing_order_id=%d',
                    $orderId,
                    (int) $existingByTxn['order_id']
                ));
                throw new BusinessException(422, 42206, '支付交易号与订单不匹配');
            }

            $status = (string) $order['status'];
            if (!in_array($status, ['created', 'paid', 'fulfilled'], true)) {
                throw new BusinessException(409, 40902, '订单状态不允许履约');
            }

            if (
                $status === 'fulfilled'
                && $existingByTxn !== null
                && (string) $existingByTxn['status'] === 'success'
            ) {
                $paidAt = $existingByTxn['paid_at'] !== null ? (string) $existingByTxn['paid_at'] : date('Y-m-d H:i:s');
                $count = $this->grantEntitlements($order, $paidAt);
                (new RebateService())->settleForOrder($orderId);
                Db::commit();

                return [
                    'duplicate'         => true,
                    'order'             => $this->reloadOrder($orderId),
                    'entitlement_count' => $count,
                ];
            }

            $now = date('Y-m-d H:i:s');
            $paidAt = $this->normalizeSuccessTime($successTime) ?? $now;
            if ($existingByTxn === null) {
                try {
                    Db::table('payment_record')->insert([
                        'order_id'       => $orderId,
                        'provider'       => $provider,
                        'transaction_id' => $transactionId,
                        'amount'         => InputValidator::decimalFromCents($orderCents),
                        'status'         => 'success',
                        'paid_at'        => $paidAt,
                        'created_at'     => $now,
                        'updated_at'     => $now,
                    ]);
                } catch (\Throwable $e) {
                    if (!$this->isDuplicateKey($e)) {
                        throw $e;
                    }
                    $again = Db::table('payment_record')->where('transaction_id', $transactionId)->find();
                    if ($again === null || (int) $again['order_id'] !== $orderId) {
                        throw new BusinessException(409, 40901, '支付记录冲突');
                    }
                }
            } else {
                Db::table('payment_record')
                    ->where('payment_id', (int) $existingByTxn['payment_id'])
                    ->update([
                        'status'     => 'success',
                        'amount'     => InputValidator::decimalFromCents($orderCents),
                        'paid_at'    => $paidAt,
                        'updated_at' => $now,
                    ]);
            }

            Db::table('order')
                ->where('order_id', $orderId)
                ->whereIn('status', ['created', 'paid'])
                ->update(['status' => 'fulfilled', 'updated_at' => $now]);

            $entitlementCount = $this->grantEntitlements($order, $paidAt);
            (new RebateService())->settleForOrder($orderId);
            Db::commit();

            $order['status'] = 'fulfilled';
            $order['updated_at'] = $now;

            return [
                'duplicate'         => false,
                'order'             => $order,
                'entitlement_count' => $entitlementCount,
            ];
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }
    }

    /**
     * 发放权益：单篇 source_type=order/source_id=order_id；会员 source_type=membership/source_id=order_id。
     * 会员不解锁全部付费内容，不写 resource_id=0 全域通配、不做全域放宽；
     * 仅对 published 且 access_mode in (membership,both) 的会员专区资源写逐资源显式权益。
     * 周期按 duration_value/duration_unit/is_lifetime 计算，终身 expire_at=NULL；手动续费按当前有效期末叠加。
     */
    private function grantEntitlements(array $order, string $paidAt): int
    {
        $userId = (int) $order['user_id'];
        $orderId = (int) $order['order_id'];
        $bizType = (string) $order['biz_type'];
        $bizId = (int) $order['biz_id'];

        if ($bizType === 'resource') {
            return $this->insertEntitlement($userId, $bizId, 'order', $orderId, $paidAt, null);
        }
        if ($bizType !== 'vip') {
            return 0;
        }

        $plan = Db::table('vip_plan')->where('plan_id', $bizId)->find();
        if (!is_array($plan)) {
            $plan = ['duration_value' => 30, 'duration_unit' => 'day', 'is_lifetime' => 0];
        }
        if (VipPlanDuration::isLifetime($plan)) {
            $expireAt = null;
        } else {
            [$hasLifetime, $base] = $this->membershipRenewalBase($userId, $paidAt);
            $expireAt = $hasLifetime ? null : VipPlanDuration::expiryFrom($base, $plan);
        }

        // 单条 INSERT IGNORE ... SELECT 批量发放会员专区权益，避免按资源逐条查询/插入的 N+1；
        // 依赖 uk_entitlement(user_id, resource_id, source_type, source_id) 保持重复发放幂等（重复行忽略，返回新增行数）。
        $sql = "INSERT IGNORE INTO `entitlement` "
            . "(`user_id`, `resource_id`, `source_type`, `source_id`, `granted_at`, `expire_at`, `status`, `version`, `updated_at`) "
            . "SELECT ?, `resource_id`, 'membership', ?, ?, ?, 'active', 1, ? FROM `resource` "
            . "WHERE `status` = 'published' AND `access_mode` IN ('membership', 'both')";

        return (int) Db::execute($sql, [
            $userId,
            $orderId,
            $paidAt,
            $expireAt,
            $paidAt,
        ]);
    }

    /**
     * 手动续费基准：已有终身会员直接返回终身；否则基准取 max(支付时间, 当前时间, 现有有效会员权益最晚到期时间)。
     *
     * @return array{0: bool, 1: string}
     */
    private function membershipRenewalBase(int $userId, string $paidAt): array
    {
        $now = date('Y-m-d H:i:s');
        $base = $paidAt > $now ? $paidAt : $now;
        $rows = Db::table('entitlement')
            ->where('user_id', $userId)
            ->where('source_type', 'membership')
            ->where('status', 'active')
            ->whereRaw('(`expire_at` IS NULL OR `expire_at` > ?)', [$now])
            ->field('expire_at')
            ->select()
            ->toArray();
        $maxExpire = null;
        foreach ($rows as $row) {
            if (!isset($row['expire_at']) || $row['expire_at'] === null) {
                return [true, $base];
            }
            $expireAt = (string) $row['expire_at'];
            if ($maxExpire === null || $expireAt > $maxExpire) {
                $maxExpire = $expireAt;
            }
        }
        if ($maxExpire !== null && $maxExpire > $base) {
            $base = $maxExpire;
        }

        return [false, $base];
    }

    private function insertEntitlement(
        int $userId,
        int $resourceId,
        string $sourceType,
        int $sourceId,
        string $grantedAt,
        ?string $expireAt
    ): int {
        $sql = "INSERT IGNORE INTO `entitlement` "
            . "(`user_id`, `resource_id`, `source_type`, `source_id`, `granted_at`, `expire_at`, `status`, `version`, `updated_at`) "
            . "VALUES (?, ?, ?, ?, ?, ?, 'active', 1, ?)";

        return (int) Db::execute($sql, [
            $userId,
            $resourceId,
            $sourceType,
            $sourceId,
            $grantedAt,
            $expireAt,
            $grantedAt,
        ]);
    }

    /**
     * @param array<string, mixed> $order
     */
    private function recordRejected(
        array $order,
        string $transactionId,
        int $orderCents,
        int $providerCents,
        string $source,
        ?string $action = null,
        string $provider = self::PROVIDER
    ): void {
        if ($action === null) {
            if ($provider === self::PROVIDER_ALIPAY) {
                $action = $source === 'notify' ? 'payment.alipay_notify_rejected' : 'payment.alipay_query_rejected';
            } else {
                $action = $source === 'notify' ? 'payment.notify_rejected' : 'payment.query_rejected';
            }
        }
        Log::error(sprintf(
            'payment rejected reason=amount_or_currency_mismatch order_id=%d order_no=%s provider=%s source=%s local_cents=%d provider_cents=%d',
            (int) $order['order_id'],
            (string) $order['order_no'],
            $provider,
            $source,
            $orderCents,
            $providerCents
        ));
        (new AlertService())->notify(
            'payment.rejected',
            '支付金额/币种不一致',
            [
                'order_id'              => (int) $order['order_id'],
                'order_no'              => (string) $order['order_no'],
                'provider'              => $provider,
                'source'                => $source,
                'local_amount_cents'    => $orderCents,
                'provider_amount_cents' => $providerCents,
            ],
            ['dedupe_key' => sprintf('payment.rejected:%d:%s:%s', (int) $order['order_id'], $provider, $source)]
        );
        try {
            (new AuditService())->write(
                0,
                $action,
                'order',
                (string) $order['order_id'],
                null,
                [
                    'order_no'            => (string) $order['order_no'],
                    'provider'            => $provider,
                    'transaction_id'      => $transactionId,
                    'local_amount_cents'  => $orderCents,
                    'provider_amount_cents' => $providerCents,
                    'reason'              => 'amount_or_currency_mismatch',
                    'source'              => $source,
                ]
            );
        } catch (\Throwable $e) {
            // 审计写入失败不覆盖主流程告警
        }
    }

    /**
     * 预支付/查单 Idempotency-Key（24h，按用户+路由+key 保存；同 key 不同请求体 409/40901）。
     *
     * @param array<string, mixed> $payload
     * @return array{cache_key: ?string, request_hash: ?string, cached: ?array}
     */
    private function beginIdempotency(string $route, int $userId, ?string $key, array $payload): array
    {
        if ($key === null || trim($key) === '') {
            return ['cache_key' => null, 'request_hash' => null, 'cached' => null];
        }
        $key = trim($key);
        if (strlen($key) < 8 || strlen($key) > 64) {
            InputValidator::failField('Idempotency-Key', 'Idempotency-Key 长度须为 8-64');
        }
        $cacheKey = 'idem:' . $route . ':' . $userId . ':' . hash('sha256', $key);
        $requestHash = hash('sha256', (string) json_encode($payload));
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
    private function finishIdempotency(array $idem, array $data): void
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

    private function rememberPayScene(int $orderId, string $scene, int $ttl): void
    {
        try {
            Cache::store()->set('pay_scene:' . $orderId, $scene, max(60, $ttl));
        } catch (\Throwable $e) {
            // 缓存失败不影响预支付主流程；回调将回退按 appid/mchid 匹配场景
        }
    }

    private function wechatNotifyClient(): WechatPayClient
    {
        if (!$this->client->isMock()) {
            return $this->client;
        }
        foreach (WechatPayClient::SCENES as $scene) {
            $client = new WechatPayClient(null, $scene);
            if (!$client->isMock()) {
                return $client;
            }
        }

        return $this->client;
    }

    /**
     * 微信回调/查单场景解析：优先使用预支付时记录的场景，按该场景配置校验 appid/mchid；
     * H5 JSAPI/MWEB 使用各自场景配置（H5 AppID 不回落小程序 AppID）。
     */
    private function resolveWechatScene(int $orderId, string $appid, string $mchid, bool $mockMode): ?string
    {
        $preferred = Cache::store()->get('pay_scene:' . $orderId);
        $preferredOk = is_string($preferred) && in_array($preferred, WechatPayClient::SCENES, true);
        if ($mockMode) {
            return $preferredOk ? $preferred : self::SCENE;
        }
        $candidates = $preferredOk ? [$preferred] : WechatPayClient::SCENES;
        foreach ($candidates as $scene) {
            $client = new WechatPayClient(null, $scene);
            if ($client->isMock()) {
                continue;
            }
            try {
                $client->assertConfigUsable();
            } catch (\Throwable $e) {
                continue;
            }
            if ($client->appId() === $appid && $client->mchId() === $mchid) {
                return $scene;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $order
     */
    private function assertPayableOrder(array $order): void
    {
        $status = (string) $order['status'];
        if ($status !== 'created') {
            throw new BusinessException(409, 40902, '订单当前状态不可支付');
        }
        if ($this->orderExpiresTs($order) <= time()) {
            throw new BusinessException(409, 40902, '订单已过期，不可支付');
        }
    }

    /**
     * @param array<string, mixed> $order
     */
    private function orderAmountCents(array $order): int
    {
        $cents = PaymentAmount::centsFromDecimalStrict((string) ($order['amount'] ?? ''));
        if ($cents === null || $cents <= 0) {
            throw new BusinessException(422, 42206, '订单金额不合法');
        }

        return $cents;
    }

    /**
     * @return array{http_status: int, body: array{code: string, message: string}}
     */
    private function notifyAck(int $httpStatus, string $code, string $message): array
    {
        return [
            'http_status' => $httpStatus,
            'body'        => ['code' => $code, 'message' => $message],
        ];
    }

    /**
     * @return array{appId: string, timeStamp: string, nonceStr: string, package: string, signType: string, paySign: string}
     */
    private function mockJsapiParams(string $appId, string $prepayId): array
    {
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $package = 'prepay_id=' . $prepayId;
        $message = $appId . "\n" . $timestamp . "\n" . $nonce . "\n" . $package . "\n";

        return [
            'appId'     => $appId,
            'timeStamp' => $timestamp,
            'nonceStr'  => $nonce,
            'package'   => $package,
            'signType'  => 'RSA',
            'paySign'   => base64_encode(hash('sha256', $message, true)),
        ];
    }

    private function findOwnedOrderOrFail(int $userId, int $orderId): array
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

    private function reloadOrder(int $orderId): array
    {
        $row = Db::table('order')->where('order_id', $orderId)->find();

        return is_array($row) ? $row : [];
    }

    private function orderExpiresTs(array $order): int
    {
        $minutes = max(1, (int) config('order.pay_timeout_minutes', 30));
        $createdTs = strtotime((string) ($order['created_at'] ?? ''));
        if ($createdTs === false) {
            $createdTs = time();
        }

        return $createdTs + $minutes * 60;
    }

    private function orderTitle(array $order): string
    {
        $bizId = (int) $order['biz_id'];
        if ((string) $order['biz_type'] === 'resource') {
            $title = Db::table('resource')->where('resource_id', $bizId)->value('title');

            return is_string($title) ? trim($title) : '';
        }
        if ((string) $order['biz_type'] === 'vip') {
            $name = Db::table('vip_plan')->where('plan_id', $bizId)->value('name');

            return is_string($name) ? trim($name) : '';
        }

        return '';
    }

    private function normalizeSuccessTime(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $ts = strtotime(trim($raw));
        if ($ts === false) {
            return null;
        }

        return date('Y-m-d H:i:s', $ts);
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
