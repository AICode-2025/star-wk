<?php
declare(strict_types=1);

namespace app\support;

/**
 * 网盘公开分享页判定（保守原则，仅适配已启用的百度网盘与夸克网盘）：
 * - 仅确定性失效信号才判 invalid（分享不存在/已过期/已取消/已删除等）；
 * - 403/429 判 rate_limited；需提取码判 password_required；
 * - 验证码/登录墙/反爬/结构变化/超时/5xx/解析异常一律 unknown，避免误判。
 */
final class NetdiskPageClassifier
{
    private const STATUS_VALID = 'valid';
    private const STATUS_INVALID = 'invalid';
    private const STATUS_PASSWORD_REQUIRED = 'password_required';
    private const STATUS_UNKNOWN = 'unknown';
    private const STATUS_RATE_LIMITED = 'rate_limited';

    private const ANTI_BOT_MARKERS = [
        '验证码', '安全验证', '人机验证', '滑块验证', '滑动验证', '访问过于频繁', '操作过于频繁',
        '请登录后', '登录后查看', '请先登录', 'captcha',
    ];

    private const INVALID_MARKERS = [
        '分享的文件已经被取消', '分享的文件已被删除', '分享的文件已过期', '分享已过期', '分享已取消',
        '分享不存在', '链接不存在', '链接已失效', '该链接已失效', '分享已失效', '分享链接已失效',
        '文件已被取消', '文件已删除', '文件不存在', '页面不存在', '内容已失效', '你来晚了', '啊哦，你来晚了',
    ];

    private const PASSWORD_MARKERS = [
        '请输入提取码', '输入提取码', '请输入访问码', '访问密码', '请输入密码', '分享密码',
        '提取码错误', '密码错误', '请输入提取密码',
    ];

    private const VALID_MARKERS = [
        '保存到网盘', '保存到我的网盘', '保存到我的云盘', '分享的文件', '文件列表', '提取文件',
        '转存', '文件名', '文件大小', '分享人', '立即保存',
    ];

    private const PLATFORM_INVALID_MARKERS = [
        'baidu' => ['啊哦，你来晚了', '分享的文件已经被取消', '你访问的页面不存在'],
        'quark' => ['分享已失效', '分享不存在', '链接已失效'],
    ];

    private const PLATFORM_VALID_MARKERS = [
        'baidu' => ['保存到网盘', '分享的文件', '提取文件', '文件名'],
        'quark' => ['保存到网盘', '分享的文件', '转存', '文件名'],
    ];

    /**
     * @return array{status: string, error_summary: string}
     */
    public static function classify(string $platform, ?int $httpStatus, string $body, string $transportError = ''): array
    {
        if ($httpStatus === 429) {
            return ['status' => self::STATUS_RATE_LIMITED, 'error_summary' => 'HTTP 429 平台限流'];
        }
        if ($httpStatus === 403) {
            return ['status' => self::STATUS_RATE_LIMITED, 'error_summary' => 'HTTP 403 访问受限'];
        }
        if ($httpStatus === 404 || $httpStatus === 410) {
            return ['status' => self::STATUS_INVALID, 'error_summary' => 'HTTP ' . $httpStatus . ' 分享不存在'];
        }
        if ($httpStatus !== null && $httpStatus >= 500) {
            return ['status' => self::STATUS_UNKNOWN, 'error_summary' => 'HTTP ' . $httpStatus . ' 平台服务异常'];
        }
        if ($httpStatus === null) {
            $error = trim($transportError);
            if ($error === '') {
                $error = '网络请求失败';
            }

            return ['status' => self::STATUS_UNKNOWN, 'error_summary' => $error];
        }
        if ($httpStatus === 401 || $httpStatus === 407) {
            return ['status' => self::STATUS_UNKNOWN, 'error_summary' => '需要登录或授权'];
        }
        if ($httpStatus >= 400) {
            return ['status' => self::STATUS_UNKNOWN, 'error_summary' => 'HTTP ' . $httpStatus];
        }

        $text = trim($body);
        if ($text === '') {
            return ['status' => self::STATUS_UNKNOWN, 'error_summary' => '页面内容为空或无法识别'];
        }

        if (self::containsAny($text, self::ANTI_BOT_MARKERS)) {
            return ['status' => self::STATUS_UNKNOWN, 'error_summary' => '页面需要验证或登录'];
        }

        $invalidMarkers = array_merge(self::INVALID_MARKERS, self::PLATFORM_INVALID_MARKERS[$platform] ?? []);
        if (self::containsAny($text, $invalidMarkers)) {
            return ['status' => self::STATUS_INVALID, 'error_summary' => '分享链接已失效'];
        }

        if (self::containsAny($text, self::PASSWORD_MARKERS)) {
            return ['status' => self::STATUS_PASSWORD_REQUIRED, 'error_summary' => ''];
        }

        $validMarkers = array_merge(self::VALID_MARKERS, self::PLATFORM_VALID_MARKERS[$platform] ?? []);
        if (self::containsAny($text, $validMarkers)) {
            return ['status' => self::STATUS_VALID, 'error_summary' => ''];
        }

        return ['status' => self::STATUS_UNKNOWN, 'error_summary' => '页面特征无法识别'];
    }

    /**
     * @param string[] $markers
     */
    private static function containsAny(string $text, array $markers): bool
    {
        foreach ($markers as $marker) {
            if ($marker !== '' && mb_stripos($text, $marker, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }
}
