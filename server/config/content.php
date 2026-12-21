<?php
declare(strict_types=1);

/**
 * 内容中台配置（contracts/admin.yaml 2.1.0）。
 * - AI Provider 凭据只从环境变量读取，不写死、不写日志；缺凭据时生成接口返回 422/42218；
 * - 业务数值（如重试上限）默认留空（null），由环境变量/后续配置项控制，不在代码写死；
 * - 渠道适配器：自有渠道无需外部配置；微博/第三方网关未配置时调用返回 422/42218。
 */

$thirdPartyRaw = trim((string) env('CONTENT_THIRD_PARTY_GATEWAYS', ''));
$thirdPartyGateways = [];
if ($thirdPartyRaw !== '') {
    $decoded = json_decode($thirdPartyRaw, true);
    if (is_array($decoded)) {
        foreach ($decoded as $gatewayId => $gatewayConfig) {
            if (!is_string($gatewayId) || $gatewayId === '' || !is_array($gatewayConfig)) {
                continue;
            }
            $thirdPartyGateways[$gatewayId] = [
                'endpoint'        => trim((string) ($gatewayConfig['endpoint'] ?? '')),
                'revoke_endpoint' => trim((string) ($gatewayConfig['revoke_endpoint'] ?? '')),
                'token'           => trim((string) ($gatewayConfig['token'] ?? '')),
            ];
        }
    }
}

$maxRetryRaw = trim((string) env('CONTENT_GENERATION_MAX_RETRY', ''));
$maxRetry = null;
if ($maxRetryRaw !== '' && preg_match('/^\d+$/', $maxRetryRaw) === 1) {
    $maxRetry = (int) $maxRetryRaw;
}

return [
    // 文本上传大小上限：缺省沿用 upload.max_size_bytes（由 UploadService 兜底）
    'upload_max_size_bytes' => (int) env('CONTENT_UPLOAD_MAX_SIZE_BYTES', 0),

    // 切片默认参数（contracts/admin.yaml ContentSliceTriggerChunkRequest 默认值）
    'chunk' => [
        'default_strategy' => 'v1',
        'default_max_chars' => 1500,
        'default_overlap_chars' => 0,
    ],

    // 生成任务重试上限：null 表示未配置（不设上限）；配置后达到上限返回 409/40902
    'generation_max_retry' => $maxRetry,

    // 对外 AI Provider 适配（OpenAI 兼容 chat/completions 协议）
    'ai' => [
        'timeout' => max(1, (int) env('CONTENT_AI_TIMEOUT', 60)),
        'providers' => [
            'bailian' => [
                'api_key'  => (string) env('BAILIAN_API_KEY', ''),
                'base_url' => (string) env('BAILIAN_BASE_URL', 'https://dashscope.aliyuncs.com/compatible-mode/v1'),
                'models'   => ['qwen-plus', 'qwen-max', 'qwen-turbo'],
            ],
            'deepseek' => [
                'api_key'  => (string) env('DEEPSEEK_API_KEY', ''),
                'base_url' => (string) env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/v1'),
                'models'   => ['deepseek-chat', 'deepseek-reasoner'],
            ],
            'doubao' => [
                'api_key'  => (string) env('DOUBAO_API_KEY', ''),
                'base_url' => (string) env('DOUBAO_BASE_URL', 'https://ark.cn-beijing.volces.com/api/v3'),
                'models'   => ['doubao-pro-32k', 'doubao-lite-32k'],
            ],
        ],
    ],

    // 渠道适配器配置
    'distribution' => [
        'weibo' => [
            'access_token'    => (string) env('CONTENT_WEIBO_ACCESS_TOKEN', ''),
            'endpoint'        => (string) env('CONTENT_WEIBO_ENDPOINT', 'https://api.weibo.com/2/statuses/share.json'),
            'revoke_endpoint' => (string) env('CONTENT_WEIBO_REVOKE_ENDPOINT', ''),
        ],
        'third_party_gateways' => $thirdPartyGateways,
    ],

    // 飞书适配器占位（N13：本轮不做任何真实调用，全部留空）
    'feishu' => [
        'app_id'     => (string) env('CONTENT_FEISHU_APP_ID', ''),
        'app_secret' => (string) env('CONTENT_FEISHU_APP_SECRET', ''),
        'webhook'    => (string) env('CONTENT_FEISHU_WEBHOOK', ''),
    ],
];
