<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use think\facade\Log;

/**
 * 得到大脑只读客户端（契约 contracts/admin.yaml / docs/05 §4.4、§13.8）。
 * - 仅调用只读接口（笔记列表/笔记详情/配额），不提供任何写回文章/笔记能力；
 * - 凭据只从 config/biji.php（env：BIJI_API_KEY/BIJI_CLIENT_ID/BIJI_GRANT_ID）读取，不写日志；
 * - 缺凭据时走本地文件（BIJI_LOCAL_FILE）或内置 mock 导入管道，便于离线联调与验收；
 * - 响应 {success,data,error,meta,request_id}，HTTP 200 也判断 success；配额超限按 retry_after_ms 指数退避。
 */
class BijiClient
{
    public const DEFAULT_BASE_URL = 'https://openapi.biji.com/open/api/v1';
    public const NOTES_PATH = '/resource/note/list';
    public const NOTE_DETAIL_PATH = '/resource/note/detail';
    public const QUOTA_PATH = '/resource/rate-limit/quota';

    /**
     * 内置 mock 笔记（仅缺凭据且未配置本地文件时使用；不写回、不访问网络）。
     */
    private const MOCK_NOTES = [
        [
            'note_id'           => '735400000000000001',
            'knowledge_base_id' => 'mock-kb-1',
            'directory_id'      => 'mock-dir-1',
            'title'             => '得到大脑示例笔记 1',
            'summary'           => '用于离线联调的只读笔记摘要 1',
            'content_text'      => '用于离线联调的只读笔记正文 1（mock）',
            'tags'              => ['示例', '只读'],
            'url'               => 'https://biji.example/mock/735400000000000001',
            'updated_at'        => '2026-12-01 09:00:00',
        ],
        [
            'note_id'           => 'mock-note-2',
            'knowledge_base_id' => 'mock-kb-1',
            'directory_id'      => 'mock-dir-2',
            'title'             => '得到大脑示例笔记 2',
            'summary'           => '用于离线联调的只读笔记摘要 2',
            'content_text'      => '用于离线联调的只读笔记正文 2（mock）',
            'tags'              => [],
            'url'               => 'https://biji.example/mock/mock-note-2',
            'updated_at'        => '2026-12-02 09:00:00',
        ],
        [
            'note_id'           => 'mock-note-3',
            'knowledge_base_id' => 'mock-kb-2',
            'directory_id'      => 'mock-dir-3',
            'title'             => '得到大脑示例笔记 3',
            'summary'           => '用于离线联调的只读笔记摘要 3',
            'content_text'      => '用于离线联调的只读笔记正文 3（mock）',
            'tags'              => ['示例'],
            'url'               => 'https://biji.example/mock/mock-note-3',
            'updated_at'        => '2026-12-03 09:00:00',
        ],
    ];

    private string $baseUrl;
    private string $apiKey;
    private string $clientId;
    private string $grantId;
    private string $localFile;
    private int $timeout;
    private int $maxRetries;
    private int $backoffBaseMs;
    private int $backoffCapMs;

    /**
     * @param array<string, mixed>|null $overrides 测试/特殊场景覆盖配置
     */
    public function __construct(?array $overrides = null)
    {
        $cfg = config('biji');
        if (!is_array($cfg)) {
            $cfg = [];
        }
        if ($overrides !== null) {
            $cfg = array_merge($cfg, $overrides);
        }
        $this->baseUrl = trim((string) ($cfg['base_url'] ?? self::DEFAULT_BASE_URL));
        $this->apiKey = trim((string) ($cfg['api_key'] ?? ''));
        $this->clientId = trim((string) ($cfg['client_id'] ?? ''));
        $this->grantId = trim((string) ($cfg['grant_id'] ?? ''));
        $this->localFile = trim((string) ($cfg['local_file'] ?? ''));
        $this->timeout = max(1, (int) ($cfg['timeout'] ?? 5));
        $this->maxRetries = max(0, (int) ($cfg['max_retries'] ?? 3));
        $this->backoffBaseMs = max(0, (int) ($cfg['backoff_base_ms'] ?? 500));
        $this->backoffCapMs = max(0, (int) ($cfg['backoff_cap_ms'] ?? 10000));
    }

    public function isRemote(): bool
    {
        return $this->baseUrl !== '' && $this->apiKey !== '' && $this->clientId !== '';
    }

    /**
     * 当前导入数据来源：remote（得到大脑只读 REST）/ local_file（本地 JSON）/ mock（内置示例）。
     */
    public function mode(): string
    {
        if ($this->isRemote()) {
            return 'remote';
        }

        return $this->localFile !== '' ? 'local_file' : 'mock';
    }

    /**
     * 只读拉取笔记列表（支持 scope/mode/knowledge_base_id/directory_id/cursor/limit）。
     *
     * @param array<string, mixed> $params
     * @return array{notes: array<int, mixed>, next_cursor: ?string, mode: string}
     */
    public function fetchNotes(array $params): array
    {
        if ($this->isRemote()) {
            $query = [];
            foreach (['scope', 'mode', 'knowledge_base_id', 'directory_id', 'cursor', 'limit'] as $key) {
                if (!array_key_exists($key, $params) || $params[$key] === null || $params[$key] === '') {
                    continue;
                }
                $query[$key] = $params[$key];
            }
            $decoded = $this->requestJson(self::NOTES_PATH, $query);
            $data = $this->assertSuccess($decoded);
            $notes = [];
            if (isset($data['notes']) && is_array($data['notes'])) {
                $notes = $data['notes'];
            } elseif (isset($data['list']) && is_array($data['list'])) {
                $notes = $data['list'];
            } elseif (isset($data['items']) && is_array($data['items'])) {
                $notes = $data['items'];
            } elseif (array_is_list($data)) {
                $notes = $data;
            }
            $next = $this->extractCursor($data, $decoded);

            return $this->filterAndSlice($notes, $params, $next) + ['mode' => 'remote'];
        }

        $local = $this->loadLocalNotes();
        $result = $this->filterAndSlice($local['notes'], $params, $local['next_cursor']);
        $result['mode'] = $this->mode();

        return $result;
    }

    /**
     * 按 note_id 重新只读拉取单条笔记（重试失败项用）。
     *
     * @return array<string, mixed>
     */
    public function fetchNote(string $noteId): array
    {
        if ($this->isRemote()) {
            $decoded = $this->requestJson(self::NOTE_DETAIL_PATH, ['note_id' => $noteId]);
            $data = $this->assertSuccess($decoded);
            if (isset($data['note']) && is_array($data['note'])) {
                return $data['note'];
            }
            if ($data !== []) {
                return $data;
            }
            throw new BusinessException(404, 40401, '得到大脑笔记不存在');
        }

        $local = $this->loadLocalNotes();
        foreach ($local['notes'] as $note) {
            if (!is_array($note)) {
                continue;
            }
            $rawId = $this->rawNoteId($note);
            if ($rawId === $noteId) {
                return $note;
            }
        }

        throw new BusinessException(404, 40401, '得到大脑笔记不存在');
    }

    /**
     * 只读查询配额摘要（脱敏；不含 API Key/X-Client-ID/X-Grant-ID/原始报文）。
     *
     * @return array<string, mixed>
     */
    public function fetchQuota(): array
    {
        $fetchedAt = date('c');
        if (!$this->isRemote()) {
            return [
                'available'      => false,
                'read_limit'     => null,
                'read_remaining' => null,
                'reset_at'       => null,
                'retry_after_ms' => null,
                'message'        => '未配置得到大脑凭据，使用本地/mock 导入管道',
                'fetched_at'     => $fetchedAt,
            ];
        }

        $decoded = $this->requestJson(self::QUOTA_PATH);
        if (($decoded['success'] ?? false) !== true) {
            return [
                'available'      => false,
                'read_limit'     => null,
                'read_remaining' => null,
                'reset_at'       => null,
                'retry_after_ms' => $this->retryAfterMs($decoded),
                'message'        => $this->extractErrorMessage($decoded),
                'fetched_at'     => $fetchedAt,
            ];
        }

        $data = isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : [];
        $read = isset($data['read']) && is_array($data['read']) ? $data['read'] : $data;
        $message = null;
        if (isset($data['message']) && is_string($data['message']) && trim($data['message']) !== '') {
            $message = $this->sanitizeMessage($data['message']);
        }

        return [
            'available'      => true,
            'read_limit'     => $this->intOrNull($read['limit'] ?? ($read['read_limit'] ?? null)),
            'read_remaining' => $this->intOrNull($read['remaining'] ?? ($read['read_remaining'] ?? null)),
            'reset_at'       => $this->timeOrNull($read['reset_at'] ?? null),
            'retry_after_ms' => $this->intOrNull($read['retry_after_ms'] ?? ($data['retry_after_ms'] ?? null)),
            'message'        => $message,
            'fetched_at'     => $fetchedAt,
        ];
    }

    /**
     * @return array{notes: array<int, mixed>, next_cursor: ?string}
     */
    private function loadLocalNotes(): array
    {
        if ($this->localFile === '') {
            return ['notes' => self::MOCK_NOTES, 'next_cursor' => null];
        }
        if (!is_file($this->localFile) || !is_readable($this->localFile)) {
            Log::warning('biji local import file is not readable');
            throw new BusinessException(500, 50003, '得到大脑本地导入文件不可读');
        }
        $raw = @file_get_contents($this->localFile);
        if ($raw === false) {
            Log::warning('biji local import file read failed');
            throw new BusinessException(500, 50003, '得到大脑本地导入文件不可读');
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new BusinessException(500, 50003, '得到大脑本地导入文件格式无效');
        }
        $notes = null;
        $next = null;
        if (array_is_list($decoded)) {
            $notes = $decoded;
        } else {
            foreach (['notes', 'list', 'items'] as $key) {
                if (isset($decoded[$key]) && is_array($decoded[$key])) {
                    $notes = $decoded[$key];
                    break;
                }
            }
            $rawNext = $decoded['next_cursor'] ?? ($decoded['cursor'] ?? null);
            if (is_string($rawNext) && trim($rawNext) !== '') {
                $next = trim($rawNext);
            }
        }
        if ($notes === null) {
            throw new BusinessException(500, 50003, '得到大脑本地导入文件格式无效');
        }

        return ['notes' => $notes, 'next_cursor' => $next];
    }

    /**
     * @param array<int, mixed> $notes
     * @param array<string, mixed> $params
     * @return array{notes: array<int, mixed>, next_cursor: ?string}
     */
    private function filterAndSlice(array $notes, array $params, ?string $upstreamNext): array
    {
        $filterKb = trim((string) ($params['knowledge_base_id'] ?? ''));
        $filterDir = trim((string) ($params['directory_id'] ?? ''));
        $scope = (string) ($params['scope'] ?? 'notes');
        $mode = (string) ($params['mode'] ?? 'incremental');
        $cursor = $params['cursor'] ?? null;
        $cursor = is_string($cursor) ? trim($cursor) : '';
        $limit = (int) ($params['limit'] ?? 100);
        if ($limit < 1) {
            $limit = 100;
        }
        if ($limit > 1000) {
            $limit = 1000;
        }

        $filtered = [];
        foreach ($notes as $note) {
            if (!is_array($note)) {
                $filtered[] = $note;
                continue;
            }
            $kb = $this->scalarString($note['knowledge_base_id'] ?? ($note['knowledgeBaseId'] ?? ($note['kb_id'] ?? '')));
            // B2：上游不返回 knowledge_base_id 时降级为空字符串，不按空值过滤掉笔记
            if ($scope === 'knowledge_base' && $filterKb !== '' && $kb !== '' && $kb !== $filterKb) {
                continue;
            }
            if ($filterKb !== '' && $scope === 'notes' && $kb !== '' && $kb !== $filterKb) {
                continue;
            }
            $dir = $this->scalarString($note['directory_id'] ?? ($note['directoryId'] ?? ($note['dir_id'] ?? '')));
            // B2：上游不返回 directory_id 时降级为空字符串，不按空值过滤掉笔记
            if ($filterDir !== '' && $dir !== '' && $dir !== $filterDir) {
                continue;
            }
            if ($mode === 'incremental' && $cursor !== '') {
                $updated = $this->rawUpdatedAt($note);
                if ($updated !== '') {
                    $uTs = strtotime($updated);
                    $cTs = strtotime($cursor);
                    if ($uTs !== false && $cTs !== false) {
                        if ($uTs <= $cTs) {
                            continue;
                        }
                    } elseif (strcmp($updated, $cursor) <= 0) {
                        continue;
                    }
                }
            }
            $filtered[] = $note;
        }

        usort($filtered, function ($a, $b): int {
            $aUpdated = is_array($a) ? $this->rawUpdatedAt($a) : '';
            $bUpdated = is_array($b) ? $this->rawUpdatedAt($b) : '';
            $cmp = strcmp($aUpdated, $bUpdated);
            if ($cmp !== 0) {
                return $cmp;
            }
            $aId = is_array($a) ? $this->rawNoteId($a) : '';
            $bId = is_array($b) ? $this->rawNoteId($b) : '';

            return strcmp($aId, $bId);
        });

        $selected = array_slice($filtered, 0, $limit);
        $next = $upstreamNext;
        if ($next === null || $next === '') {
            $next = null;
            if ($selected !== []) {
                $last = $selected[count($selected) - 1];
                if (is_array($last)) {
                    $lastUpdated = $this->rawUpdatedAt($last);
                    if ($lastUpdated !== '') {
                        $next = $lastUpdated;
                    }
                }
            }
            if ($next === null && $cursor !== '') {
                $next = $cursor;
            }
        }

        return ['notes' => $selected, 'next_cursor' => $next];
    }

    /**
     * @return array<string, mixed>
     */
    private function assertSuccess(array $decoded): array
    {
        if (($decoded['success'] ?? false) !== true) {
            Log::warning('biji upstream business failure');
            throw new BusinessException(500, 50003, '得到大脑上游错误');
        }
        $data = $decoded['data'] ?? [];
        if (!is_array($data)) {
            throw new BusinessException(500, 50003, '得到大脑上游错误');
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $decoded
     */
    private function extractCursor(array $data, array $decoded): ?string
    {
        foreach ([$data['next_cursor'] ?? null, $data['cursor'] ?? null, $decoded['meta']['next_cursor'] ?? null] as $raw) {
            if (is_string($raw) && trim($raw) !== '') {
                return trim($raw);
            }
            if (is_int($raw)) {
                return (string) $raw;
            }
        }

        return null;
    }

    private function rawNoteId(array $note): string
    {
        $raw = $note['note_id'] ?? ($note['noteId'] ?? ($note['id'] ?? ''));

        return $this->scalarString($raw);
    }

    private function rawUpdatedAt(array $note): string
    {
        $raw = $note['note_updated_at'] ?? ($note['updated_at'] ?? ($note['updatedAt'] ?? ''));

        return $this->scalarString($raw);
    }

    private function scalarString(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function requestJson(string $path, array $query = []): array
    {
        $url = rtrim($this->baseUrl, '/') . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            try {
                [$status, $body] = $this->httpGet($url);
            } catch (\Throwable $e) {
                if ($attempt <= $this->maxRetries) {
                    $this->sleepDelay($this->backoffBaseMs * (2 ** ($attempt - 1)));
                    continue;
                }
                Log::warning('biji upstream network error');
                throw new BusinessException(500, 50003, '得到大脑上游错误');
            }
            $decoded = json_decode($body, true);
            $retryAfter = is_array($decoded) ? $this->retryAfterMs($decoded) : 0;
            $rateLimited = $status === 429;
            if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
                $errCode = (int) ($decoded['error']['code'] ?? 0);
                $errType = (string) ($decoded['error']['type'] ?? '');
                if ($errCode === 429 || $errType === 'rate_limit_exceeded') {
                    $rateLimited = true;
                }
            }
            if (($rateLimited || $retryAfter > 0) && $attempt <= $this->maxRetries) {
                $delay = $retryAfter > 0
                    ? $retryAfter * (2 ** ($attempt - 1))
                    : $this->backoffBaseMs * (2 ** ($attempt - 1));
                $this->sleepDelay($delay);
                continue;
            }
            if ($status < 200 || $status >= 300) {
                Log::warning(sprintf('biji upstream http status=%d', $status));
                throw new BusinessException(500, 50003, '得到大脑上游错误');
            }
            if (!is_array($decoded)) {
                Log::warning('biji upstream invalid json');
                throw new BusinessException(500, 50003, '得到大脑上游错误');
            }

            return $decoded;
        }
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function httpGet(string $url): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => min(3, $this->timeout),
                CURLOPT_TIMEOUT        => $this->timeout,
                CURLOPT_HTTPGET        => true,
                CURLOPT_HTTPHEADER     => $this->headers(),
            ]);
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($body === false) {
                throw new \RuntimeException('biji http error');
            }

            return [$status, (string) $body];
        }

        $context = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'timeout'       => $this->timeout,
                'header'        => implode("\r\n", $this->headers()),
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        if ($body === false) {
            throw new \RuntimeException('biji http error');
        }
        $status = 0;
        if (isset($http_response_header[0])
            && preg_match('#HTTP/\S+\s+(\d+)#', (string) $http_response_header[0], $m) === 1) {
            $status = (int) $m[1];
        }

        return [$status, (string) $body];
    }

    /**
     * @return string[]
     */
    private function headers(): array
    {
        $headers = [
            'Authorization: ' . $this->apiKey,
            'X-Client-ID: ' . $this->clientId,
            'Accept: application/json',
        ];
        if ($this->grantId !== '') {
            $headers[] = 'X-Grant-ID: ' . $this->grantId;
        }

        return $headers;
    }

    private function retryAfterMs(array $decoded): int
    {
        $candidates = [
            $decoded['retry_after_ms'] ?? null,
            $decoded['data']['retry_after_ms'] ?? null,
            $decoded['error']['retry_after_ms'] ?? null,
            $decoded['meta']['retry_after_ms'] ?? null,
        ];
        foreach ($candidates as $value) {
            if (is_int($value) || (is_string($value) && ctype_digit($value))) {
                $ms = (int) $value;
                if ($ms > 0) {
                    return $ms;
                }
            }
        }

        return 0;
    }

    private function sleepDelay(int $delayMs): void
    {
        if ($delayMs <= 0) {
            return;
        }
        if ($this->backoffCapMs > 0 && $delayMs > $this->backoffCapMs) {
            $delayMs = $this->backoffCapMs;
        }
        usleep($delayMs * 1000);
    }

    private function extractErrorMessage(array $decoded): string
    {
        $candidates = [
            $decoded['error']['message'] ?? null,
            $decoded['message'] ?? null,
            $decoded['error'] ?? null,
        ];
        foreach ($candidates as $value) {
            if (is_string($value) && trim($value) !== '') {
                return $this->sanitizeMessage($value);
            }
        }

        return '得到大脑配额查询失败';
    }

    private function sanitizeMessage(string $message): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        if ($text === '') {
            $text = '得到大脑配额查询失败';
        }
        if ($this->apiKey !== '') {
            $text = str_replace($this->apiKey, '***', $text);
        }
        if ($this->clientId !== '') {
            $text = str_replace($this->clientId, '***', $text);
        }
        if ($this->grantId !== '') {
            $text = str_replace($this->grantId, '***', $text);
        }

        return mb_substr($text, 0, 255);
    }

    private function intOrNull(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || (is_string($value) && preg_match('/^\d+$/', trim($value)) === 1)) {
            $n = (int) $value;

            return $n >= 0 ? $n : null;
        }
        if (is_float($value) && $value >= 0) {
            return (int) $value;
        }

        return null;
    }

    private function timeOrNull(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $ts = (int) $value;
            if ($ts > 9999999999) {
                $ts = intdiv($ts, 1000);
            }

            return $ts > 0 ? date('c', $ts) : null;
        }
        if (is_string($value)) {
            $ts = strtotime($value);
            if ($ts !== false) {
                return date('c', $ts);
            }
        }

        return null;
    }
}
