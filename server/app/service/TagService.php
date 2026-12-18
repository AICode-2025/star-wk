<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

class TagService
{
    public function list(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'tag_id',
        string $sortDir = 'desc'
    ): array {
        $sortMap = [
            'tag_id'     => 'tag_id',
            'name'       => 'name',
            'created_at' => 'created_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('resource_tag');
        $keyword = $filters['keyword'] ?? '';
        if (!is_string($keyword)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $query->where('name', 'like', '%' . $keyword . '%');
        }
        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatTag'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    /**
     * C 端公共标签列表：仅 status=active，分页、keyword 模糊匹配 name、排序白名单。
     */
    public function publicList(
        array $filters,
        int $page,
        int $pageSize,
        string $sortField = 'tag_id',
        string $sortDir = 'desc'
    ): array {
        $sortMap = [
            'tag_id'     => 'tag_id',
            'name'       => 'name',
            'created_at' => 'created_at',
        ];
        if (!isset($sortMap[$sortField])) {
            InputValidator::failField('sort', '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            InputValidator::failField('sort', '排序方向无效');
        }

        $query = Db::table('resource_tag')->where('status', 1);
        $keyword = $filters['keyword'] ?? '';
        if ($keyword === null) {
            $keyword = '';
        }
        if (!is_string($keyword)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $query->where('name', 'like', '%' . $keyword . '%');
        }
        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'formatPublicTag'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function create(array $data, int $actorId): array
    {
        $name = InputValidator::requireString($data, 'name', 64);
        $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
        if ($slug === '') {
            $slug = null;
        }
        $status = InputValidator::statusToInt($data['status'] ?? null);
        $mpVisible = array_key_exists('mp_visible', $data) && $data['mp_visible'] !== null
            ? InputValidator::boolValue('mp_visible', $data['mp_visible'])
            : true;

        if (Db::table('resource_tag')->where('name', $name)->find() !== null) {
            throw new BusinessException(409, 40901, '标签名称已存在');
        }
        if ($slug !== null && Db::table('resource_tag')->where('slug', $slug)->find() !== null) {
            throw new BusinessException(409, 40901, '标签 slug 已存在');
        }

        $now = date('Y-m-d H:i:s');
        try {
            $tagId = (int) Db::table('resource_tag')->insertGetId([
                'name'       => $name,
                'slug'       => $slug,
                'status'     => $status,
                'mp_visible' => $mpVisible ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '标签名称或 slug 已存在');
            }
            throw $e;
        }
        if ($tagId <= 0) {
            throw new \RuntimeException('create tag failed');
        }

        $tag = $this->getById($tagId);
        (new AuditService())->write($actorId, 'tag.create', 'resource_tag', (string) $tagId, null, $tag);

        return $tag;
    }

    public function update(int $tagId, array $data, int $actorId): array
    {
        $row = Db::table('resource_tag')->where('tag_id', $tagId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '标签不存在');
        }
        $before = $this->formatTag($row);
        $updates = [];

        if (array_key_exists('name', $data)) {
            $name = InputValidator::requireString($data, 'name', 64);
            $dup = Db::table('resource_tag')->where('name', $name)->where('tag_id', '<>', $tagId)->find();
            if ($dup !== null) {
                throw new BusinessException(409, 40901, '标签名称已存在');
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('slug', $data)) {
            $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
            if ($slug === '') {
                $slug = null;
            }
            if ($slug !== null) {
                $dup = Db::table('resource_tag')->where('slug', $slug)->where('tag_id', '<>', $tagId)->find();
                if ($dup !== null) {
                    throw new BusinessException(409, 40901, '标签 slug 已存在');
                }
            }
            $updates['slug'] = $slug;
        }
        if (array_key_exists('status', $data)) {
            $updates['status'] = InputValidator::statusToInt($data['status']);
        }
        if (array_key_exists('mp_visible', $data)) {
            if ($data['mp_visible'] === null) {
                InputValidator::failField('mp_visible', 'mp_visible 必须为布尔值');
            }
            $updates['mp_visible'] = InputValidator::boolValue('mp_visible', $data['mp_visible']) ? 1 : 0;
        }

        if ($updates === []) {
            throw new BusinessException(422, 40001, '没有可更新字段');
        }
        $updates['updated_at'] = date('Y-m-d H:i:s');
        try {
            Db::table('resource_tag')->where('tag_id', $tagId)->update($updates);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '标签名称或 slug 已存在');
            }
            throw $e;
        }

        $after = $this->getById($tagId);
        (new AuditService())->write($actorId, 'tag.update', 'resource_tag', (string) $tagId, $before, $after);

        return $after;
    }

    public function delete(int $tagId, int $actorId): void
    {
        $row = Db::table('resource_tag')->where('tag_id', $tagId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '标签不存在');
        }
        if ((int) Db::table('resource_tag_rel')->where('tag_id', $tagId)->count() > 0) {
            throw new BusinessException(409, 40902, '标签已被资源引用，禁止删除');
        }
        $before = $this->formatTag($row);
        Db::table('resource_tag')->where('tag_id', $tagId)->delete();
        (new AuditService())->write($actorId, 'tag.delete', 'resource_tag', (string) $tagId, $before, null);
    }

    private function getById(int $tagId): array
    {
        $row = Db::table('resource_tag')->where('tag_id', $tagId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '标签不存在');
        }

        return $this->formatTag($row);
    }

    private function formatTag(array $row): array
    {
        $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;

        return [
            'tag_id'     => (int) $row['tag_id'],
            'name'       => (string) $row['name'],
            'slug'       => $slug,
            'status'     => InputValidator::statusLabel((int) $row['status']),
            'mp_visible' => (int) ($row['mp_visible'] ?? 1) === 1,
            'created_at' => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at' => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatPublicTag(array $row): array
    {
        $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;

        return [
            'tag_id'     => (int) $row['tag_id'],
            'name'       => (string) $row['name'],
            'slug'       => $slug,
            'status'     => InputValidator::statusLabel((int) $row['status']),
            'created_at' => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at' => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
