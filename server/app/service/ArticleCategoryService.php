<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

/**
 * 资讯分类/栏目（article_category，单级扁平；与资源分类独立）。
 */
class ArticleCategoryService
{
    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('article_category');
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
        $rows = $query->order('sort', 'asc')
            ->order('category_id', 'asc')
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
        $name = InputValidator::requireString($data, 'name', 64);
        $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
        if ($slug === '') {
            $slug = null;
        }
        $sort = array_key_exists('sort', $data) && $data['sort'] !== null
            ? InputValidator::intValue('sort', $data['sort'])
            : 0;
        $status = InputValidator::statusToInt($data['status'] ?? null);
        $mpVisible = array_key_exists('mp_visible', $data) && $data['mp_visible'] !== null
            ? InputValidator::boolValue('mp_visible', $data['mp_visible'])
            : true;

        if (Db::table('article_category')->where('name', $name)->find() !== null) {
            throw new BusinessException(409, 40901, '资讯分类名称已存在');
        }
        if ($slug !== null && Db::table('article_category')->where('slug', $slug)->find() !== null) {
            throw new BusinessException(409, 40901, '资讯分类 slug 已存在');
        }

        $now = date('Y-m-d H:i:s');
        try {
            $categoryId = (int) Db::table('article_category')->insertGetId([
                'name'       => $name,
                'slug'       => $slug,
                'sort'       => $sort,
                'status'     => $status,
                'mp_visible' => $mpVisible ? 1 : 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '资讯分类名称或 slug 已存在');
            }
            throw $e;
        }
        if ($categoryId <= 0) {
            throw new \RuntimeException('create article category failed');
        }

        $category = $this->getById($categoryId);
        (new AuditService())->write($actorId, 'category.create', 'article_category', (string) $categoryId, null, $category);

        return $category;
    }

    public function update(int $categoryId, array $data, int $actorId): array
    {
        $row = Db::table('article_category')->where('category_id', $categoryId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯分类不存在');
        }
        $before = $this->format($row);
        $updates = [];

        if (array_key_exists('name', $data)) {
            $name = InputValidator::requireString($data, 'name', 64);
            $dup = Db::table('article_category')
                ->where('name', $name)
                ->where('category_id', '<>', $categoryId)
                ->find();
            if ($dup !== null) {
                throw new BusinessException(409, 40901, '资讯分类名称已存在');
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('slug', $data)) {
            $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
            if ($slug === '') {
                $slug = null;
            }
            if ($slug !== null) {
                $dup = Db::table('article_category')
                    ->where('slug', $slug)
                    ->where('category_id', '<>', $categoryId)
                    ->find();
                if ($dup !== null) {
                    throw new BusinessException(409, 40901, '资讯分类 slug 已存在');
                }
            }
            $updates['slug'] = $slug;
        }
        if (array_key_exists('sort', $data)) {
            $updates['sort'] = $data['sort'] === null ? 0 : InputValidator::intValue('sort', $data['sort']);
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
            Db::table('article_category')->where('category_id', $categoryId)->update($updates);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '资讯分类名称或 slug 已存在');
            }
            throw $e;
        }

        $after = $this->getById($categoryId);
        (new AuditService())->write($actorId, 'category.update', 'article_category', (string) $categoryId, $before, $after);

        return $after;
    }

    public function delete(int $categoryId, int $actorId): void
    {
        $row = Db::table('article_category')->where('category_id', $categoryId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯分类不存在');
        }
        if ((int) Db::table('article')->where('category_id', $categoryId)->count() > 0) {
            throw new BusinessException(409, 40902, '分类已被资讯引用，禁止删除');
        }
        $before = $this->format($row);
        Db::table('article_category')->where('category_id', $categoryId)->delete();
        (new AuditService())->write($actorId, 'category.delete', 'article_category', (string) $categoryId, $before, null);
    }

    public function exists(int $categoryId): bool
    {
        return Db::table('article_category')->where('category_id', $categoryId)->find() !== null;
    }

    private function getById(int $categoryId): array
    {
        $row = Db::table('article_category')->where('category_id', $categoryId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '资讯分类不存在');
        }

        return $this->format($row);
    }

    private function format(array $row): array
    {
        $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;

        return [
            'category_id' => (int) $row['category_id'],
            'name'        => (string) $row['name'],
            'slug'        => $slug,
            'sort'        => (int) $row['sort'],
            'status'      => InputValidator::statusLabel((int) $row['status']),
            'mp_visible'  => (int) ($row['mp_visible'] ?? 1) === 1,
            'created_at'  => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'  => TimeFormat::rfc3339((string) $row['updated_at']),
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
