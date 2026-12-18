<?php
declare(strict_types=1);

/**
 * WEB SEO/GEO 配置占位（部分配置待定）。
 * - 线上域名、站点 URL、OG 模板/字体/公开桶前缀全部走环境变量占位，代码不写死生产值；
 * - WEB_SITE_URL（canonical 绝对 URL 与 source_url 默认值）；
 * - 公开静态桶/CDN 由 web/ 构建与部署侧维护，本配置只约定公开 OG 图前缀；
 * - robots.txt / AI 爬虫名单由 web/ 侧读取独立配置（本轮后端不生成 robots）；
 * - slug 自动转写当前仅 ASCII 词保留 + 类型前缀回退，不启用拼音库；
 * - OG 图模板为占位；本服务只生成稳定公开对象 key 与来源标记，渲染由 web/ 构建 worker 完成。
 */
$siteUrl = rtrim(trim((string) env('WEB_SITE_URL', '')), '/');
$ogImageBaseUrl = rtrim(trim((string) env('WEB_OG_IMAGE_BASE_URL', '')), '/');
if ($ogImageBaseUrl === '') {
    $ogImageBaseUrl = $siteUrl;
}
$brandName = trim((string) env('WEB_BRAND_NAME', ''));
if ($brandName === '') {
    $brandName = '星辰微库';
}

$maxRetries = (int) env('WEB_PUBLISH_EVENT_MAX_RETRIES', 5);
if ($maxRetries < 1 || $maxRetries > 10) {
    $maxRetries = 5;
}
$leaseSeconds = (int) env('WEB_PUBLISH_EVENT_LEASE_SECONDS', 600);
if ($leaseSeconds < 30) {
    $leaseSeconds = 30;
}

return [
    'site_url' => $siteUrl,
    'brand_name' => $brandName,
    'og_image_base_url' => $ogImageBaseUrl,
    'default_og_image_url' => trim((string) env('WEB_DEFAULT_OG_IMAGE_URL', '')),
    'og_template' => [
        'width' => 1200,
        'height' => 630,
        'background' => trim((string) env('WEB_OG_TEMPLATE_BG', '#0f172a')) ?: '#0f172a',
        'foreground' => trim((string) env('WEB_OG_TEMPLATE_FG', '#ffffff')) ?: '#ffffff',
        // 字体路径/授权待确定；留空表示由 web/ 构建侧使用默认字体
        'font_family' => trim((string) env('WEB_OG_TEMPLATE_FONT', '')),
        'eyebrow' => trim((string) env('WEB_OG_TEMPLATE_EYEBROW', $brandName)) ?: $brandName,
    ],
    'slug' => [
        'min_length' => 2,
        'max_length' => 96,
        'max_suffix' => 9,
    ],
    'event' => [
        'max_retries' => $maxRetries,
        'backoff_seconds' => [60, 300, 1800, 7200, 21600],
        'lease_seconds' => $leaseSeconds,
    ],
];
