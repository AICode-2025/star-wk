<?php
declare(strict_types=1);

namespace app\support;

/**
 * 轻量 Markdown 渲染器（资讯/周报预览、发布与得到大脑转换共用同一实现）。
 * 不新增第三方 composer 依赖：支持标题、段落/换行、粗体/斜体、行内代码、
 * 围栏代码块、无序/有序列表、引用块、分隔线与链接；原始 HTML 一律转义。
 */
final class MarkdownRenderer
{
    public static function render(string $markdown): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $markdown);
        if (trim($text) === '') {
            return '';
        }

        $lines = explode("\n", $text);
        $count = count($lines);
        $html = [];
        $i = 0;

        while ($i < $count) {
            $trimmed = trim($lines[$i]);
            if ($trimmed === '') {
                $i++;
                continue;
            }

            // 围栏代码块
            if (preg_match('/^```([A-Za-z0-9_+\-]*)\s*$/', $trimmed, $m) === 1) {
                $lang = $m[1];
                $code = [];
                $i++;
                while ($i < $count && trim($lines[$i]) !== '```') {
                    $code[] = $lines[$i];
                    $i++;
                }
                if ($i < $count) {
                    $i++;
                }
                $class = $lang !== '' ? ' class="language-' . self::escape($lang) . '"' : '';
                $html[] = '<pre><code' . $class . '>' . self::escape(implode("\n", $code)) . '</code></pre>';
                continue;
            }

            // 标题
            if (preg_match('/^(#{1,6})\s+(.+?)\s*#*\s*$/', $trimmed, $m) === 1) {
                $level = strlen($m[1]);
                $html[] = '<h' . $level . '>' . self::inline($m[2]) . '</h' . $level . '>';
                $i++;
                continue;
            }

            // 分隔线
            if (preg_match('/^(\-{3,}|\*{3,}|_{3,})$/', $trimmed) === 1) {
                $html[] = '<hr>';
                $i++;
                continue;
            }

            // 引用块
            if (str_starts_with($trimmed, '>')) {
                $quote = [];
                while ($i < $count && str_starts_with(trim($lines[$i]), '>')) {
                    $quote[] = preg_replace('/^>\s?/', '', trim($lines[$i])) ?? '';
                    $i++;
                }
                $html[] = '<blockquote>' . self::render(implode("\n", $quote)) . '</blockquote>';
                continue;
            }

            // 无序列表
            if (preg_match('/^[-*+]\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^[-*+]\s+(.+)$/', trim($lines[$i]), $m) === 1) {
                    $items[] = '<li>' . self::inline(trim($m[1])) . '</li>';
                    $i++;
                }
                $html[] = '<ul>' . implode('', $items) . '</ul>';
                continue;
            }

            // 有序列表
            if (preg_match('/^\d+[.)]\s+(.+)$/', $trimmed) === 1) {
                $items = [];
                while ($i < $count && preg_match('/^\d+[.)]\s+(.+)$/', trim($lines[$i]), $m) === 1) {
                    $items[] = '<li>' . self::inline(trim($m[1])) . '</li>';
                    $i++;
                }
                $html[] = '<ol>' . implode('', $items) . '</ol>';
                continue;
            }

            // 段落：收集到空行或下一个块级语法
            $para = [];
            while ($i < $count) {
                $cur = trim($lines[$i]);
                if ($cur === '') {
                    break;
                }
                if ($para !== [] && self::isBlockStart($cur)) {
                    break;
                }
                $para[] = $cur;
                $i++;
            }
            $html[] = '<p>' . implode('<br>', array_map(
                static fn (string $line): string => self::inline($line),
                $para
            )) . '</p>';
        }

        return implode("\n", $html);
    }

    private static function isBlockStart(string $trimmed): bool
    {
        return preg_match('/^```/', $trimmed) === 1
            || preg_match('/^#{1,6}\s+/', $trimmed) === 1
            || preg_match('/^(\-{3,}|\*{3,}|_{3,})$/', $trimmed) === 1
            || str_starts_with($trimmed, '>')
            || preg_match('/^[-*+]\s+/', $trimmed) === 1
            || preg_match('/^\d+[.)]\s+/', $trimmed) === 1;
    }

    private static function inline(string $text): string
    {
        $escaped = self::escape($text);

        $codes = [];
        $escaped = preg_replace_callback('/`([^`\n]+)`/', static function (array $m) use (&$codes): string {
            $key = "\x1A" . count($codes) . "\x1A";
            $codes[$key] = '<code>' . $m[1] . '</code>';

            return $key;
        }, $escaped) ?? $escaped;

        $escaped = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m): string {
            $href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!self::isSafeUrl($href)) {
                return $m[1] . ' (' . $m[2] . ')';
            }

            return '<a href="' . self::escape($href) . '" rel="noopener noreferrer nofollow" target="_blank">' . $m[1] . '</a>';
        }, $escaped) ?? $escaped;

        $escaped = preg_replace('/\*\*([^*\n]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/__([^_\n]+)__/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/(?<!\*)\*([^*\n]+)\*(?!\*)/', '<em>$1</em>', $escaped) ?? $escaped;
        $escaped = preg_replace('/(?<!_)_([^_\n]+)_(?!_)/', '<em>$1</em>', $escaped) ?? $escaped;

        foreach ($codes as $key => $codeHtml) {
            $escaped = str_replace($key, $codeHtml, $escaped);
        }

        return $escaped;
    }

    private static function isSafeUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }
        if (str_starts_with($url, '/') || str_starts_with($url, '#')) {
            return true;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https', 'mailto'], true);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
