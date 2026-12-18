<?php
declare(strict_types=1);

namespace app\support;

use app\exception\BusinessException;

/**
 * 资源导入文件解析器（CSV / ZIP / batch）。
 * 依据：contracts/admin.yaml ImportJobCreateRequest 与 docs/05 §13.4（草案默认）。
 * 安全边界：
 * - CSV：UTF-8（允许 BOM）、固定表头、5000 行 / 10MB 上限；
 * - ZIP：仅允许相对路径，禁止路径穿越/绝对路径/反斜杠；500 条目 / 解压 1GB 上限；manifest.csv 缺失或引用文件缺失拒绝；
 * - batch：1..200 条对象。
 * 解析错误统一抛 422/42210（data.fields 给出字段原因）。
 */
final class ImportFileParser
{
    public const MAX_CSV_BYTES = 10485760; // 10MB
    public const MAX_CSV_ROWS = 5000;
    public const MAX_ZIP_ENTRIES = 500;
    public const MAX_ZIP_UNCOMPRESSED_BYTES = 1073741824; // 1GB
    public const MAX_BATCH_ITEMS = 200;

    /** CSV 已知列（固定模板 + 资源字段超集 + ZIP 文件引用列） */
    private const ALLOWED_HEADERS = [
        'title', 'type', 'subtitle', 'summary', 'format', 'storage_kind', 'access_mode',
        'size_bytes', 'storage_key', 'storage_provider', 'bucket', 'region', 'checksum_sha256',
        'preview_key', 'metadata', 'license_type', 'license_status', 'license_expire_at',
        'source_type', 'source_ref', 'version_of', 'is_paid', 'price_cents',
        'category_ids', 'tag_ids', 'extra', 'file', 'relative_path',
    ];

    /** CSV 必填表头（行级字段值仍逐条由 ResourceService 校验） */
    private const REQUIRED_HEADERS = ['title', 'type', 'storage_kind', 'access_mode'];

    /**
     * 解析 CSV 内容为条目列表。
     *
     * @return array<int, array{row_no:int, file:?string, data:array<string, mixed>}>
     */
    public function parseCsv(string $content): array
    {
        if (strlen($content) > self::MAX_CSV_BYTES) {
            $this->fail('file', 'CSV 文件超过 10MB 上限');
        }
        $content = (string) preg_replace('/^\xEF\xBB\xBF/', '', $content);
        if ($content === '' || !mb_check_encoding($content, 'UTF-8')) {
            $this->fail('file', 'CSV 文件必须为 UTF-8 编码');
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            $this->fail('file', 'CSV 临时流创建失败');
        }
        fwrite($stream, $content);
        rewind($stream);

        $header = null;
        $entries = [];
        try {
            while (($cells = fgetcsv($stream, 0, ',', '"', '')) !== false) {
                if ($this->isBlankRow($cells)) {
                    continue;
                }
                if ($header === null) {
                    $header = $this->normalizeHeader($cells);
                    continue;
                }
                if (count($cells) !== count($header)) {
                    $this->fail('file', 'CSV 列数与表头不一致');
                }
                if (count($entries) >= self::MAX_CSV_ROWS) {
                    $this->fail('rows', 'CSV 数据超过 ' . self::MAX_CSV_ROWS . ' 行上限');
                }
                $rowNo = count($entries) + 1;
                $entries[] = $this->normalizeRow($cells, $header, $rowNo);
            }
        } finally {
            fclose($stream);
        }

        if ($header === null) {
            $this->fail('header', 'CSV 缺少表头');
        }
        if ($entries === []) {
            $this->fail('rows', 'CSV 无数据行');
        }

        return $entries;
    }

    /**
     * 解析 batch 条目（1..200 条对象；条目字段逐条由 ResourceService 校验）。
     *
     * @return array<int, array{row_no:int, file:?string, data:array<string, mixed>}>
     */
    public function parseBatch(mixed $items): array
    {
        if (!is_array($items)) {
            throw new BusinessException(422, 40001, 'items 必须为数组', ['fields' => ['items' => ['items 必须为数组']]]);
        }
        $count = count($items);
        if ($count < 1 || $count > self::MAX_BATCH_ITEMS) {
            throw new BusinessException(
                422,
                40001,
                'items 条数须为 1-200',
                ['fields' => ['items' => ['items 条数须为 1-200']]]
            );
        }
        $entries = [];
        $index = 0;
        foreach ($items as $item) {
            $index++;
            if (!is_array($item) || ($item !== [] && array_is_list($item))) {
                throw new BusinessException(
                    422,
                    40001,
                    'items 元素必须为对象',
                    ['fields' => ['items' => ["第 {$index} 条必须为对象"]]]
                );
            }
            $entries[] = ['row_no' => $index, 'file' => null, 'data' => $item];
        }

        return $entries;
    }

    /**
     * 解析 ZIP：校验结构/路径/条目数/解压大小，读取 manifest.csv 并校验引用文件存在。
     *
     * @return array<int, array{row_no:int, file:?string, data:array<string, mixed>}>
     */
    public function parseZip(string $zipPath, string $manifestPath = 'manifest.csv'): array
    {
        $manifestPath = $this->validateRelativePath($manifestPath, 'manifest_path');
        if (!is_file($zipPath)) {
            $this->fail('file', 'ZIP 文件不存在');
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            $this->fail('file', 'ZIP 文件无法打开');
        }
        try {
            $numFiles = (int) $zip->numFiles;
            if ($numFiles > self::MAX_ZIP_ENTRIES) {
                $this->fail('file', 'ZIP 条目超过 ' . self::MAX_ZIP_ENTRIES . ' 个上限');
            }
            $entries = [];
            $totalSize = 0;
            for ($i = 0; $i < $numFiles; $i++) {
                $rawName = (string) $zip->getNameIndex($i);
                if ($rawName === '') {
                    continue;
                }
                if (str_ends_with($rawName, '/')) {
                    continue;
                }
                $normalized = $this->validateRelativePath($rawName, 'file');
                if (method_exists($zip, 'getExternalAttributesIndex')) {
                    $opsys = 0;
                    $attr = 0;
                    if ($zip->getExternalAttributesIndex($i, $opsys, $attr)
                        && $opsys === \ZipArchive::OPSYS_UNIX
                        && ((($attr >> 16) & 0xF000) === 0xA000)) {
                        $this->fail('file', 'ZIP 不允许符号链接条目: ' . $normalized);
                    }
                }
                $stat = $zip->statIndex($i);
                if (!is_array($stat)) {
                    $this->fail('file', 'ZIP 条目信息无法读取');
                }
                $totalSize += (int) ($stat['size'] ?? 0);
                if ($totalSize > self::MAX_ZIP_UNCOMPRESSED_BYTES) {
                    $this->fail('file', 'ZIP 解压后大小超过 1GB 上限');
                }
                $entries[$normalized] = $rawName;
            }
            if (!isset($entries[$manifestPath])) {
                $this->fail('manifest_path', 'ZIP 缺少清单文件 ' . $manifestPath);
            }
            $manifestContent = $zip->getFromName($entries[$manifestPath]);
            if (!is_string($manifestContent)) {
                $this->fail('manifest_path', 'ZIP 清单读取失败');
            }
            $parsed = $this->parseCsv($manifestContent);
            foreach ($parsed as $entry) {
                $file = $entry['file'];
                if ($file === null || $file === '') {
                    continue;
                }
                if (!isset($entries[$file])) {
                    $this->fail('file', 'ZIP 清单引用的文件不存在: ' . $file);
                }
            }

            return $parsed;
        } finally {
            $zip->close();
        }
    }

    /**
     * 读取 ZIP 内某个相对路径条目的内容（不存在/非法返回 null）。
     */
    public function readZipEntry(string $zipPath, string $entryPath): ?string
    {
        try {
            $entryPath = $this->validateRelativePath($entryPath, 'file');
        } catch (BusinessException $e) {
            return null;
        }
        if (!is_file($zipPath)) {
            return null;
        }
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            return null;
        }
        try {
            $content = $zip->getFromName($entryPath);

            return is_string($content) ? $content : null;
        } finally {
            $zip->close();
        }
    }

    /**
     * 计算子项目标键：ZIP 清单条目优先 zip:<sha1(相对路径)>，其余 row:<n>。
     */
    public function computeTargetKey(string $format, int $rowNo, ?string $file = null): string
    {
        if ($format === 'zip' && $file !== null && $file !== '') {
            return 'zip:' . sha1($this->validateRelativePath($file, 'file'));
        }

        return 'row:' . $rowNo;
    }

    /**
     * 校验 ZIP 内相对路径：禁止绝对路径、盘符、反斜杠、空段、. 与 ..。
     */
    public function validateRelativePath(string $path, string $field = 'file'): string
    {
        $path = trim($path);
        if ($path === '' || strlen($path) > 255) {
            $this->fail($field, '路径必须为非空相对路径且不超过 255 字符');
        }
        if (str_contains($path, "\0") || str_contains($path, '\\')) {
            $this->fail($field, '路径包含非法字符');
        }
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            $this->fail($field, '禁止绝对路径');
        }
        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                $this->fail($field, '禁止路径穿越或非法路径段');
            }
        }

        return implode('/', $segments);
    }

    /**
     * @param array<int, mixed> $cells
     * @return string[]
     */
    private function normalizeHeader(array $cells): array
    {
        $header = [];
        $seen = [];
        foreach ($cells as $cell) {
            $name = strtolower(trim((string) $cell));
            if ($name === '') {
                $this->fail('header', 'CSV 表头含空列名');
            }
            if (isset($seen[$name])) {
                $this->fail('header', 'CSV 表头存在重复列: ' . $name);
            }
            if (!in_array($name, self::ALLOWED_HEADERS, true)) {
                $this->fail('header', 'CSV 表头包含未知列: ' . $name);
            }
            $seen[$name] = true;
            $header[] = $name;
        }
        foreach (self::REQUIRED_HEADERS as $required) {
            if (!in_array($required, $header, true)) {
                $this->fail('header', 'CSV 缺少必填表头: ' . $required);
            }
        }

        return $header;
    }

    /**
     * @param array<int, mixed> $cells
     * @param string[] $header
     * @return array{row_no:int, file:?string, data:array<string, mixed>}
     */
    private function normalizeRow(array $cells, array $header, int $rowNo): array
    {
        $data = [];
        $file = null;
        foreach ($header as $index => $name) {
            $raw = isset($cells[$index]) ? trim((string) $cells[$index]) : '';
            if ($name === 'file' || $name === 'relative_path') {
                if ($raw !== '') {
                    $file = $this->validateRelativePath($raw, 'file');
                }
                continue;
            }
            if ($raw === '') {
                continue;
            }
            $data[$name] = $this->convertField($name, $raw);
        }

        return ['row_no' => $rowNo, 'file' => $file, 'data' => $data];
    }

    private function convertField(string $name, string $raw): mixed
    {
        switch ($name) {
            case 'price_cents':
            case 'size_bytes':
            case 'version_of':
                return preg_match('/^\d+$/', $raw) === 1 ? (int) $raw : $raw;
            case 'is_paid':
                $lower = strtolower($raw);
                if (in_array($lower, ['true', '1', 'yes'], true)) {
                    return true;
                }
                if (in_array($lower, ['false', '0', 'no'], true)) {
                    return false;
                }

                return $raw;
            case 'category_ids':
            case 'tag_ids':
                return $this->parseIdList($raw);
            case 'extra':
            case 'metadata':
                $decoded = json_decode($raw, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    return $decoded;
                }

                return $raw;
            default:
                return $raw;
        }
    }

    private function parseIdList(string $raw): mixed
    {
        $trimmed = trim($raw);
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $ids = [];
                foreach ($decoded as $item) {
                    if (is_int($item) || (is_string($item) && preg_match('/^\d+$/', trim($item)) === 1)) {
                        $ids[] = (int) $item;
                    } else {
                        return $raw;
                    }
                }

                return array_values(array_unique($ids));
            }

            return $raw;
        }
        $parts = preg_split('/[,|;]+/', $trimmed) ?: [];
        $ids = [];
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/^\d+$/', $part) !== 1) {
                return $raw;
            }
            $ids[] = (int) $part;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param array<int, mixed> $cells
     */
    private function isBlankRow(array $cells): bool
    {
        if ($cells === [null] || $cells === []) {
            return true;
        }
        foreach ($cells as $cell) {
            if (trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    private function fail(string $field, string $message): never
    {
        throw new BusinessException(422, 42210, $message, ['fields' => [$field => [$message]]]);
    }
}
