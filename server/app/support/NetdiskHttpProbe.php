<?php
declare(strict_types=1);

namespace app\support;

/**
 * 网盘公开分享页探测 HTTP 客户端。
 * - 仅 GET（读取公开页面文案特征），仅 http/https，不携带 Cookie/登录态，不执行脚本；
 * - 超时、UA、响应体上限由 config/netdisk.php 控制；
 * - 错误摘要只返回通用文案，不包含原始 URL、提取码或 cURL 原文。
 */
class NetdiskHttpProbe
{
    private array $config;

    public function __construct(?array $config = null)
    {
        $this->config = is_array($config) ? $config : [];
    }

    /**
     * @return array{http_status: ?int, body: string, error: ?string, duration_ms: int}
     */
    public function probe(string $url, ?string $code = null): array
    {
        $started = microtime(true);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return [
                'http_status' => null,
                'body'        => '',
                'error'       => '外链仅支持 http/https',
                'duration_ms' => 0,
            ];
        }
        if (!function_exists('curl_init')) {
            return [
                'http_status' => null,
                'body'        => '',
                'error'       => '无法发起网盘检测',
                'duration_ms' => 0,
            ];
        }

        $connectTimeout = max(1, (int) ($this->config['connect_timeout'] ?? 5));
        $timeout = max($connectTimeout, (int) ($this->config['timeout'] ?? 10));
        $maxBody = max(4096, (int) ($this->config['max_body_bytes'] ?? 262144));
        $userAgent = trim((string) ($this->config['user_agent'] ?? ''));
        if ($userAgent === '') {
            $userAgent = 'XingchenWeiku-NetdiskChecker/1.0';
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return [
                'http_status' => null,
                'body'        => '',
                'error'       => '无法发起网盘检测',
                'duration_ms' => 0,
            ];
        }

        $body = '';
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_NOBODY, false);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, false);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $connectTimeout);
        curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
        curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_ENCODING, '');
        if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        // 仅收集限长响应体用于文案判定；不落盘、不执行页面脚本、不读取/发送 Cookie
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, string $chunk) use (&$body, $maxBody): int {
            $length = strlen($chunk);
            if (strlen($body) < $maxBody) {
                $body .= substr($chunk, 0, $maxBody - strlen($body));
            }

            return $length;
        });

        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            $error = $errno === 28 ? '请求超时' : '网络请求失败';

            return [
                'http_status' => null,
                'body'        => '',
                'error'       => $error,
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ];
        }

        return [
            'http_status' => $status > 0 ? $status : null,
            'body'        => $body,
            'error'       => null,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }
}
