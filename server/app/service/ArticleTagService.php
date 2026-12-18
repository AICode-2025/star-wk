<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 资讯标签词典（article_tag，按名称与 article.tags JSON 数组精确匹配，不建关联表）。
 */
class ArticleTagService
{
    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('article_tag');
        $keyword = $filters['keyword'] ?? '';
        if (!is_string($keyword)) {
            InputValidator::failField('keyword', 'keyword 必须为字符串');
        }
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $query->where('name', 'like', '%' . $keyword . '%');
        }
        $status = $filters['status'] ?? '';
        if ($status !== null && $status !== '') {
            $query->where('status', InputValidator::statusToInt($status));
        }
        $total = (int) $query->count();
        $rows = $query->order('tag_id', 'desc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => array_map([$this, 'format'], $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function create(array $data, int $actorId): array
    {
        $name = InputValidator::requireString($data, 'name', 32);
        $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
        if ($slug === '') {
            $slug = null;
        }
        $status = InputValidator::statusToInt($data['status'] ?? null);
        $mpVisible = array_key_exists('mp_visible', $data) && $data['mp_visible'] !== null
            ? InputValidator::boolValue('mp_visible', $data['mp_visible'])
            : true;

        if (Db::table('article_tag')->where('name', $name)->find() !== null) {
            throw new BusinessException(409, 40901, '资讯标签名称已存在');
        }
        if ($slug !== null && Db::table('article_tag')->where('slug', $slug)->find() !== null) {
            throw new BusinessException(409, 40901, '资讯标签 slug 已存在');
        }

        $now = date('Y-m-d H:i:s');
        try {
            $tagId = (int) Db::table('article_tag')->insertGetId([
                'name'       => $name,
                'slug'       => $slug,
                'status'     => $status,
                'mp_visible' => $mpVisible ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '资讯标签名称或 slug 已存在');
            }
            throw $e;
        }
        if ($tagId <= 0) {
            throw new \RuntimeException('create article tag failed');
        }

        $tag = $this->getById($tagId);
        (new AuditService())->write($actorId, 'tag.create', 'article_tag', (string) $tagId, null, $tag);

        return $tag;
    }

    public function update(int $tagId, array $data, int $actorId): array
    {
        $row = Db::table('article_tag')->where('tag_id', $tagId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯标签不存在');
        }
        $before = $this->format($row);
        $updates = [];

        if (array_key_exists('name', $data)) {
            $name = InputValidator::requireString($data, 'name', 32);
            $dup = Db::table('article_tag')->where('name', $name)->where('tag_id', '<>', $tagId)->find();
            if ($dup !== null) {
                throw new BusinessException(409, 40901, '资讯标签名称已存在');
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('slug', $data)) {
            $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
            if ($slug === '') {
                $slug = null;
            }
            if ($slug !== null) {
                $dup = Db::table('article_tag')->where('slug', $slug)->where('tag_id', '<>', $tagId)->find();
                if ($dup !== null) {
                    throw new BusinessException(409, 40901, '资讯标签 slug 已存在');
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
            Db::table('article_tag')->where('tag_id', $tagId)->update($updates);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '资讯标签名称或 slug 已存在');
            }
            throw $e;
        }

        $after = $this->getById($tagId);
        (new AuditService())->write($actorId, 'tag.update', 'article_tag', (string) $tagId, $before, $after);

        return $after;
    }

    private function getById(int $tagId): array
    {
        $row = Db::table('article_tag')->where('tag_id', $tagId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯标签不存在');
        }

        return $this->format($row);
    }

    private function format(array $row): array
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

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
