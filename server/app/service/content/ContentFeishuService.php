<?php
declare(strict_types=1);

namespace app\service\content;

use app\exception\BusinessException;

/**
 * 内容中台 · 飞书适配器空实现（G5，N13：本轮延后，不做任何真实调用）。
 */
class ContentFeishuService extends ContentBaseService
{
    public const NOTE = '飞书适配器本轮延后，待后续真实接入时启用（N13）';

    /**
     * GET /content/feishu/config
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function config(array $context): array
    {
        $this->assertPermission($context, 'content.distributions.view');
        $this->assertDataScope($context);

        return [
            'app_id'     => ['configured' => false, 'value_present' => false],
            'app_secret' => ['configured' => false, 'value_present' => false],
            'webhook'    => ['configured' => false, 'value_present' => false],
            'available'  => false,
            'note'       => self::NOTE,
        ];
    }

    /**
     * 任何触发真实飞书调用的入口统一返回 422/42218。
     */
    public function assertAvailable(): void
    {
        throw new BusinessException(422, 42218, '业务参数未配置');
    }
}
