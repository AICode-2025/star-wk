<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\payment\SecretStore;
use app\payment\SecretStoreFactory;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 管理端支付配置（仅超管 setting.payment）。
 * 密钥/证书只写不读：经 SecretStore 写入（开发期 server/storage/secrets 0600），库表仅存 secret_ref/掩码/has_* 标记；
 * 任何响应、日志、审计前后值不回显明文。
 */
class PaymentConfigService
{
    public const PROVIDER_ENUM = ['wechat', 'alipay'];
    public const SCENE_ENUM = ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb', 'h5_alipay_wap', 'app_wechat', 'app_alipay'];
    /** 启用的 provider + scene 组合（App 场景再启用） */
    public const SUPPORTED_SCENES = [
        'wechat' => ['mp_weixin_jsapi', 'h5_weixin_jsapi', 'h5_weixin_mweb'],
        'alipay' => ['h5_alipay_wap'],
    ];
    public const PLATFORM_ENUM = ['mp-weixin', 'h5', 'android', 'ios', 'harmony'];
    public const ACTIVE_PLATFORM_ENUM = ['mp-weixin', 'h5'];
    public const MODE_ENUM = ['sandbox', 'production'];

    private SecretStore $store;

    public function __construct(?SecretStore $store = null)
    {
        $this->store = $store ?? SecretStoreFactory::make();
    }

    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('payment_config');
        $provider = $filters['provider'] ?? '';
        if ($provider !== null && $provider !== '') {
            $query->where('provider', InputValidator::enumValue('provider', $provider, self::PROVIDER_ENUM));
        }
        $scene = $filters['scene'] ?? '';
        if ($scene !== null && $scene !== '') {
            $query->where('scene', InputValidator::enumValue('scene', $scene, self::SCENE_ENUM));
        }
        $total = (int) $query->count();
        $rows = $query->order('config_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();
        $list = [];
        foreach ($rows as $row) {
            $list[] = $this->format($row);
        }

        return [
            'list'      => $list,
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function detail(int $configId): array
    {
        return $this->format($this->findOrFail($configId));
    }

    public function create(array $data, array $context): array
    {
        $this->assertConfirm($data);
        $provider = InputValidator::requireEnum($data, 'provider', self::PROVIDER_ENUM);
        $scene = InputValidator::requireEnum($data, 'scene', self::SCENE_ENUM);
        $this->assertSupported($provider, $scene);
        $mode = InputValidator::requireEnum($data, 'mode', self::MODE_ENUM);

        $appId = InputValidator::requireString($data, 'app_id', 64);
        $privateKeyPem = $this->requireSecretString($data, 'private_key_pem', 1, 0);
        $notifyUrl = InputValidator::requireString($data, 'notify_url', 512);
        $this->assertUrl($notifyUrl, 'notify_url', $mode);
        $returnUrl = '';
        if (array_key_exists('return_url', $data) && $data['return_url'] !== null && $data['return_url'] !== '') {
            $returnUrl = InputValidator::requireString($data, 'return_url', 512);
            $this->assertUrl($returnUrl, 'return_url', $mode);
        }
        if ($provider === 'alipay') {
            // 支付宝 WAP 场景：app_id + 应用私钥 + 支付宝公钥；mch_id/api_v3_key/cert_* 可省略
            $mchId = InputValidator::optionalString($data, 'mch_id', 32, true, '') ?? '';
            $apiV3Key = $this->optionalSecretString($data, 'api_v3_key', 32, 64);
            $certPem = $this->optionalSecretString($data, 'cert_pem', 1, 0);
            $certSerial = InputValidator::optionalString($data, 'cert_serial', 64, true, '') ?? '';
            $alipayPublicKeyPem = $this->requireSecretString($data, 'alipay_public_key_pem', 1, 0);
        } else {
            // 微信场景：mch_id + app_id + api_v3_key + 商户私钥 + 商户证书 + 证书序列号
            $mchId = InputValidator::requireString($data, 'mch_id', 32);
            $apiV3Key = $this->requireSecretString($data, 'api_v3_key', 32, 64);
            $certPem = $this->requireSecretString($data, 'cert_pem', 1, 0);
            $certSerial = InputValidator::requireString($data, 'cert_serial', 64);
            $alipayPublicKeyPem = null;
        }
        $enabledPlatforms = $this->parsePlatforms($data, $this->defaultPlatforms($scene));
        $isEnabled = true;
        if (array_key_exists('is_enabled', $data) && $data['is_enabled'] !== null) {
            $isEnabled = InputValidator::boolValue('is_enabled', $data['is_enabled']);
        }

        if (Db::table('payment_config')->where('provider', $provider)->where('scene', $scene)->find() !== null) {
            throw new BusinessException(409, 40901, '该渠道与场景的支付配置已存在');
        }

        $secretRef = 'payment_config/' . $provider . '_' . $scene;
        $now = date('Y-m-d H:i:s');
        $adminId = $this->adminIdOf($context);
        $row = [
            'provider'          => $provider,
            'scene'             => $scene,
            'mch_id'            => $mchId,
            'app_id'            => $appId,
            'secret_ref'        => $secretRef,
            'api_v3_key_masked' => $apiV3Key !== null ? $this->maskSecret($apiV3Key, 4, 4) : '',
            'private_key_masked' => $this->summaryMask($privateKeyPem, 16),
            'cert_masked'       => $certPem !== null ? $this->summaryMask($certPem, 40) : '',
            'cert_serial'       => $certSerial,
            'has_api_v3_key'    => $apiV3Key !== null ? 1 : 0,
            'has_private_key'   => 1,
            'has_cert'          => $certPem !== null ? 1 : 0,
            'alipay_public_key_masked' => $alipayPublicKeyPem !== null ? $this->summaryMask($alipayPublicKeyPem, 40) : '',
            'has_alipay_public_key'    => $alipayPublicKeyPem !== null ? 1 : 0,
            'notify_url'        => $notifyUrl,
            'return_url'        => $returnUrl,
            'enabled_platforms' => json_encode($enabledPlatforms, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'mode'              => $mode,
            'is_enabled'        => $isEnabled ? 1 : 0,
            'last_test_result'  => null,
            'last_test_at'      => null,
            'created_by'        => $adminId,
            'updated_by'        => $adminId,
            'created_at'        => $now,
            'updated_at'        => $now,
        ];

        $configId = 0;
        $stored = false;
        Db::startTrans();
        try {
            $configId = (int) Db::table('payment_config')->insertGetId($row);
            $secretPayload = ['private_key_pem' => $privateKeyPem];
            if ($apiV3Key !== null) {
                $secretPayload['api_v3_key'] = $apiV3Key;
            }
            if ($certPem !== null) {
                $secretPayload['cert_pem'] = $certPem;
            }
            if ($alipayPublicKeyPem !== null) {
                $secretPayload['alipay_public_key_pem'] = $alipayPublicKeyPem;
            }
            $this->store->put($secretRef, $secretPayload);
            $stored = true;
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($stored) {
                $this->store->delete($secretRef);
            }
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '该渠道与场景的支付配置已存在');
            }
            throw $e;
        }

        $created = $this->detail($configId);
        $auditAfter = $created;
        $auditAfter['reason'] = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        (new AuditService())->write(
            $adminId,
            'payment_config.create',
            'payment_config',
            (string) $configId,
            null,
            $auditAfter
        );

        return $created;
    }

    public function update(int $configId, array $data, array $context): array
    {
        $this->assertConfirm($data);
        $existing = $this->findOrFail($configId);
        if (array_key_exists('provider', $data)) {
            InputValidator::failField('provider', 'provider 为不可变键');
        }
        if (array_key_exists('scene', $data)) {
            InputValidator::failField('scene', 'scene 为不可变键');
        }
        $before = $this->format($existing);

        $updates = [];
        $newMode = (string) $existing['mode'];
        if (array_key_exists('mode', $data)) {
            $newMode = InputValidator::requireEnum($data, 'mode', self::MODE_ENUM);
            $updates['mode'] = $newMode;
        }
        if (array_key_exists('mch_id', $data)) {
            $updates['mch_id'] = InputValidator::requireString($data, 'mch_id', 32);
        }
        if (array_key_exists('app_id', $data)) {
            $updates['app_id'] = InputValidator::requireString($data, 'app_id', 64);
        }
        if (array_key_exists('cert_serial', $data)) {
            $updates['cert_serial'] = InputValidator::optionalString($data, 'cert_serial', 64, true, '') ?? '';
        }
        if (array_key_exists('notify_url', $data)) {
            $url = InputValidator::requireString($data, 'notify_url', 512);
            $this->assertUrl($url, 'notify_url', $newMode);
            $updates['notify_url'] = $url;
        }
        if (array_key_exists('return_url', $data)) {
            if ($data['return_url'] === null || $data['return_url'] === '') {
                $updates['return_url'] = '';
            } else {
                $url = InputValidator::requireString($data, 'return_url', 512);
                $this->assertUrl($url, 'return_url', $newMode);
                $updates['return_url'] = $url;
            }
        }
        if (array_key_exists('enabled_platforms', $data)) {
            $updates['enabled_platforms'] = json_encode(
                $this->parsePlatforms($data, $this->defaultPlatforms((string) $existing['scene'])),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        if (array_key_exists('is_enabled', $data)) {
            $updates['is_enabled'] = InputValidator::boolValue('is_enabled', $data['is_enabled']) ? 1 : 0;
        }

        $secretRef = (string) ($existing['secret_ref'] ?? '');
        if ($secretRef === '') {
            $secretRef = 'payment_config/' . (string) $existing['provider'] . '_' . (string) $existing['scene'];
        }
        $hasSecretChange = false;
        $apiV3Key = array_key_exists('api_v3_key', $data)
            ? $this->requireSecretString($data, 'api_v3_key', 32, 64)
            : null;
        $privateKeyPem = array_key_exists('private_key_pem', $data)
            ? $this->requireSecretString($data, 'private_key_pem', 1, 0)
            : null;
        $certPem = array_key_exists('cert_pem', $data)
            ? $this->requireSecretString($data, 'cert_pem', 1, 0)
            : null;
        $alipayPublicKeyPem = null;
        if (array_key_exists('alipay_public_key_pem', $data)) {
            if ((string) $existing['provider'] !== 'alipay') {
                InputValidator::failField('alipay_public_key_pem', '仅支付宝场景支持支付宝公钥');
            }
            $alipayPublicKeyPem = $this->requireSecretString($data, 'alipay_public_key_pem', 1, 0);
        }
        if ($apiV3Key !== null || $privateKeyPem !== null || $certPem !== null || $alipayPublicKeyPem !== null) {
            $hasSecretChange = true;
            $current = $this->store->get($secretRef);
            if ($apiV3Key !== null) {
                $current['api_v3_key'] = $apiV3Key;
                $updates['api_v3_key_masked'] = $this->maskSecret($apiV3Key, 4, 4);
                $updates['has_api_v3_key'] = 1;
            }
            if ($privateKeyPem !== null) {
                $current['private_key_pem'] = $privateKeyPem;
                $updates['private_key_masked'] = $this->summaryMask($privateKeyPem, 16);
                $updates['has_private_key'] = 1;
            }
            if ($certPem !== null) {
                $current['cert_pem'] = $certPem;
                $updates['cert_masked'] = $this->summaryMask($certPem, 40);
                $updates['has_cert'] = 1;
            }
            if ($alipayPublicKeyPem !== null) {
                $current['alipay_public_key_pem'] = $alipayPublicKeyPem;
                $updates['alipay_public_key_masked'] = $this->summaryMask($alipayPublicKeyPem, 40);
                $updates['has_alipay_public_key'] = 1;
            }
            $this->store->put($secretRef, $current);
            $updates['secret_ref'] = $secretRef;
        }

        if ($updates === []) {
            InputValidator::failField('confirm', '至少提供一个可更新字段');
        }
        $updates['updated_by'] = $this->adminIdOf($context);
        $updates['updated_at'] = date('Y-m-d H:i:s');
        Db::table('payment_config')->where('config_id', $configId)->update($updates);
        if ($hasSecretChange && ($existing['secret_ref'] ?? '') !== $secretRef) {
            Db::table('payment_config')->where('config_id', $configId)->update(['secret_ref' => $secretRef]);
        }

        $after = $this->detail($configId);
        $auditAfter = $after;
        $auditAfter['reason'] = InputValidator::optionalString($data, 'reason', 255, true, '') ?? '';
        (new AuditService())->write(
            $this->adminIdOf($context),
            'payment_config.update',
            'payment_config',
            (string) $configId,
            $before,
            $auditAfter
        );

        return $after;
    }

    public function test(int $configId, array $context): array
    {
        $row = $this->findOrFail($configId);
        $started = microtime(true);
        $secretRef = (string) ($row['secret_ref'] ?? '');
        $secrets = $secretRef !== '' ? $this->store->get($secretRef) : [];
        $apiKey = (string) ($secrets['api_v3_key'] ?? '');
        $privateKey = (string) ($secrets['private_key_pem'] ?? '');
        $cert = (string) ($secrets['cert_pem'] ?? '');
        $alipayPublicKey = (string) ($secrets['alipay_public_key_pem'] ?? '');
        $isAlipay = (string) $row['provider'] === 'alipay';

        $checks = [];
        if ($isAlipay) {
            $credentialsOk = $privateKey !== '' && $alipayPublicKey !== '';
            $checks[] = [
                'name'   => 'credentials_present',
                'passed' => $credentialsOk,
                'detail' => $credentialsOk ? '应用私钥/支付宝公钥均已写入 SecretStore' : '凭据不完整',
            ];
            $privateOk = $privateKey !== '' && str_contains($privateKey, 'PRIVATE KEY');
            $checks[] = [
                'name'   => 'private_key',
                'passed' => $privateOk,
                'detail' => $privateOk ? '应用私钥格式可识别' : '应用私钥缺失或格式不可识别',
            ];
            $publicOk = $alipayPublicKey !== '' && str_contains($alipayPublicKey, 'PUBLIC KEY');
            $checks[] = [
                'name'   => 'alipay_public_key',
                'passed' => $publicOk,
                'detail' => $publicOk ? '支付宝公钥格式可识别' : '支付宝公钥缺失或格式不可识别',
            ];
        } else {
            $credentialsOk = $apiKey !== '' && $privateKey !== '' && $cert !== '';
            $checks[] = [
                'name'   => 'credentials_present',
                'passed' => $credentialsOk,
                'detail' => $credentialsOk ? 'API v3 Key/私钥/证书均已写入 SecretStore' : '凭据不完整',
            ];
            $keyLenOk = strlen($apiKey) >= 32 && strlen($apiKey) <= 64;
            $checks[] = [
                'name'   => 'api_v3_key',
                'passed' => $keyLenOk,
                'detail' => $keyLenOk ? 'API v3 Key 长度合法' : 'API v3 Key 长度非法',
            ];
            $privateOk = $privateKey !== '' && str_contains($privateKey, 'PRIVATE KEY');
            $checks[] = [
                'name'   => 'private_key',
                'passed' => $privateOk,
                'detail' => $privateOk ? '商户私钥格式可识别' : '商户私钥缺失或格式不可识别',
            ];
            $certOk = $cert !== '' && str_contains($cert, 'CERTIFICATE');
            $checks[] = [
                'name'   => 'certificate',
                'passed' => $certOk,
                'detail' => $certOk ? '商户证书格式可识别' : '商户证书缺失或格式不可识别',
            ];
        }

        $success = true;
        foreach ($checks as $check) {
            if (!$check['passed']) {
                $success = false;
            }
        }
        $latencyMs = max(0, (int) round((microtime(true) - $started) * 1000));
        $testedAt = date('c');
        $result = [
            'success'    => $success,
            'tested_at'  => $testedAt,
            'latency_ms' => $latencyMs,
            'message'    => $success ? '配置检查通过（不发起真实扣款）' : '配置检查未通过',
            'checks'     => $checks,
        ];
        $now = date('Y-m-d H:i:s');
        Db::table('payment_config')->where('config_id', $configId)->update([
            'last_test_result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'last_test_at'     => $now,
            'updated_by'       => $this->adminIdOf($context),
            'updated_at'       => $now,
        ]);
        (new AuditService())->write(
            $this->adminIdOf($context),
            'payment_config.test',
            'payment_config',
            (string) $configId,
            null,
            ['success' => $success, 'tested_at' => $testedAt]
        );

        return $result;
    }

    private function findOrFail(int $configId): array
    {
        $row = Db::table('payment_config')->where('config_id', $configId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '支付配置不存在');
        }

        return $row;
    }

    private function format(array $row): array
    {
        $platforms = json_decode((string) ($row['enabled_platforms'] ?? '[]'), true);
        if (!is_array($platforms)) {
            $platforms = [];
        }
        $lastResult = null;
        if (isset($row['last_test_result']) && $row['last_test_result'] !== null && $row['last_test_result'] !== '') {
            $decoded = json_decode((string) $row['last_test_result'], true);
            $lastResult = is_array($decoded) ? $decoded : null;
        }
        $certSerial = (string) ($row['cert_serial'] ?? '');
        $returnUrl = (string) ($row['return_url'] ?? '');

        return [
            'config_id'          => (int) $row['config_id'],
            'provider'           => (string) $row['provider'],
            'scene'              => (string) $row['scene'],
            'mch_id_masked'      => $this->maskMiddle((string) ($row['mch_id'] ?? '')),
            'app_id'             => (string) ($row['app_id'] ?? ''),
            'secret_ref'         => (string) ($row['secret_ref'] ?? ''),
            'api_v3_key_masked'  => (string) ($row['api_v3_key_masked'] ?? ''),
            'private_key_masked' => (string) ($row['private_key_masked'] ?? ''),
            'cert_masked'        => (string) ($row['cert_masked'] ?? ''),
            'cert_serial'        => $certSerial !== '' ? $certSerial : null,
            'has_api_v3_key'     => (int) ($row['has_api_v3_key'] ?? 0) === 1,
            'has_private_key'    => (int) ($row['has_private_key'] ?? 0) === 1,
            'has_cert'           => (int) ($row['has_cert'] ?? 0) === 1,
            'alipay_public_key_masked' => (string) ($row['alipay_public_key_masked'] ?? ''),
            'has_alipay_public_key'    => (int) ($row['has_alipay_public_key'] ?? 0) === 1,
            'notify_url'         => (string) ($row['notify_url'] ?? ''),
            'return_url'         => $returnUrl !== '' ? $returnUrl : null,
            'enabled_platforms'  => array_values($platforms),
            'mode'               => (string) ($row['mode'] ?? 'sandbox'),
            'is_enabled'         => (int) ($row['is_enabled'] ?? 0) === 1,
            'last_test_result'   => $lastResult,
            'last_test_at'       => isset($row['last_test_at']) && $row['last_test_at'] !== null
                ? TimeFormat::rfc3339((string) $row['last_test_at'])
                : null,
            'created_at'         => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'         => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    /**
     * @param string[] $default
     * @return string[]
     */
    private function parsePlatforms(array $data, array $default): array
    {
        if (!array_key_exists('enabled_platforms', $data) || $data['enabled_platforms'] === null) {
            return $default;
        }
        if (!is_array($data['enabled_platforms']) || !array_is_list($data['enabled_platforms'])) {
            InputValidator::failField('enabled_platforms', 'enabled_platforms 必须为数组');
        }
        $out = [];
        foreach ($data['enabled_platforms'] as $item) {
            $platform = InputValidator::enumValue('enabled_platforms', $item, self::PLATFORM_ENUM);
            if (!in_array($platform, self::ACTIVE_PLATFORM_ENUM, true)) {
                InputValidator::failField('enabled_platforms', '阶段 2 启用端仅限 mp-weixin / h5', 40002);
            }
            $out[] = $platform;
        }
        if ($out === []) {
            InputValidator::failField('enabled_platforms', 'enabled_platforms 不能为空数组');
        }

        return array_values(array_unique($out));
    }

    private function requireSecretString(array $data, string $field, int $minLen, int $maxLen): string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null) {
            InputValidator::failField($field, "{$field} 必填");
        }
        if (!is_string($data[$field])) {
            InputValidator::failField($field, "{$field} 必须为字符串");
        }
        $value = trim($data[$field]);
        if ($value === '' || strlen($value) < $minLen) {
            InputValidator::failField($field, "{$field} 长度不足");
        }
        if ($maxLen > 0 && strlen($value) > $maxLen) {
            InputValidator::failField($field, "{$field} 长度不能超过 {$maxLen}");
        }

        return $value;
    }

    private function optionalSecretString(array $data, string $field, int $minLen, int $maxLen): ?string
    {
        if (!array_key_exists($field, $data) || $data[$field] === null || $data[$field] === '') {
            return null;
        }

        return $this->requireSecretString($data, $field, $minLen, $maxLen);
    }

    /**
     * @return string[]
     */
    private function defaultPlatforms(string $scene): array
    {
        return $scene === 'mp_weixin_jsapi' ? ['mp-weixin'] : ['h5'];
    }

    private function assertSupported(string $provider, string $scene): void
    {
        $allowed = self::SUPPORTED_SCENES[$provider] ?? [];
        if (!in_array($scene, $allowed, true)) {
            InputValidator::failField(
                'scene',
                '阶段 2 仅支持 wechat(mp_weixin_jsapi/h5_weixin_jsapi/h5_weixin_mweb) 与 alipay(h5_alipay_wap)',
                40002
            );
        }
    }

    private function assertUrl(string $url, string $field, string $mode): void
    {
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            InputValidator::failField($field, "{$field} 必须为绝对地址");
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme === 'https') {
            return;
        }
        $appEnv = strtolower((string) env('APP_ENV', 'local'));
        if ($scheme === 'http' && $mode === 'sandbox' && $appEnv === 'local') {
            return;
        }
        InputValidator::failField($field, "{$field} 必须为 https 绝对地址");
    }

    private function assertConfirm(array $data): void
    {
        if (($data['confirm'] ?? null) !== true) {
            InputValidator::failField('confirm', '敏感操作需要 confirm=true 二次确认');
        }
    }

    private function maskSecret(string $value, int $prefixLen, int $suffixLen): string
    {
        $len = strlen($value);
        if ($len <= $prefixLen + $suffixLen) {
            return '****';
        }

        return substr($value, 0, $prefixLen) . '****' . substr($value, -$suffixLen);
    }

    private function summaryMask(string $value, int $hexLen): string
    {
        return 'sha256:' . substr(hash('sha256', $value), 0, $hexLen);
    }

    private function maskMiddle(string $value): string
    {
        $len = strlen($value);
        if ($len <= 4) {
            return $len === 0 ? '' : '****';
        }

        return substr($value, 0, 3) . '****' . substr($value, -3);
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }

    private function adminIdOf(array $context): int
    {
        return (int) ($context['admin']['admin_id'] ?? 0);
    }
}
