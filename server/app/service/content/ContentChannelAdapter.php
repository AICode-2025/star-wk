<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;
use app\support\InputValidator;

/**
 * 内容中台渠道适配器（G4 分发）。
 * - 自有渠道 h5 / wechat_miniapp / app：直接标记已发布，具体 C 端/web 资讯流读取由对应团队实现；
 * - weibo：官方开放平台（需 CONTENT_WEIBO_ACCESS_TOKEN / endpoint）；
 * - third_party_gateway：按 CONTENT_THIRD_PARTY_GATEWAYS 配置的网关标识与凭据调用；
 * - 渠道配置未到位统一 422/42218；external_platform 非法 422/40002。
 */
class ContentChannelAdapter
{
    public const OWN_CHANNELS = ['h5', 'wechat_miniapp', 'app'];
    public const EXTERNAL_CHANNELS = ['weibo', 'third_party_gateway'];

    public function assertDispatchable(string $channel, string $externalPlatform): void
    {
        if (in_array($channel, self::OWN_CHANNELS, true)) {
            return;
        }
        if ($channel === 'weibo') {
            $cfg = $this->weiboConfig();
            if (trim((string) ($cfg['access_token'] ?? '')) === '' || trim((string) ($cfg['endpoint'] ?? '')) === '') {
                throw new BusinessException(422, 42218, '业务参数未配置');
            }

            return;
        }
        if ($channel === 'third_party_gateway') {
            $gateways = $this->gatewaysConfig();
            if ($gateways === []) {
                throw new BusinessException(422, 42218, '业务参数未配置');
            }
            if ($externalPlatform === '') {
                InputValidator::failField('external_platform', 'external_platform 必填');
            }
            if (!isset($gateways[$externalPlatform]) || !is_array($gateways[$externalPlatform])) {
                InputValidator::failField('external_platform', 'external_platform 不在后端配置白名单内', 40002);
            }
            $gateway = $gateways[$externalPlatform];
            if (trim((string) ($gateway['endpoint'] ?? '')) === '') {
                throw new BusinessException(422, 42218, '业务参数未配置');
            }

            return;
        }
        InputValidator::failField('channels', '不支持的渠道');
    }

    /**
     * @param array<string, mixed> $record
     * @return array{status: string, external_id: ?string, external_url: ?string, error_code: ?string, error_message: ?string}
     */
    public function dispatch(array $record, string $content): array
    {
        $channel = (string) $record['channel'];
        $externalPlatform = (string) ($record['external_platform'] ?? '');
        if (in_array($channel, self::OWN_CHANNELS, true)) {
            return [
                'status'        => 'published',
                'external_id'   => null,
                'external_url'  => null,
                'error_code'    => null,
                'error_message' => null,
            ];
        }
        if ($channel === 'weibo') {
            return $this->dispatchWeibo($content);
        }
        if ($channel === 'third_party_gateway') {
            return $this->dispatchGateway($record, $content, $externalPlatform);
        }

        return [
            'status'        => 'failed',
            'external_id'   => null,
            'external_url'  => null,
            'error_code'    => '40002',
            'error_message' => '不支持的渠道',
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{success: bool, error_code: ?string, error_message: ?string}
     */
    public function revoke(array $record): array
    {
        $channel = (string) $record['channel'];
        if (in_array($channel, self::OWN_CHANNELS, true)) {
            return ['success' => true, 'error_code' => null, 'error_message' => null];
        }
        if ($channel === 'weibo') {
            $cfg = $this->weiboConfig();
            $token = trim((string) ($cfg['access_token'] ?? ''));
            $revokeEndpoint = trim((string) ($cfg['revoke_endpoint'] ?? ''));
            if ($token === '' || $revokeEndpoint === '') {
                return ['success' => false, 'error_code' => null, 'error_message' => '微博撤回接口未配置'];
            }
            $externalId = (string) ($record['external_id'] ?? '');
            if ($externalId === '') {
                return ['success' => false, 'error_code' => null, 'error_message' => '缺少微博外部标识，无法撤回'];
            }
            $resp = $this->httpPostForm($revokeEndpoint, [
                'access_token' => $token,
                'id'           => $externalId,
            ]);
            $error = $this->extractError($resp);

            return $error === null
                ? ['success' => true, 'error_code' => null, 'error_message' => null]
                : ['success' => false, 'error_code' => $resp['status'] >= 400 ? (string) $resp['status'] : null, 'error_message' => $error];
        }
        if ($channel === 'third_party_gateway') {
            $externalPlatform = (string) ($record['external_platform'] ?? '');
            $gateways = $this->gatewaysConfig();
            $gateway = is_array($gateways[$externalPlatform] ?? null) ? $gateways[$externalPlatform] : [];
            $revokeEndpoint = trim((string) ($gateway['revoke_endpoint'] ?? ''));
            if ($revokeEndpoint === '') {
                return ['success' => false, 'error_code' => null, 'error_message' => '第三方网关撤回接口未配置'];
            }
            $headers = ['Content-Type: application/json'];
            $token = trim((string) ($gateway['token'] ?? ''));
            if ($token !== '') {
                $headers[] = 'Authorization: Bearer ' . $token;
            }
            $body = json_encode([
                'distribution_record_id' => (int) ($record['id'] ?? 0),
                'external_id'            => (string) ($record['external_id'] ?? ''),
                'external_platform'      => $externalPlatform,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $resp = $this->httpRequest('POST', $revokeEndpoint, $headers, $body === false ? '{}' : $body);
            $error = $this->extractError($resp);

            return $error === null
                ? ['success' => true, 'error_code' => null, 'error_message' => null]
                : ['success' => false, 'error_code' => $resp['status'] >= 400 ? (string) $resp['status'] : null, 'error_message' => $error];
        }

        return ['success' => false, 'error_code' => null, 'error_message' => '不支持的渠道'];
    }

    /**
     * @return array{status: string, external_id: ?string, external_url: ?string, error_code: ?string, error_message: ?string}
     */
    private function dispatchWeibo(string $content): array
    {
        $cfg = $this->weiboConfig();
        $token = trim((string) ($cfg['access_token'] ?? ''));
        $endpoint = trim((string) ($cfg['endpoint'] ?? ''));
        if ($token === '' || $endpoint === '') {
            throw new BusinessException(422, 42218, '业务参数未配置');
        }
        $resp = $this->httpPostForm($endpoint, [
            'access_token' => $token,
            'status'       => $content,
        ]);
        $error = $this->extractError($resp);
        if ($error !== null) {
            return [
                'status'        => 'failed',
                'external_id'   => null,
                'external_url'  => null,
                'error_code'    => $resp['status'] >= 400 ? (string) $resp['status'] : '50003',
                'error_message' => $error,
            ];
        }
        $decoded = json_decode($resp['body'], true);
        $externalId = null;
        if (is_array($decoded)) {
            $rawId = $decoded['idstr'] ?? ($decoded['id'] ?? null);
            if (is_string($rawId) || is_int($rawId)) {
                $externalId = (string) $rawId;
            }
        }

        return [
            'status'        => 'published',
            'external_id'   => $externalId,
            'external_url'  => null,
            'error_code'    => null,
            'error_message' => null,
        ];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{status: string, external_id: ?string, external_url: ?string, error_code: ?string, error_message: ?string}
     */
    private function dispatchGateway(array $record, string $content, string $externalPlatform): array
    {
        $gateways = $this->gatewaysConfig();
        $gateway = is_array($gateways[$externalPlatform] ?? null) ? $gateways[$externalPlatform] : [];
        $endpoint = trim((string) ($gateway['endpoint'] ?? ''));
        if ($endpoint === '') {
            throw new BusinessException(422, 42218, '业务参数未配置');
        }
        $headers = ['Content-Type: application/json'];
        $token = trim((string) ($gateway['token'] ?? ''));
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $body = json_encode([
            'distribution_record_id' => (int) ($record['id'] ?? 0),
            'generation_task_id'     => (int) ($record['generation_task_id'] ?? 0),
            'external_platform'      => $externalPlatform,
            'content'                => $content,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $resp = $this->httpRequest('POST', $endpoint, $headers, $body === false ? '{}' : $body);
        $error = $this->extractError($resp);
        if ($error !== null) {
            return [
                'status'        => 'failed',
                'external_id'   => null,
                'external_url'  => null,
                'error_code'    => $resp['status'] >= 400 ? (string) $resp['status'] : '50003',
                'error_message' => $error,
            ];
        }
        $decoded = json_decode($resp['body'], true);
        $externalId = null;
        $externalUrl = null;
        if (is_array($decoded)) {
            $rawId = $decoded['external_id'] ?? ($decoded['id'] ?? null);
            if (is_string($rawId) || is_int($rawId)) {
                $externalId = (string) $rawId;
            }
            $rawUrl = $decoded['external_url'] ?? ($decoded['url'] ?? null);
            if (is_string($rawUrl) && trim($rawUrl) !== '') {
                $externalUrl = trim($rawUrl);
            }
        }

        return [
            'status'        => 'published',
            'external_id'   => $externalId,
            'external_url'  => $externalUrl,
            'error_code'    => null,
            'error_message' => null,
        ];
    }

    /**
     * @param array{status: int, body: string, error: string} $resp
     */
    private function extractError(array $resp): ?string
    {
        if ($resp['error'] !== '') {
            return $resp['error'];
        }
        $decoded = json_decode($resp['body'], true);
        if (is_array($decoded)) {
            $upstream = $decoded['error'] ?? ($decoded['error_message'] ?? null);
            if (is_array($upstream)) {
                $upstream = $upstream['message'] ?? null;
            }
            if (is_string($upstream) && trim($upstream) !== '') {
                return mb_substr(trim($upstream), 0, 500);
            }
            if (isset($decoded['error_code']) && (string) $decoded['error_code'] !== '' && (string) $decoded['error_code'] !== '0') {
                return mb_substr((string) $decoded['error_code'], 0, 500);
            }
        }
        if ($resp['status'] < 200 || $resp['status'] >= 300) {
            return '渠道接口返回 HTTP ' . $resp['status'];
        }

        return null;
    }

    /**
     * @param array<string, string> $fields
     * @return array{status: int, body: string, error: string}
     */
    private function httpPostForm(string $url, array $fields): array
    {
        $body = http_build_query($fields);

        return $this->httpRequest('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], $body);
    }

    /**
     * @param string[] $headers
     * @return array{status: int, body: string, error: string}
     */
    private function httpRequest(string $method, string $url, array $headers, string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => '渠道调用环境不可用'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => '渠道调用失败'];
        }
        $timeout = max(1, (int) config('content.ai.timeout', 60));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
        ]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = $errno !== 0 ? (curl_error($ch) ?: '渠道网络异常') : '';
        curl_close($ch);

        return [
            'status' => $status,
            'body'   => is_string($raw) ? $raw : '',
            'error'  => $error === '' ? '' : mb_substr($error, 0, 500),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function weiboConfig(): array
    {
        $cfg = config('content.distribution.weibo', []);

        return is_array($cfg) ? $cfg : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function gatewaysConfig(): array
    {
        $cfg = config('content.distribution.third_party_gateways', []);

        return is_array($cfg) ? $cfg : [];
    }
}
