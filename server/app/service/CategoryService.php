<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

class CategoryService
{
    public function list(array $filters, int $page, int $pageSize): array
    {
        $query = Db::table('resource_category');
        $parentRaw = $filters['parent_id'] ?? null;
        if ($parentRaw !== null && $parentRaw !== '') {
            $parentId = InputValidator::intValue('parent_id', $parentRaw, 0);
            $query->where('parent_id', $parentId);
        }
        $total = (int) $query->count();
        $rows = $query->order('sort', 'asc')
            ->order('category_id', 'asc')
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        $visibilityMap = (new ContentVisibilityService())->resourceCategoryVisibilityMap();

        return [
            'list'      => array_map(fn ($row) => $this->formatCategory($row, $visibilityMap), $rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function tree(): array
    {
        $rows = Db::table('resource_category')
            ->order('sort', 'asc')
            ->order('category_id', 'asc')
            ->select()
            ->toArray();
        $visibilityMap = (new ContentVisibilityService())->resourceCategoryVisibilityMap();
        $childrenMap = [];
        foreach ($rows as $row) {
            $childrenMap[(int) $row['parent_id']][] = $this->formatCategory($row, $visibilityMap);
        }
        $build = function (int $parentId) use (&$build, &$childrenMap): array {
            $nodes = $childrenMap[$parentId] ?? [];
            foreach ($nodes as &$node) {
                $node['children'] = $build((int) $node['category_id']);
            }
            unset($node);

            return $nodes;
        };

        return $build(0);
    }

    /**
     * C 端公共分类树：仅 status=active，从 parent_id=0 递归，children 无子节点为空数组。
     */
    public function publicTree(): array
    {
        $rows = Db::table('resource_category')
            ->where('status', 1)
            ->order('sort', 'asc')
            ->order('category_id', 'asc')
            ->select()
            ->toArray();
        $childrenMap = [];
        foreach ($rows as $row) {
            $childrenMap[(int) $row['parent_id']][] = $this->formatPublicCategory($row);
        }
        $build = function (int $parentId) use (&$build, &$childrenMap): array {
            $nodes = $childrenMap[$parentId] ?? [];
            foreach ($nodes as &$node) {
                $node['children'] = $build((int) $node['category_id']);
            }
            unset($node);

            return $nodes;
        };

        return $build(0);
    }

    public function create(array $data, int $actorId): array
    {
        $name = InputValidator::requireString($data, 'name', 64);
        $parentId = 0;
        if (array_key_exists('parent_id', $data) && $data['parent_id'] !== null && $data['parent_id'] !== '') {
            $parentId = InputValidator::intValue('parent_id', $data['parent_id'], 0);
            if ($parentId > 0) {
                $this->assertParentExists($parentId);
            }
        }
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

        if (Db::table('resource_category')->where('parent_id', $parentId)->where('name', $name)->find() !== null) {
            throw new BusinessException(409, 40901, '同级分类名称已存在');
        }
        if ($slug !== null && Db::table('resource_category')->where('slug', $slug)->find() !== null) {
            throw new BusinessException(409, 40901, '分类 slug 已存在');
        }

        $now = date('Y-m-d H:i:s');
        try {
            $categoryId = (int) Db::table('resource_category')->insertGetId([
                'parent_id'  => $parentId,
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
                throw new BusinessException(409, 40901, '分类名称或 slug 已存在');
            }
            throw $e;
        }
        if ($categoryId <= 0) {
            throw new \RuntimeException('create category failed');
        }

        $category = $this->getById($categoryId);
        (new AuditService())->write($actorId, 'category.create', 'resource_category', (string) $categoryId, null, $category);

        return $category;
    }

    public function update(int $categoryId, array $data, int $actorId): array
    {
        $row = Db::table('resource_category')->where('category_id', $categoryId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '分类不存在');
        }
        $before = $this->formatCategory($row);
        $updates = [];

        if (array_key_exists('parent_id', $data)) {
            $parentId = $data['parent_id'] === null ? 0 : InputValidator::intValue('parent_id', $data['parent_id'], 0);
            if ($parentId === $categoryId) {
                InputValidator::failField('parent_id', '不能将自身设为父分类', 40002);
            }
            if ($parentId > 0) {
                $this->assertParentExists($parentId);
                if ($this->isDescendant($categoryId, $parentId)) {
                    InputValidator::failField('parent_id', '不能将子分类设为父分类', 40002);
                }
            }
            $updates['parent_id'] = $parentId;
        }
        if (array_key_exists('name', $data)) {
            $name = InputValidator::requireString($data, 'name', 64);
            $effectiveParent = $updates['parent_id'] ?? (int) $row['parent_id'];
            $dup = Db::table('resource_category')
                ->where('parent_id', $effectiveParent)
                ->where('name', $name)
                ->where('category_id', '<>', $categoryId)
                ->find();
            if ($dup !== null) {
                throw new BusinessException(409, 40901, '同级分类名称已存在');
            }
            $updates['name'] = $name;
        }
        if (array_key_exists('slug', $data)) {
            $slug = InputValidator::optionalString($data, 'slug', 64, true, null);
            if ($slug === '') {
                $slug = null;
            }
            if ($slug !== null) {
                $dup = Db::table('resource_category')
                    ->where('slug', $slug)
                    ->where('category_id', '<>', $categoryId)
                    ->find();
                if ($dup !== null) {
                    throw new BusinessException(409, 40901, '分类 slug 已存在');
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
            Db::table('resource_category')->where('category_id', $categoryId)->update($updates);
        } catch (\Throwable $e) {
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '分类名称或 slug 已存在');
            }
            throw $e;
        }

        $after = $this->getById($categoryId);
        (new AuditService())->write($actorId, 'category.update', 'resource_category', (string) $categoryId, $before, $after);

        return $after;
    }

    public function delete(int $categoryId, int $actorId): void
    {
        $row = Db::table('resource_category')->where('category_id', $categoryId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '分类不存在');
        }
        if ((int) Db::table('resource_category')->where('parent_id', $categoryId)->count() > 0) {
            throw new BusinessException(409, 40902, '存在子分类，禁止删除');
        }
        if ((int) Db::table('resource_category_rel')->where('category_id', $categoryId)->count() > 0) {
            throw new BusinessException(409, 40902, '分类已被资源引用，禁止删除');
        }
        $before = $this->formatCategory($row);
        Db::table('resource_category')->where('category_id', $categoryId)->delete();
        (new AuditService())->write($actorId, 'category.delete', 'resource_category', (string) $categoryId, $before, null);
    }

    private function getById(int $categoryId): array
    {
        $row = Db::table('resource_category')->where('category_id', $categoryId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '分类不存在');
        }

        return $this->formatCategory($row);
    }

    private function assertParentExists(int $parentId): void
    {
        if (Db::table('resource_category')->where('category_id', $parentId)->find() === null) {
            InputValidator::failField('parent_id', '父分类不存在', 40002);
        }
    }

    private function isDescendant(int $categoryId, int $candidateParentId): bool
    {
        $current = $candidateParentId;
        $guard = 0;
        while ($current > 0 && $guard < 1000) {
            if ($current === $categoryId) {
                return true;
            }
            $parent = Db::table('resource_category')->where('category_id', $current)->value('parent_id');
            $current = $parent !== null ? (int) $parent : 0;
            $guard++;
        }

        return false;
    }

    private function formatCategory(array $row, ?array $visibilityMap = null): array
    {
        $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;
        $categoryId = (int) $row['category_id'];
        $visibilityMap = $visibilityMap ?? (new ContentVisibilityService())->resourceCategoryVisibilityMap();
        $effective = $visibilityMap[$categoryId]['effective'] ?? ((int) ($row['mp_visible'] ?? 1) === 1);

        return [
            'category_id'          => $categoryId,
            'parent_id'            => (int) $row['parent_id'],
            'name'                 => (string) $row['name'],
            'slug'                 => $slug,
            'sort'                 => (int) $row['sort'],
            'status'               => InputValidator::statusLabel((int) $row['status']),
            'mp_visible'           => (int) ($row['mp_visible'] ?? 1) === 1,
            'mp_visible_effective' => $effective,
            'created_at'           => TimeFormat::rfc3339((string) $row['created_at']),
            'updated_at'           => TimeFormat::rfc3339((string) $row['updated_at']),
        ];
    }

    private function formatPublicCategory(array $row): array
    {
        $slug = isset($row['slug']) && $row['slug'] !== null && $row['slug'] !== '' ? (string) $row['slug'] : null;

        return [
            'category_id' => (int) $row['category_id'],
            'parent_id'   => (int) $row['parent_id'],
            'name'        => (string) $row['name'],
            'slug'        => $slug,
            'sort'        => (int) $row['sort'],
            'status'      => InputValidator::statusLabel((int) $row['status']),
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
