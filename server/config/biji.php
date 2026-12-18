<?php
declare(strict_types=1);

/**
 * 得到大脑只读导入配置（凭据只从环境变量/Vault 读取，禁止硬编码与入库）。
 * 缺任一凭据（BIJI_API_KEY/BIJI_CLIENT_ID）时走本地文件或内置 mock 导入管道，不向外部写回。
 */
return [
    'base_url'      => (string) env('BIJI_API_BASE', 'https://openapi.biji.com/open/api/v1'),
    'api_key'       => (string) env('BIJI_API_KEY', ''),
    'client_id'     => (string) env('BIJI_CLIENT_ID', ''),
    'grant_id'      => (string) env('BIJI_GRANT_ID', ''),
    // 本地文件兜底（JSON：笔记数组或 {notes:[],next_cursor}），不配置且无凭据时使用内置 mock
    'local_file'    => (string) env('BIJI_LOCAL_FILE', ''),
    'timeout'       => max(1, (int) env('BIJI_HTTP_TIMEOUT', 5)),
    // 配额超限指数退避：最多重试 3 次，单次退避上限默认 10 秒（避免阻塞请求；待拍板）
    'max_retries'   => max(0, (int) env('BIJI_MAX_RETRIES', 3)),
    'backoff_base_ms' => max(0, (int) env('BIJI_BACKOFF_BASE_MS', 500)),
    'backoff_cap_ms'  => max(0, (int) env('BIJI_BACKOFF_CAP_MS', 10000)),
];
