<?php
declare(strict_types=1);

namespace app\service;

use app\exception\BusinessException;
use app\support\InputValidator;
use app\support\TimeFormat;
use think\facade\Db;

class RbacService
{
    public function getAdminAuth(int $adminId): ?array
    {
        $admin = Db::table('admin_user')->where('admin_id', $adminId)->find();
        if ($admin === null) {
            return null;
        }
        $profile = Db::table('admin_profile')->where('admin_id', $adminId)->find();

        $boundRoleIds = array_map('intval', Db::table('user_role')->where('admin_id', $adminId)->column('role_id'));
        $roles = [];
        if ($boundRoleIds !== []) {
            $roles = Db::table('role')
                ->whereIn('role_id', $boundRoleIds)
                ->order('role_id', 'asc')
                ->select()
                ->toArray();
        }

        $roleIds = array_map(fn ($r) => (int) $r['role_id'], $roles);
        $activeRoleIds = [];
        foreach ($roles as $role) {
            if ((int) $role['status'] === 1) {
                $activeRoleIds[] = (int) $role['role_id'];
            }
        }

        $rolePermRows = $roleIds !== []
            ? Db::table('role_permission')->whereIn('role_id', $roleIds)->select()->toArray()
            : [];
        $permissionIds = array_values(array_unique(array_map(fn ($r) => (int) $r['permission_id'], $rolePermRows)));
        $permissionCodeMap = [];
        if ($permissionIds !== []) {
            $permissionRows = Db::table('permission')
                ->whereIn('permission_id', $permissionIds)
                ->select()
                ->toArray();
            foreach ($permissionRows as $permission) {
                $permissionCodeMap[(int) $permission['permission_id']] = (string) $permission['perm_code'];
            }
        }

        $rolePermissions = [];
        foreach ($rolePermRows as $row) {
            $rid = (int) $row['role_id'];
            $pid = (int) $row['permission_id'];
            if (isset($permissionCodeMap[$pid])) {
                $rolePermissions[$rid][] = $permissionCodeMap[$pid];
            }
        }
        foreach ($rolePermissions as &$codes) {
            $codes = array_values(array_unique($codes));
            sort($codes);
        }
        unset($codes);

        $roleCategoryRows = $roleIds !== []
            ? Db::table('role_category')->whereIn('role_id', $roleIds)->order('category_id', 'asc')->select()->toArray()
            : [];
        $roleCategories = [];
        foreach ($roleCategoryRows as $row) {
            $roleCategories[(int) $row['role_id']][] = (int) $row['category_id'];
        }
        foreach ($roleCategories as &$catIds) {
            $catIds = array_values(array_unique($catIds));
            sort($catIds);
        }
        unset($catIds);

        $scopeRank = ['self' => 1, 'category' => 2, 'all' => 3];
        $dataScope = 'self';
        $effectivePermissions = [];
        $effectiveCategoryIds = [];
        $roleOut = [];
        foreach ($roles as $role) {
            $rid = (int) $role['role_id'];
            $codes = $rolePermissions[$rid] ?? [];
            $roleScope = (string) $role['data_scope'];
            $roleCategoryIds = $roleScope === 'category' ? ($roleCategories[$rid] ?? []) : [];
            if ((int) $role['status'] === 1) {
                $effectivePermissions = array_merge($effectivePermissions, $codes);
                if (($scopeRank[$roleScope] ?? 0) > ($scopeRank[$dataScope] ?? 0)) {
                    $dataScope = $roleScope;
                }
                if ($roleScope === 'category') {
                    $effectiveCategoryIds = array_merge($effectiveCategoryIds, $roleCategoryIds);
                }
            }
            $roleOut[] = [
                'role_id'      => $rid,
                'name'         => (string) $role['name'],
                'description'  => (string) ($role['description'] ?? ''),
                'permissions'  => $codes,
                'data_scope'   => $roleScope,
                'status'       => $this->statusLabel((int) $role['status']),
                'category_ids' => $roleCategoryIds,
                'is_builtin'   => (int) ($role['is_builtin'] ?? 0) === 1,
                'created_at'   => TimeFormat::rfc3339((string) $role['created_at']),
                'updated_at'   => TimeFormat::rfc3339((string) $role['updated_at']),
            ];
        }
        $effectivePermissions = array_values(array_unique($effectivePermissions));
        sort($effectivePermissions);
        $effectiveCategoryIds = $dataScope === 'category'
            ? array_values(array_unique($effectiveCategoryIds))
            : [];
        sort($effectiveCategoryIds);

        $displayName = $profile !== null ? (string) ($profile['display_name'] ?? '') : '';
        $adminOut = [
            'admin_id'     => (int) $admin['admin_id'],
            'username'     => (string) $admin['username'],
            'display_name' => $displayName !== '' ? $displayName : null,
            'status'       => $this->statusLabel((int) $admin['status']),
            'role_ids'     => array_values($roleIds),
            'roles'        => $roleOut,
            'permissions'  => $effectivePermissions,
            'data_scope'   => $dataScope,
            'category_ids' => $effectiveCategoryIds,
        ];

        return [
            'admin'           => $adminOut,
            'permissions'     => $effectivePermissions,
            'role_ids'        => array_values($roleIds),
            'active_role_ids' => array_values($activeRoleIds),
            'data_scope'      => $dataScope,
            'category_ids'    => $effectiveCategoryIds,
        ];
    }

    public function hasPermission(array $context, string $permCode): bool
    {
        $permissions = $context['permissions'] ?? ($context['admin']['permissions'] ?? []);

        return is_array($permissions) && in_array($permCode, $permissions, true);
    }

    public function canAccessCategory(array $context, int $categoryId): bool
    {
        $scope = (string) ($context['data_scope'] ?? ($context['admin']['data_scope'] ?? 'self'));
        if ($scope === 'all') {
            return true;
        }
        if ($scope !== 'category') {
            return false;
        }
        $roleIds = $context['active_role_ids'] ?? ($context['role_ids'] ?? []);
        if (!is_array($roleIds) || $roleIds === []) {
            return false;
        }
        $roleIds = array_values(array_map('intval', $roleIds));

        return Db::table('role_category')
            ->whereIn('role_id', $roleIds)
            ->where('category_id', $categoryId)
            ->find() !== null;
    }

    public function listAdmins(
        int $page,
        int $pageSize,
        string $keyword = '',
        string $sortField = 'admin_id',
        string $sortDir = 'desc',
        ?string $status = null
    ): array {
        $sortMap = [
            'admin_id'   => 'admin_id',
            'username'   => 'username',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('admin_user');
        if ($keyword !== '') {
            $like = '%' . $keyword . '%';
            $profileAdminIds = Db::table('admin_profile')
                ->where('display_name', 'like', $like)
                ->column('admin_id');
            $profileAdminIds = array_values(array_map('intval', $profileAdminIds));
            $query->where(function ($q) use ($like, $profileAdminIds) {
                $q->where('username', 'like', $like);
                if ($profileAdminIds !== []) {
                    $q->whereOr('admin_id', 'in', $profileAdminIds);
                }
            });
        }
        if ($status !== null && $status !== '') {
            $query->where('status', $this->parseStatus($status));
        }

        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->buildAdminRows($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function createAdmin(array $data, int $actorId): array
    {
        $username = trim((string) ($data['username'] ?? ''));
        if ($username === '' || mb_strlen($username) > 64) {
            throw new BusinessException(422, 40001, 'username 必填且不超过 64 字符');
        }
        $password = (string) ($data['password'] ?? '');
        if ($password === '') {
            throw new BusinessException(422, 40001, 'password 必填');
        }
        $displayName = array_key_exists('display_name', $data) && $data['display_name'] !== null
            ? trim((string) $data['display_name'])
            : '';
        if (mb_strlen($displayName) > 64) {
            throw new BusinessException(422, 40001, 'display_name 不超过 64 字符');
        }
        $roleIds = $this->validateRoleIds($data['role_ids'] ?? null, true);
        $status = $this->parseStatus($data['status'] ?? null);

        if (Db::table('admin_user')->where('username', $username)->find() !== null) {
            throw new BusinessException(409, 40901, '账号已存在');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($hash === false) {
            throw new \RuntimeException('password_hash failed');
        }
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $newId = (int) Db::table('admin_user')->insertGetId([
                'username'      => $username,
                'password_hash' => $hash,
                'status'        => $status,
                'created_at'    => $now,
                'updated_at'    => $now,
            ]);
            if ($newId <= 0) {
                throw new \RuntimeException('create admin failed');
            }
            Db::table('admin_profile')->insert([
                'admin_id'      => $newId,
                'display_name'  => $displayName,
                'last_login_at' => null,
                'updated_at'    => $now,
            ]);
            foreach ($roleIds as $roleId) {
                Db::table('user_role')->insert([
                    'admin_id'   => $newId,
                    'role_id'    => $roleId,
                    'created_at' => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '账号已存在');
            }
            throw $e;
        }

        (new AuditService())->write($actorId, 'admin.create', 'admin_user', (string) $newId, null, [
            'admin_id'     => $newId,
            'username'     => $username,
            'display_name' => $displayName !== '' ? $displayName : null,
            'status'       => $this->statusLabel($status),
            'role_ids'     => $roleIds,
        ]);

        return $this->getAdminById($newId);
    }

    public function updateAdmin(int $adminId, array $data, int $actorId): array
    {
        $admin = Db::table('admin_user')->where('admin_id', $adminId)->find();
        if ($admin === null) {
            throw new BusinessException(404, 40401, '管理员不存在');
        }
        $before = $this->adminSnapshot($adminId);

        $adminUpdates = [];
        $profileUpdates = [];
        $passwordChanged = false;

        if (array_key_exists('display_name', $data)) {
            $displayName = $data['display_name'] === null ? '' : trim((string) $data['display_name']);
            if (mb_strlen($displayName) > 64) {
                throw new BusinessException(422, 40001, 'display_name 不超过 64 字符');
            }
            $profileUpdates['display_name'] = $displayName;
        }
        if (array_key_exists('password', $data)) {
            $password = (string) ($data['password'] ?? '');
            if ($password === '') {
                throw new BusinessException(422, 40001, 'password 不能为空');
            }
            $hash = password_hash($password, PASSWORD_DEFAULT);
            if ($hash === false) {
                throw new \RuntimeException('password_hash failed');
            }
            $adminUpdates['password_hash'] = $hash;
            $passwordChanged = true;
        }
        $roleIds = null;
        if (array_key_exists('role_ids', $data)) {
            $roleIds = $this->validateRoleIds($data['role_ids'], false);
        }
        if (array_key_exists('status', $data)) {
            $newStatus = $this->parseStatus($data['status']);
            if ($adminId === $actorId && $newStatus === 0) {
                throw new BusinessException(409, 40902, '不能禁用当前登录账号');
            }
            $adminUpdates['status'] = $newStatus;
        }

        if ($adminUpdates === [] && $profileUpdates === [] && $roleIds === null) {
            throw new BusinessException(422, 40001, '没有可更新字段');
        }

        $now = date('Y-m-d H:i:s');
        if ($adminUpdates !== []) {
            $adminUpdates['updated_at'] = $now;
        }

        Db::startTrans();
        try {
            if ($adminUpdates !== []) {
                Db::table('admin_user')->where('admin_id', $adminId)->update($adminUpdates);
            }
            if ($profileUpdates !== []) {
                $profile = Db::table('admin_profile')->where('admin_id', $adminId)->find();
                if ($profile !== null) {
                    $profileUpdates['updated_at'] = $now;
                    Db::table('admin_profile')->where('admin_id', $adminId)->update($profileUpdates);
                } else {
                    Db::table('admin_profile')->insert([
                        'admin_id'      => $adminId,
                        'display_name'  => (string) ($profileUpdates['display_name'] ?? ''),
                        'last_login_at' => null,
                        'updated_at'    => $now,
                    ]);
                }
            }
            if ($roleIds !== null) {
                Db::table('user_role')->where('admin_id', $adminId)->delete();
                foreach ($roleIds as $roleId) {
                    Db::table('user_role')->insert([
                        'admin_id'   => $adminId,
                        'role_id'    => $roleId,
                        'created_at' => $now,
                    ]);
                }
            }
            $disabled = isset($adminUpdates['status']) && (int) $adminUpdates['status'] === 0;
            if ($passwordChanged || $disabled) {
                Db::table('admin_session')->where('admin_id', $adminId)->delete();
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            throw $e;
        }

        $after = $this->adminSnapshot($adminId);
        if ($passwordChanged) {
            $after['password_changed'] = true;
        }
        (new AuditService())->write($actorId, 'admin.update', 'admin_user', (string) $adminId, $before, $after);

        return $this->getAdminById($adminId);
    }

    public function listRoles(
        int $page,
        int $pageSize,
        string $keyword = '',
        string $sortField = 'role_id',
        string $sortDir = 'desc'
    ): array {
        $sortMap = [
            'role_id'    => 'role_id',
            'name'       => 'name',
            'created_at' => 'created_at',
            'updated_at' => 'updated_at',
        ];
        if (!isset($sortMap[$sortField])) {
            throw new BusinessException(422, 40001, '排序字段不支持');
        }
        $sortDir = strtolower($sortDir);
        if (!in_array($sortDir, ['asc', 'desc'], true)) {
            throw new BusinessException(422, 40001, '排序方向无效');
        }

        $query = Db::table('role');
        if ($keyword !== '') {
            $query->where('name', 'like', '%' . $keyword . '%');
        }
        $total = (int) $query->count();
        $rows = $query->order($sortMap[$sortField], $sortDir)
            ->page($page, $pageSize)
            ->select()
            ->toArray();

        return [
            'list'      => $this->buildRoleRows($rows),
            'total'     => $total,
            'page'      => $page,
            'page_size' => $pageSize,
        ];
    }

    public function createRole(array $data, int $actorId): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 64) {
            throw new BusinessException(422, 40001, 'name 必填且不超过 64 字符');
        }
        $description = array_key_exists('description', $data) && $data['description'] !== null
            ? trim((string) $data['description'])
            : '';
        if (mb_strlen($description) > 255) {
            throw new BusinessException(422, 40001, 'description 不超过 255 字符');
        }
        $permissions = $this->validatePermissionCodes($data['permissions'] ?? null, true);
        $dataScope = $this->validateDataScope($data['data_scope'] ?? null, true);
        $status = $this->parseStatus($data['status'] ?? null);
        $categoryIds = [];
        if ($dataScope === 'category') {
            if (!array_key_exists('category_ids', $data)) {
                InputValidator::failField('category_ids', 'data_scope=category 时 category_ids 必填');
            }
            $categoryIds = InputValidator::intList('category_ids', $data['category_ids']);
            if ($categoryIds === []) {
                InputValidator::failField('category_ids', 'data_scope=category 时至少选择 1 个分类');
            }
            $this->validateCategoryIdsExist($categoryIds);
        }

        if (Db::table('role')->where('name', $name)->find() !== null) {
            throw new BusinessException(409, 40901, '角色名已存在');
        }
        $permCodeToId = $this->permissionCodeToIdMap($permissions);
        $now = date('Y-m-d H:i:s');

        Db::startTrans();
        try {
            $roleId = (int) Db::table('role')->insertGetId([
                'name'        => $name,
                'description' => $description,
                'data_scope'  => $dataScope,
                'is_builtin'  => 0,
                'status'      => $status,
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            if ($roleId <= 0) {
                throw new \RuntimeException('create role failed');
            }
            foreach ($permissions as $code) {
                Db::table('role_permission')->insert([
                    'role_id'       => $roleId,
                    'permission_id' => $permCodeToId[$code],
                    'created_at'    => $now,
                ]);
            }
            foreach ($categoryIds as $categoryId) {
                Db::table('role_category')->insert([
                    'role_id'     => $roleId,
                    'category_id' => $categoryId,
                    'created_at'  => $now,
                ]);
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '角色名已存在');
            }
            throw $e;
        }

        $role = $this->getRoleById($roleId);
        (new AuditService())->write($actorId, 'role.create', 'role', (string) $roleId, null, [
            'role_id'     => $roleId,
            'name'        => $name,
            'description' => $description,
            'data_scope'  => $dataScope,
            'status'      => $this->statusLabel($status),
            'permissions' => $role['permissions'],
            'category_ids' => $role['category_ids'],
        ]);

        return $role;
    }

    public function updateRole(int $roleId, array $data, int $actorId): array
    {
        $role = Db::table('role')->where('role_id', $roleId)->find();
        if ($role === null) {
            throw new BusinessException(404, 40401, '角色不存在');
        }
        $before = $this->getRoleById($roleId);

        $roleUpdates = [];
        if (array_key_exists('name', $data)) {
            $name = trim((string) ($data['name'] ?? ''));
            if ($name === '' || mb_strlen($name) > 64) {
                throw new BusinessException(422, 40001, 'name 必填且不超过 64 字符');
            }
            $dup = Db::table('role')->where('name', $name)->where('role_id', '<>', $roleId)->find();
            if ($dup !== null) {
                throw new BusinessException(409, 40901, '角色名已存在');
            }
            $roleUpdates['name'] = $name;
        }
        if (array_key_exists('description', $data)) {
            $description = $data['description'] === null ? '' : trim((string) $data['description']);
            if (mb_strlen($description) > 255) {
                throw new BusinessException(422, 40001, 'description 不超过 255 字符');
            }
            $roleUpdates['description'] = $description;
        }
        if (array_key_exists('data_scope', $data)) {
            $roleUpdates['data_scope'] = $this->validateDataScope($data['data_scope'], true);
        }
        if (array_key_exists('status', $data)) {
            $roleUpdates['status'] = $this->parseStatus($data['status']);
        }

        $permissions = null;
        if (array_key_exists('permissions', $data)) {
            $permissions = $this->validatePermissionCodes($data['permissions'], false);
        }

        $effectiveScope = $roleUpdates['data_scope'] ?? (string) $role['data_scope'];
        $categoryIds = null;
        if (array_key_exists('category_ids', $data)) {
            $categoryIds = InputValidator::intList('category_ids', $data['category_ids']);
        }
        if ($effectiveScope === 'category') {
            if ($categoryIds === null) {
                if (array_key_exists('data_scope', $data) && (string) $role['data_scope'] !== 'category') {
                    InputValidator::failField('category_ids', 'data_scope=category 时 category_ids 必填');
                }
            } elseif ($categoryIds === []) {
                InputValidator::failField('category_ids', 'data_scope=category 时至少选择 1 个分类');
            } else {
                $this->validateCategoryIdsExist($categoryIds);
            }
        } elseif ($categoryIds !== null || array_key_exists('data_scope', $data)) {
            $categoryIds = [];
        }

        if ($roleUpdates === [] && $permissions === null && $categoryIds === null) {
            throw new BusinessException(422, 40001, '没有可更新字段');
        }

        $now = date('Y-m-d H:i:s');
        if ($roleUpdates !== []) {
            $roleUpdates['updated_at'] = $now;
        }

        Db::startTrans();
        try {
            if ($roleUpdates !== []) {
                Db::table('role')->where('role_id', $roleId)->update($roleUpdates);
            }
            if ($permissions !== null) {
                $permCodeToId = $this->permissionCodeToIdMap($permissions);
                Db::table('role_permission')->where('role_id', $roleId)->delete();
                foreach ($permissions as $code) {
                    Db::table('role_permission')->insert([
                        'role_id'       => $roleId,
                        'permission_id' => $permCodeToId[$code],
                        'created_at'    => $now,
                    ]);
                }
            }
            if ($categoryIds !== null) {
                Db::table('role_category')->where('role_id', $roleId)->delete();
                foreach ($categoryIds as $categoryId) {
                    Db::table('role_category')->insert([
                        'role_id'     => $roleId,
                        'category_id' => $categoryId,
                        'created_at'  => $now,
                    ]);
                }
            }
            Db::commit();
        } catch (\Throwable $e) {
            Db::rollback();
            if ($this->isDuplicateKey($e)) {
                throw new BusinessException(409, 40901, '角色名已存在');
            }
            throw $e;
        }

        $after = $this->getRoleById($roleId);
        (new AuditService())->write($actorId, 'role.update', 'role', (string) $roleId, $before, $after);

        return $after;
    }

    private function getAdminById(int $adminId): array
    {
        $row = Db::table('admin_user')->where('admin_id', $adminId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '管理员不存在');
        }
        $rows = $this->buildAdminRows([$row]);

        return $rows[0];
    }

    private function getRoleById(int $roleId): array
    {
        $row = Db::table('role')->where('role_id', $roleId)->find();
        if ($row === null) {
            throw new BusinessException(404, 40401, '角色不存在');
        }
        $rows = $this->buildRoleRows([$row]);

        return $rows[0];
    }

    private function buildAdminRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_map(fn ($r) => (int) $r['admin_id'], $rows);
        $profiles = [];
        foreach (Db::table('admin_profile')->whereIn('admin_id', $ids)->select()->toArray() as $p) {
            $profiles[(int) $p['admin_id']] = $p;
        }
        $roleMap = [];
        $userRoles = Db::table('user_role')
            ->whereIn('admin_id', $ids)
            ->order('role_id', 'asc')
            ->select()
            ->toArray();
        foreach ($userRoles as $ur) {
            $roleMap[(int) $ur['admin_id']][] = (int) $ur['role_id'];
        }

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['admin_id'];
            $profile = $profiles[$id] ?? null;
            $displayName = $profile !== null ? (string) ($profile['display_name'] ?? '') : '';
            $lastLoginRaw = $profile !== null && isset($profile['last_login_at']) && $profile['last_login_at'] !== null
                ? (string) $profile['last_login_at']
                : null;
            $out[] = [
                'admin_id'      => $id,
                'username'      => (string) $row['username'],
                'display_name'  => $displayName !== '' ? $displayName : null,
                'status'        => $this->statusLabel((int) $row['status']),
                'role_ids'      => $roleMap[$id] ?? [],
                'last_login_at' => TimeFormat::rfc3339($lastLoginRaw),
                'created_at'    => TimeFormat::rfc3339((string) $row['created_at']),
                'updated_at'    => TimeFormat::rfc3339((string) $row['updated_at']),
            ];
        }

        return $out;
    }

    private function buildRoleRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $roleIds = array_map(fn ($r) => (int) $r['role_id'], $rows);
        $rolePermRows = Db::table('role_permission')->whereIn('role_id', $roleIds)->select()->toArray();
        $permissionIds = array_values(array_unique(array_map(fn ($r) => (int) $r['permission_id'], $rolePermRows)));
        $codeMap = [];
        if ($permissionIds !== []) {
            $permissions = Db::table('permission')
                ->whereIn('permission_id', $permissionIds)
                ->select()
                ->toArray();
            foreach ($permissions as $permission) {
                $codeMap[(int) $permission['permission_id']] = (string) $permission['perm_code'];
            }
        }
        $codesByRole = [];
        foreach ($rolePermRows as $row) {
            $rid = (int) $row['role_id'];
            $pid = (int) $row['permission_id'];
            if (isset($codeMap[$pid])) {
                $codesByRole[$rid][] = $codeMap[$pid];
            }
        }
        foreach ($codesByRole as &$codes) {
            $codes = array_values(array_unique($codes));
            sort($codes);
        }
        unset($codes);

        $categoryRows = Db::table('role_category')
            ->whereIn('role_id', $roleIds)
            ->order('category_id', 'asc')
            ->select()
            ->toArray();
        $categoriesByRole = [];
        foreach ($categoryRows as $row) {
            $categoriesByRole[(int) $row['role_id']][] = (int) $row['category_id'];
        }
        foreach ($categoriesByRole as &$catIds) {
            $catIds = array_values(array_unique($catIds));
            sort($catIds);
        }
        unset($catIds);

        $out = [];
        foreach ($rows as $row) {
            $rid = (int) $row['role_id'];
            $scope = (string) $row['data_scope'];
            $out[] = [
                'role_id'      => $rid,
                'name'         => (string) $row['name'],
                'description'  => (string) ($row['description'] ?? ''),
                'permissions'  => $codesByRole[$rid] ?? [],
                'data_scope'   => $scope,
                'status'       => $this->statusLabel((int) $row['status']),
                'category_ids' => $scope === 'category' ? ($categoriesByRole[$rid] ?? []) : [],
                'is_builtin'   => (int) ($row['is_builtin'] ?? 0) === 1,
                'created_at'   => TimeFormat::rfc3339((string) $row['created_at']),
                'updated_at'   => TimeFormat::rfc3339((string) $row['updated_at']),
            ];
        }

        return $out;
    }

    private function validateCategoryIdsExist(array $categoryIds): void
    {
        if ($categoryIds === []) {
            return;
        }
        $found = Db::table('resource_category')->whereIn('category_id', $categoryIds)->column('category_id');
        if (count(array_map('intval', $found)) !== count($categoryIds)) {
            InputValidator::failField('category_ids', 'category_ids 含不存在的分类', 40002);
        }
    }

    private function adminSnapshot(int $adminId): array
    {
        $row = Db::table('admin_user')->where('admin_id', $adminId)->find();
        if ($row === null) {
            return [];
        }
        $profile = Db::table('admin_profile')->where('admin_id', $adminId)->find();
        $roleIds = array_map(
            'intval',
            Db::table('user_role')->where('admin_id', $adminId)->order('role_id', 'asc')->column('role_id')
        );
        $displayName = $profile !== null ? (string) ($profile['display_name'] ?? '') : '';

        return [
            'admin_id'     => (int) $row['admin_id'],
            'username'     => (string) $row['username'],
            'display_name' => $displayName !== '' ? $displayName : null,
            'status'       => $this->statusLabel((int) $row['status']),
            'role_ids'     => $roleIds,
        ];
    }

    private function validateRoleIds(mixed $raw, bool $required): array
    {
        if ($raw === null) {
            if ($required) {
                throw new BusinessException(422, 40001, 'role_ids 必填');
            }

            return [];
        }
        if (!is_array($raw)) {
            throw new BusinessException(422, 40001, 'role_ids 必须为数组');
        }
        $ids = [];
        foreach ($raw as $value) {
            if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
                throw new BusinessException(422, 40001, 'role_ids 元素必须为整数');
            }
            $ids[] = (int) $value;
        }
        $ids = array_values(array_unique($ids));
        if ($required && $ids === []) {
            throw new BusinessException(422, 40001, 'role_ids 不能为空');
        }
        if ($ids !== []) {
            $found = Db::table('role')->whereIn('role_id', $ids)->column('role_id');
            if (count(array_map('intval', $found)) !== count($ids)) {
                throw new BusinessException(422, 40002, 'role_ids 含不存在的角色');
            }
        }

        return $ids;
    }

    private function validatePermissionCodes(mixed $raw, bool $required): array
    {
        if ($raw === null) {
            if ($required) {
                throw new BusinessException(422, 40001, 'permissions 必填');
            }

            return [];
        }
        if (!is_array($raw)) {
            throw new BusinessException(422, 40001, 'permissions 必须为数组');
        }
        $codes = [];
        foreach ($raw as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new BusinessException(422, 40002, 'permissions 含非法权限码');
            }
            $codes[] = trim($value);
        }
        $codes = array_values(array_unique($codes));
        if ($required && $codes === []) {
            throw new BusinessException(422, 40001, 'permissions 不能为空');
        }
        if ($codes !== []) {
            $found = array_map('strval', Db::table('permission')->whereIn('perm_code', $codes)->column('perm_code'));
            if (count($found) !== count($codes)) {
                throw new BusinessException(422, 40002, 'permissions 含不存在的权限码');
            }
        }

        return $codes;
    }

    private function permissionCodeToIdMap(array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $map = [];
        $rows = Db::table('permission')
            ->whereIn('perm_code', $codes)
            ->field('permission_id,perm_code')
            ->select()
            ->toArray();
        foreach ($rows as $row) {
            $map[(string) $row['perm_code']] = (int) $row['permission_id'];
        }

        return $map;
    }

    private function validateDataScope(mixed $value, bool $required): string
    {
        if ($value === null || $value === '') {
            if ($required) {
                throw new BusinessException(422, 40001, 'data_scope 必填');
            }

            return 'self';
        }
        if (!is_string($value) || !in_array($value, ['self', 'category', 'all'], true)) {
            throw new BusinessException(422, 40002, 'data_scope 枚举非法');
        }

        return $value;
    }

    private function parseStatus(mixed $value): int
    {
        if ($value === null) {
            return 1;
        }
        $normalized = is_string($value) ? strtolower(trim($value)) : $value;
        if ($normalized === 1 || $normalized === '1' || $normalized === 'active') {
            return 1;
        }
        if ($normalized === 0 || $normalized === '0' || $normalized === 'disabled') {
            return 0;
        }

        throw new BusinessException(422, 40002, 'status 枚举非法');
    }

    private function statusLabel(int $status): string
    {
        return $status === 1 ? 'active' : 'disabled';
    }

    private function isDuplicateKey(\Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'Duplicate entry')
            || str_contains($message, '1062')
            || str_contains($message, 'UNIQUE constraint');
    }
}
