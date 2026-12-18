<?php
declare(strict_types=1);

namespace app\service;

use think\facade\Cache;
use think\facade\Log;

/**
 * 外部告警通道（飞书群自定义机器人 Webhook 出站通知）
 *
 * 约定：
 * - 配置只走 env/Vault（FEISHU_ALERT_ENABLED / FEISHU_WEBHOOK_URL / FEISHU_WEBHOOK_SECRET），
 *   不入库、不写日志、不进审计与响应
 * - 出站字段由调用方按白名单传参；本服务再做敏感键过滤、截断与 20KB 体量控制
 * - 短超时 + 有限重试 + 冷却去重；任何异常均吞掉并降级为日志，不阻塞交易/发布主流程
 * - 仅文本通知，不承载密钥、原始 URL、用户敏感信息与回调报文
 */
final class AlertService
{
    private const DEFAULT_TIMEOUT_MS = 1500;
    private const DEFAULT_MAX_RETRIES = 1;
    private const DEFAULT_COOLDOWN_SECONDS = 60;
    private const MAX_TEXT_LENGTH = 3500;
    private const MAX_FIELD_VALUE_LENGTH = 200;
    private const MAX_TITLE_LENGTH = 120;
    private const MAX_EVENT_LENGTH = 80;
    private const SENSITIVE_KEY_PATTERN = '/secret|token|password|passwd|cookie|authorization|webhook|private|api[_-]?key|sign/i';

    private bool $enabled;
    private string $webhookUrl;
    private string $secret;
    private int $timeoutMs;
    private int $maxRetries;
    private int $cooldownSeconds;
    /** @var callable(string, string): array<string, mixed> */
    private $sender;

    /**
     * @param array<string, mixed>|null $config 仅测试可显式传入配置覆盖 env
     * @param callable|null             $sender 仅测试可注入伪发送器：fn(string $url, string $json): array{ok: bool, reason?: string}
     */
    public function __construct(?array $config = null, ?callable $sender = null)
    {
        $cfg = $config ?? $this->loadEnvConfig();
        $this->enabled = (bool) ($cfg['enabled'] ?? false);
        $this->webhookUrl = trim((string) ($cfg['webhook_url'] ?? ''));
        $this->secret = trim((string) ($cfg['secret'] ?? ''));
        $this->timeoutMs = max(200, (int) ($cfg['timeout_ms'] ?? self::DEFAULT_TIMEOUT_MS));
        $this->maxRetries = max(0, (int) ($cfg['max_retries'] ?? self::DEFAULT_MAX_RETRIES));
        $this->cooldownSeconds = max(0, (int) ($cfg['cooldown_seconds'] ?? self::DEFAULT_COOLDOWN_SECONDS));
        $this->sender = $sender ?? function (string $url, string $payload): array {
            return $this->postJson($url, $payload);
        };
    }

    /**
     * 发送告警：禁用 / 冷却中 / 失败均返回 false，不抛异常，不阻塞主流程。
     *
     * @param array<string, mixed>                                          $fields  出站字段（调用方按白名单传入）
     * @param array{level?: string, dedupe_key?: string, cooldown_seconds?: int} $options
     */
    public function notify(string $event, string $title, array $fields = [], array $options = []): bool
    {
        if (!$this->enabled || $this->webhookUrl === '') {
            return false;
        }

        try {
            if (filter_var($this->webhookUrl, FILTER_VALIDATE_URL) === false) {
                Log::warning('feishu alert skipped: invalid webhook url');

                return false;
            }

            $dedupeKey = (string) ($options['dedupe_key'] ?? $event);
            $cooldown = max(0, (int) ($options['cooldown_seconds'] ?? $this->cooldownSeconds));
            if ($cooldown > 0 && $this->inCooldown($dedupeKey)) {
                return false;
            }

            $text = $this->buildText($event, $title, $fields, (string) ($options['level'] ?? 'error'));
            $payload = $this->buildPayload($text);
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                return false;
            }

            $attempts = 1 + $this->maxRetries;
            $ok = false;
            $lastReason = '';
            for ($i = 1; $i <= $attempts; $i++) {
                $result = ($this->sender)($this->webhookUrl, $json);
                if (($result['ok'] ?? false) === true) {
                    $ok = true;
                    break;
                }
                $lastReason = (string) ($result['reason'] ?? 'unknown');
                if ($i < $attempts) {
                    usleep(200000);
                }
            }

            if ($cooldown > 0) {
                $this->markCooldown($dedupeKey, $cooldown);
            }
            if (!$ok) {
                Log::warning(sprintf(
                    'feishu alert send failed event=%s attempts=%d reason=%s',
                    $event,
                    $attempts,
                    $lastReason
                ));
            }

            return $ok;
        } catch (\Throwable $e) {
            Log::warning(sprintf(
                'feishu alert exception event=%s class=%s',
                $event,
                get_class($e)
            ));

            return false;
        }
    }

    /**
     * 飞书自定义机器人签名：timestamp + "\n" + secret 作为 HMAC-SHA256 的 key，空消息体，再 Base64。
     */
    public function sign(string $timestamp, string $secret): string
    {
        $stringToSign = $timestamp . "\n" . $secret;

        return base64_encode(hash_hmac('sha256', '', $stringToSign, true));
    }

    /**
     * 组装消息体：文本消息；配置了签名密钥时附带顶层 timestamp + sign。
     *
     * @return array<string, mixed>
     */
    public function buildPayload(string $text): array
    {
        $payload = [
            'msg_type' => 'text',
            'content'  => ['text' => $text],
        ];
        if ($this->secret !== '') {
            $timestamp = (string) time();
            $payload['timestamp'] = $timestamp;
            $payload['sign'] = $this->sign($timestamp, $this->secret);
        }

        return $payload;
    }

    /**
     * 组装告警文本：过滤敏感字段、截断超长值，总长度控制在 3500 字节内（远低于飞书 20KB 上限）。
     *
     * @param array<string, mixed> $fields
     */
    public function buildText(string $event, string $title, array $fields, string $level = 'error'): string
    {
        $lines = [
            sprintf('[星辰微库][告警][%s] %s', $this->cleanString($level, 16), $this->cleanString($title, self::MAX_TITLE_LENGTH)),
            'event: ' . $this->cleanString($event, self::MAX_EVENT_LENGTH),
        ];

        foreach ($fields as $key => $value) {
            $k = (string) $key;
            if ($value === null || is_array($value) || is_object($value) || $this->isSensitiveKey($k)) {
                continue;
            }
            if (is_bool($value)) {
                $value = $value ? 'true' : 'false';
            }
            $lines[] = $k . ': ' . $this->cleanString((string) $value, self::MAX_FIELD_VALUE_LENGTH);
            if (strlen(implode("\n", $lines)) > self::MAX_TEXT_LENGTH) {
                break;
            }
        }

        $lines[] = 'time: ' . date('Y-m-d H:i:s');
        $text = implode("\n", $lines);
        if (strlen($text) > self::MAX_TEXT_LENGTH) {
            $text = mb_strcut($text, 0, self::MAX_TEXT_LENGTH - 3, 'UTF-8') . '...';
        }

        return $text;
    }

    /**
     * @return array<string, mixed>
     */
    private function loadEnvConfig(): array
    {
        return [
            'enabled'          => $this->envBool('FEISHU_ALERT_ENABLED', false),
            'webhook_url'      => (string) env('FEISHU_WEBHOOK_URL', ''),
            'secret'           => (string) env('FEISHU_WEBHOOK_SECRET', ''),
            'timeout_ms'       => (int) env('FEISHU_ALERT_TIMEOUT_MS', self::DEFAULT_TIMEOUT_MS),
            'max_retries'      => (int) env('FEISHU_ALERT_MAX_RETRIES', self::DEFAULT_MAX_RETRIES),
            'cooldown_seconds' => (int) env('FEISHU_ALERT_COOLDOWN_SECONDS', self::DEFAULT_COOLDOWN_SECONDS),
        ];
    }

    private function envBool(string $name, bool $default): bool
    {
        $raw = env($name, $default ? 'true' : 'false');
        if (is_bool($raw)) {
            return $raw;
        }

        return in_array(strtolower(trim((string) $raw)), ['1', 'true', 'yes', 'on'], true);
    }

    private function cleanString(string $value, int $maxChars): string
    {
        $value = str_replace(["\r", "\n", "\t"], ' ', $value);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? $value;
        $value = trim($value);

        return mb_substr($value, 0, $maxChars, 'UTF-8');
    }

    private function isSensitiveKey(string $key): bool
    {
        return preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1;
    }

    private function cooldownKey(string $dedupeKey): string
    {
        return 'alert:feishu:cd:' . sha1($dedupeKey);
    }

    private function inCooldown(string $dedupeKey): bool
    {
        try {
            return Cache::store()->get($this->cooldownKey($dedupeKey)) !== null;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function markCooldown(string $dedupeKey, int $seconds): void
    {
        try {
            Cache::store()->set($this->cooldownKey($dedupeKey), 1, $seconds);
        } catch (\Throwable $e) {
            // 缓存不可用时不阻断告警
        }
    }

    /**
     * @return array{ok: bool, http_status?: int, reason?: string}
     */
    private function postJson(string $url, string $body): array
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'reason' => 'curl_unavailable'];
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'reason' => 'curl_init_failed'];
        }
        curl_setopt_array($ch, [
            CURLOPT_POST              => true,
            CURLOPT_POSTFIELDS        => $body,
            CURLOPT_HTTPHEADER        => ['Content-Type: application/json; charset=utf-8'],
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_CONNECTTIMEOUT_MS => min(1000, $this->timeoutMs),
            CURLOPT_TIMEOUT_MS        => $this->timeoutMs,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);

        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        curl_close($ch);

        if ($errno !== 0 || !is_string($response)) {
            return ['ok' => false, 'http_status' => $status, 'reason' => 'curl_errno_' . $errno];
        }

        $decoded = json_decode($response, true);
        $code = null;
        if (is_array($decoded)) {
            if (array_key_exists('code', $decoded)) {
                $code = (int) $decoded['code'];
            } elseif (array_key_exists('StatusCode', $decoded)) {
                $code = (int) $decoded['StatusCode'];
            }
        }
        $ok = $status >= 200 && $status < 300 && $code === 0;

        return [
            'ok'          => $ok,
            'http_status' => $status,
            'reason'      => $ok ? 'ok' : ('http_' . $status . '_code_' . ($code ?? -1)),
        ];
    }
}
