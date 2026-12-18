<?php
declare(strict_types=1);

/**
 * 流量来源归因配置。
 * 仅放归一化、分类映射、清理与限流相关配置；具体阈值可通过 env 覆盖（待确认项）。
 */
return [
    // 归因渠道枚举（独立于 ChannelParam 与 PublishChannel）
    'channels' => ['pc', 'h5', 'mp', 'app', 'web'],
    // 来源类型枚举
    'source_types' => ['utm', 'referrer', 'scene', 'direct'],
    // referrer / scene 分类枚举
    'referrers' => ['baidu', 'bing', 'doubao', 'deepseek', 'qwen', 'wechat', 'other', 'direct'],

    // visit_id 格式：16-32 位 [A-Za-z0-9_-]
    'visit_id_pattern' => '/^[A-Za-z0-9_-]{16,32}$/',
    // UTM 白名单键与长度（值统一小写、仅保留 [a-z0-9._-]、超长截断）
    'utm_keys' => ['utm_source', 'utm_medium', 'utm_campaign'],
    'utm_lengths' => [
        'utm_source'   => 64,
        'utm_medium'   => 64,
        'utm_campaign' => 128,
    ],
    'referrer_host_max_length' => 128,
    'scene_max_length'         => 64,

    // referrer hostname 分类（按域名后缀匹配，仅用于服务端分类，不落库）
    'referrer_domains' => [
        'baidu'    => ['baidu.com'],
        'bing'     => ['bing.com'],
        'doubao'   => ['doubao.com'],
        'deepseek' => ['deepseek.com'],
        'qwen'     => ['qwen.ai', 'tongyi.aliyun.com', 'qianwen.com'],
        'wechat'   => ['weixin.qq.com', 'wx.qq.com'],
    ],

    // 小程序 scene 分类（精确 token 与已知前缀；未识别归 other）
    'scene_tokens' => [
        'baidu'    => 'baidu',
        'bing'     => 'bing',
        'doubao'   => 'doubao',
        'deepseek' => 'deepseek',
        'qwen'     => 'qwen',
        'tongyi'   => 'qwen',
        'wechat'   => 'wechat',
        'wx'       => 'wechat',
    ],
    'scene_prefixes' => [
        'baidu_'    => 'baidu',
        'bing_'     => 'bing',
        'doubao_'   => 'doubao',
        'deepseek_' => 'deepseek',
        'qwen_'     => 'qwen',
        'tongyi_'   => 'qwen',
        'wechat_'   => 'wechat',
        'wx_'       => 'wechat',
    ],

    // 90 天清理（匿名 visit 保留期；命令 attribution:cleanup 默认读取）
    'cleanup_retention_days' => max(1, (int) env('ATTRIBUTION_VISIT_RETENTION_DAYS', 90)),
    'cleanup_batch_size'     => max(1, (int) env('ATTRIBUTION_CLEANUP_BATCH_SIZE', 1000)),
];
