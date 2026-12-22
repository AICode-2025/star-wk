<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;

/**
 * 内容中台 AI Provider 适配层（OpenAI 兼容 chat/completions）。
 * - 支持 bailian / deepseek / doubao，凭据与 base_url 只从 config/content.php（环境变量）读取；
 * - 业务代码不绑定任何一家 SDK，调用失败信息脱敏，不回显密钥。
 */
class ContentAiProvider
{
    public const PROVIDER_ENUM = ['bailian', 'deepseek', 'doubao'];

    public function isConfigured(string $provider): bool
    {
        $cfg = $this->providerConfig($provider);

        return trim((string) ($cfg['api_key'] ?? '')) !== '';
    }

    public function assertConfigured(string $provider): void
    {
        if (!$this->isConfigured($provider)) {
            throw new BusinessException(422, 42218, '业务参数未配置');
        }
    }

    public function isModelAllowed(string $provider, string $model): bool
    {
        $cfg = $this->providerConfig($provider);
        $models = $cfg['models'] ?? [];
        if (!is_array($models) || $models === []) {
            return true;
        }

        return in_array($model, $models, true);
    }

    /**
     * @return array{text: string, meta: array<string, mixed>}
     */
    public function chat(string $provider, string $model, string $prompt, float $temperature = 0.7): array
    {
        $cfg = $this->providerConfig($provider);
        $apiKey = trim((string) ($cfg['api_key'] ?? ''));
        $baseUrl = rtrim(trim((string) ($cfg['base_url'] ?? '')), '/');
        if ($apiKey === '' || $baseUrl === '') {
            throw new BusinessException(422, 42218, '业务参数未配置');
        }
        $timeout = max(1, (int) config('content.ai.timeout', 60));
        $endpoint = $baseUrl . '/chat/completions';
        $payload = [
            'model'       => $model,
            'messages'    => [
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => $temperature,
        ];
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($body === false) {
            throw new BusinessException(500, 50003, 'AI Provider 请求构造失败');
        }

        if (!function_exists('curl_init')) {
            throw new BusinessException(500, 50003, 'AI Provider 调用环境不可用');
        }
        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new BusinessException(500, 50003, 'AI Provider 调用失败');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $timeout),
        ]);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw === false || $errno !== 0) {
            throw new BusinessException(500, 50003, 'AI Provider 网络异常');
        }
        $decoded = json_decode((string) $raw, true);
        if ($status === 429) {
            throw new BusinessException(429, 42901, 'AI Provider 限流');
        }
        if ($status < 200 || $status >= 300) {
            $message = 'AI Provider 调用失败';
            if (is_array($decoded)) {
                $upstream = $decoded['error']['message'] ?? ($decoded['message'] ?? null);
                if (is_string($upstream) && trim($upstream) !== '') {
                    $message = 'AI Provider 调用失败: ' . mb_substr(trim($upstream), 0, 200);
                }
            }
            throw new BusinessException(500, 50003, $message);
        }
        if (!is_array($decoded)) {
            throw new BusinessException(500, 50003, 'AI Provider 返回格式非法');
        }
        $content = $decoded['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || trim($content) === '') {
            throw new BusinessException(500, 50003, 'AI Provider 返回内容为空');
        }

        return [
            'text' => $content,
            'meta' => [
                'provider'      => $provider,
                'model'         => (string) ($decoded['model'] ?? $model),
                'finish_reason' => $decoded['choices'][0]['finish_reason'] ?? null,
                'usage'         => is_array($decoded['usage'] ?? null) ? $decoded['usage'] : null,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function providerConfig(string $provider): array
    {
        if (!in_array($provider, self::PROVIDER_ENUM, true)) {
            return [];
        }
        $providers = config('content.ai.providers', []);
        if (!is_array($providers) || !isset($providers[$provider]) || !is_array($providers[$provider])) {
            return [];
        }

        return $providers[$provider];
    }
}
