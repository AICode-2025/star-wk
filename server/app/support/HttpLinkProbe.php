<?php
declare(strict_types=1);

namespace app\support;

/**
 * 外链巡检 HTTP 探测：HEAD 优先，遇不支持/受限状态回退 GET；最终 2xx/3xx 视为可达。
 * 安全口径：仅 http/https；错误摘要不包含 cURL 错误原文/完整 URL/提取码；超时 5s 连接 / 10s 总时长。
 * 提取码特征校验（link_code）待拍板，当前仅接收不判定。
 */
class HttpLinkProbe
{
    /**
     * @return array{ok: bool, http_status: ?int, error: ?string, duration_ms: int}
     */
    public function probe(string $url, ?string $code = null): array
    {
        $started = microtime(true);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return [
                'ok'          => false,
                'http_status' => null,
                'error'       => '外链 URL 仅支持 http/https',
                'duration_ms' => 0,
            ];
        }
        if (!function_exists('curl_init')) {
            return [
                'ok'          => false,
                'http_status' => null,
                'error'       => '无法发起外链检查',
                'duration_ms' => 0,
            ];
        }

        $result = $this->request($url, true);
        $status = $result['http_status'];
        if (in_array($status, [400, 403, 405, 501], true)) {
            // 部分站点拒绝 HEAD，单次检查内回退 GET
            $result = $this->request($url, false);
            $status = $result['http_status'];
        }

        $ok = $status !== null && $status >= 200 && $status < 400;
        $error = null;
        if (!$ok) {
            if (is_string($result['error']) && $result['error'] !== '') {
                $error = $result['error'];
            } else {
                $error = $status !== null ? 'HTTP ' . $status : '网络请求失败';
            }
        }

        return [
            'ok'          => $ok,
            'http_status' => $status,
            'error'       => $error,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];
    }

    /**
     * @return array{http_status: ?int, error: ?string}
     */
    private function request(string $url, bool $head): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['http_status' => null, 'error' => '无法发起外链检查'];
        }
        curl_setopt($ch, CURLOPT_HEADER, false);
        curl_setopt($ch, CURLOPT_NOBODY, $head);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_USERAGENT, 'XingchenWeiku-LinkChecker/1.0');
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        if (defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
            curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
            curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTP | CURLPROTO_HTTPS);
        }
        if ($head) {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        } else {
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($handle, string $data): int {
                return strlen($data);
            });
        }

        curl_exec($ch);
        $errno = curl_errno($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            $error = $errno === 28 ? '请求超时' : '网络请求失败';

            return ['http_status' => null, 'error' => $error];
        }

        return ['http_status' => $status > 0 ? $status : null, 'error' => null];
    }
}
