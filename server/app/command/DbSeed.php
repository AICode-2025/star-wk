<?php
declare(strict_types=1);

namespace app\command;

use app\support\AdminSeedData;
use app\support\ResourceSeedData;
use think\console\Command;
use think\console\Input;
use think\console\Output;
use think\facade\Db;

class DbSeed extends Command
{
    protected function configure()
    {
        $this->setName('db:seed')
            ->setDescription('写入可重复执行的种子数据（setting + 超管账号 + RBAC 权限/角色 + 分类/标签）');
    }

    protected function execute(Input $input, Output $output)
    {
        $requiredTables = [
            'setting', 'admin_user', 'role', 'permission', 'role_permission', 'user_role', 'admin_profile',
            'resource_category', 'resource_tag',
        ];
        foreach ($requiredTables as $table) {
            $exists = Db::query(
                'SELECT COUNT(*) AS c FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
                [$table]
            );
            if ((int) ($exists[0]['c'] ?? 0) === 0) {
                $output->writeln("[fail] 缺少数据表 {$table}，请先执行 php think db:migrate");
                return 1;
            }
        }
        $now = date('Y-m-d H:i:s');

        // 1. 会员设置（多键聚合）：折扣默认 80、每月免费额度默认 0、免费额度开关默认关（逐键只补缺，不覆盖已有值）
        $membershipDefaultSettings = [
            'membership_discount_percent'    => ['value' => '80', 'type' => 'int'],
            'membership_monthly_free_quota'  => ['value' => '0', 'type' => 'int'],
            'membership_free_quota_enabled'  => ['value' => 'false', 'type' => 'bool'],
        ];
        foreach ($membershipDefaultSettings as $settingKey => $settingDefault) {
            $exists = Db::table('setting')->where('key', $settingKey)->find();
            if ($exists) {
                $output->writeln("[skip] setting {$settingKey} 已存在，保持现值（不覆盖）");
                continue;
            }
            Db::execute(
                "INSERT IGNORE INTO `setting` (`key`, `value`, `type`, `version`) VALUES (?, ?, ?, 1)",
                [$settingKey, $settingDefault['value'], $settingDefault['type']]
            );
            $output->writeln("[apply] setting {$settingKey}={$settingDefault['value']} (type={$settingDefault['type']})");
        }

        // 1b. 外链域名白名单：seed 按运营配置写入 setting.key=link_domain_whitelist（JSON 数组，未配置写 [] fail-closed）
        $whitelistSetting = Db::table('setting')->where('key', 'link_domain_whitelist')->find();
        if ($whitelistSetting) {
            $output->writeln('[skip] setting link_domain_whitelist 已存在，保持现值（不覆盖）');
        } else {
            $rawDomains = (string) env('LINK_DOMAIN_WHITELIST', '');
            $domains = array_values(array_filter(
                array_map(static fn (string $item): string => trim($item), explode(',', $rawDomains)),
                static fn (string $item): bool => $item !== ''
            ));
            $domains = array_values(array_unique($domains));
            $encoded = (string) json_encode($domains, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            Db::execute(
                "INSERT IGNORE INTO `setting` (`key`, `value`, `type`, `version`) VALUES ('link_domain_whitelist', ?, 'json', 1)",
                [$encoded]
            );
            $output->writeln('[apply] setting link_domain_whitelist=' . $encoded . ' (type=json)');
        }

        // 1c. 导入队列积压阈值（草案默认 500；只补缺不覆盖）
        $backlogSetting = Db::table('setting')->where('key', 'import_backlog_threshold')->find();
        if ($backlogSetting) {
            $output->writeln('[skip] setting import_backlog_threshold 已存在，保持现值（不覆盖）');
        } else {
            Db::execute(
                "INSERT IGNORE INTO `setting` (`key`, `value`, `type`, `version`) VALUES ('import_backlog_threshold', '500', 'int', 1)"
            );
            $output->writeln('[apply] setting import_backlog_threshold=500 (type=int)');
        }

        // 1d. 财务默认配置（只补缺不覆盖；比例/下限/手续费待契约与业务拍板，见待决事项）
        $financeDefaults = [
            ['key' => 'withdraw_min_cents', 'value' => '300', 'type' => 'int'],
            ['key' => 'withdraw_fee_bps', 'value' => '500', 'type' => 'int'],
            ['key' => 'profit_share_config', 'value' => '{"creator_rate_bps":7000,"platform_rate_bps":3000}', 'type' => 'json'],
        ];
        foreach ($financeDefaults as $def) {
            $existingFinance = Db::table('setting')->where('key', $def['key'])->find();
            if ($existingFinance) {
                $output->writeln("[skip] setting {$def['key']} 已存在，保持现值（不覆盖）");
                continue;
            }
            Db::execute(
                "INSERT IGNORE INTO `setting` (`key`, `value`, `type`, `version`) VALUES (?, ?, ?, 1)",
                [$def['key'], $def['value'], $def['type']]
            );
            $output->writeln("[apply] setting {$def['key']}={$def['value']} (type={$def['type']})");
        }

        // 1e. 会员计划占位（先做月/年两档；价格由运营后台配置，不写死）
        if ((int) Db::table('vip_plan')->count() === 0) {
            $placeholderPlans = [
                ['name' => '月度会员', 'duration_value' => 1, 'duration_unit' => 'month', 'duration_days' => 30],
                ['name' => '年度会员', 'duration_value' => 1, 'duration_unit' => 'year', 'duration_days' => 365],
            ];
            foreach ($placeholderPlans as $plan) {
                Db::table('vip_plan')->insert([
                    'name'           => $plan['name'],
                    'level'          => '',
                    'price'          => '0.00',
                    'duration_days'  => $plan['duration_days'],
                    'duration_value' => $plan['duration_value'],
                    'duration_unit'  => $plan['duration_unit'],
                    'is_lifetime'    => 0,
                    'benefits'       => null,
                    'is_on_sale'     => 0,
                    'created_at'     => $now,
                    'updated_at'     => $now,
                ]);
                $output->writeln("[apply] vip_plan {$plan['name']} 占位（price=0.00, is_on_sale=0，待运营配置）");
            }
        } else {
            $output->writeln('[skip] vip_plan 已有数据，保持现值（不覆盖）');
        }

        // 2. 超管账号占位：密码来自 SEED_ADMIN_PASSWORD 或首次随机生成并仅打印一次
        $username = trim((string) env('SEED_ADMIN_USERNAME', 'admin'));
        if ($username === '') {
            $username = 'admin';
        }

        $admin = Db::table('admin_user')->where('username', $username)->find();
        if ($admin) {
            $output->writeln("[skip] admin_user username={$username} 已存在（不重置密码）");
        } else {
            $envPassword = (string) env('SEED_ADMIN_PASSWORD', '');
            $fromEnv = trim($envPassword) !== '';
            $password = $fromEnv
                ? $envPassword
                : rtrim(strtr(base64_encode(random_bytes(18)), '+/', '-_'), '=');
            $hash = password_hash($password, PASSWORD_DEFAULT);
            Db::execute(
                'INSERT INTO `admin_user` (`username`, `password_hash`, `status`) VALUES (?, ?, 1)',
                [$username, $hash]
            );
            $output->writeln("[apply] admin_user username={$username}");
            if ($fromEnv) {
                $output->writeln('初始密码来自环境变量 SEED_ADMIN_PASSWORD（不打印）');
            } else {
                $output->writeln("初始密码（仅本次显示一次，请妥善保存）: {$password}");
            }
        }

        // 3. 权限码种子：只补缺不覆盖
        $permissionIdMap = [];
        foreach (AdminSeedData::permissions() as $perm) {
            $existing = Db::table('permission')->where('perm_code', $perm['perm_code'])->find();
            if ($existing !== null) {
                $permissionIdMap[$perm['perm_code']] = (int) $existing['permission_id'];
                $output->writeln("[skip] permission {$perm['perm_code']} 已存在");
                continue;
            }
            $id = (int) Db::table('permission')->insertGetId([
                'perm_code'   => $perm['perm_code'],
                'name'        => $perm['name'],
                'module'      => $perm['module'],
                'description' => $perm['description'],
                'created_at'  => $now,
                'updated_at'  => $now,
            ]);
            $permissionIdMap[$perm['perm_code']] = $id;
            $output->writeln("[apply] permission {$perm['perm_code']}");
        }

        // 4. 内置角色（超管/运营，合并原内容编辑/审核员）：已存在则跳过，不覆盖手工调整
        $roleIdMap = [];
        foreach (AdminSeedData::roles() as $roleDef) {
            $existing = Db::table('role')->where('name', $roleDef['name'])->find();
            if ($existing !== null) {
                $roleIdMap[$roleDef['name']] = (int) $existing['role_id'];
                $output->writeln("[skip] role {$roleDef['name']} 已存在（不覆盖权限配置）");
                continue;
            }
            Db::startTrans();
            try {
                $roleId = (int) Db::table('role')->insertGetId([
                    'name'        => $roleDef['name'],
                    'description' => $roleDef['description'],
                    'data_scope'  => $roleDef['data_scope'],
                    'is_builtin'  => 1,
                    'status'      => 1,
                    'created_at'  => $now,
                    'updated_at'  => $now,
                ]);
                foreach ($roleDef['permissions'] as $code) {
                    $permissionId = $permissionIdMap[$code] ?? 0;
                    if ($permissionId <= 0) {
                        continue;
                    }
                    Db::table('role_permission')->insert([
                        'role_id'       => $roleId,
                        'permission_id' => $permissionId,
                        'created_at'    => $now,
                    ]);
                }
                Db::commit();
            } catch (\Throwable $e) {
                Db::rollback();
                $output->writeln("[fail] role {$roleDef['name']}: {$e->getMessage()}");
                return 1;
            }
            $roleIdMap[$roleDef['name']] = $roleId;
            $output->writeln("[apply] role {$roleDef['name']} (permissions=" . count($roleDef['permissions']) . ')');
        }

        // 4b. 内置角色默认权限只补缺（新增权限码后回填；不移除人工追加的权限）
        foreach (AdminSeedData::roles() as $roleDef) {
            $roleId = $roleIdMap[$roleDef['name']] ?? 0;
            if ($roleId <= 0) {
                continue;
            }
            $roleRow = Db::table('role')->where('role_id', $roleId)->find();
            if ($roleRow === null || (int) $roleRow['is_builtin'] !== 1) {
                continue;
            }
            $existingPermIds = array_map(
                'intval',
                Db::table('role_permission')->where('role_id', $roleId)->column('permission_id')
            );
            $added = 0;
            foreach ($roleDef['permissions'] as $code) {
                $permissionId = $permissionIdMap[$code] ?? 0;
                if ($permissionId <= 0 || in_array($permissionId, $existingPermIds, true)) {
                    continue;
                }
                Db::table('role_permission')->insert([
                    'role_id'       => $roleId,
                    'permission_id' => $permissionId,
                    'created_at'    => $now,
                ]);
                $existingPermIds[] = $permissionId;
                $added++;
            }
            if ($added > 0) {
                $output->writeln("[apply] role {$roleDef['name']} backfill permissions={$added}");
            }
        }

        // 5. 种子管理员绑定超管角色（仅在无任何角色绑定时绑定，避免覆盖人工调整）
        $adminRow = Db::table('admin_user')->where('username', $username)->find();
        $superRoleId = $roleIdMap[AdminSeedData::ROLE_SUPER] ?? 0;
        if ($adminRow !== null && $superRoleId > 0) {
            $adminId = (int) $adminRow['admin_id'];
            $roleCount = (int) Db::table('user_role')->where('admin_id', $adminId)->count();
            if ($roleCount > 0) {
                $output->writeln("[skip] user_role admin={$username} 已有角色绑定（不覆盖）");
            } else {
                Db::table('user_role')->insert([
                    'admin_id'   => $adminId,
                    'role_id'    => $superRoleId,
                    'created_at' => $now,
                ]);
                $output->writeln("[apply] user_role admin={$username} -> " . AdminSeedData::ROLE_SUPER);
            }

            $profile = Db::table('admin_profile')->where('admin_id', $adminId)->find();
            if ($profile === null) {
                Db::table('admin_profile')->insert([
                    'admin_id'      => $adminId,
                    'display_name'  => '',
                    'last_login_at' => null,
                    'updated_at'    => $now,
                ]);
                $output->writeln("[apply] admin_profile admin={$username}");
            }
        }

        // 6. 分类/标签最小种子：按 slug 只补缺不覆盖
        $categoryIdBySlug = [];
        foreach (ResourceSeedData::categories() as $catDef) {
            $existing = Db::table('resource_category')->where('slug', $catDef['slug'])->find();
            if ($existing !== null) {
                $categoryIdBySlug[$catDef['slug']] = (int) $existing['category_id'];
                $output->writeln("[skip] resource_category slug={$catDef['slug']} 已存在");
                continue;
            }
            $parentId = 0;
            if ($catDef['parent_slug'] !== null) {
                if (isset($categoryIdBySlug[$catDef['parent_slug']])) {
                    $parentId = $categoryIdBySlug[$catDef['parent_slug']];
                } else {
                    $parentSlug = $catDef['parent_slug'];
                    $parentRow = Db::table('resource_category')->where('slug', $parentSlug)->find();
                    $parentId = $parentRow !== null ? (int) $parentRow['category_id'] : 0;
                }
            }
            $newCategoryId = (int) Db::table('resource_category')->insertGetId([
                'parent_id'  => $parentId,
                'name'       => $catDef['name'],
                'slug'       => $catDef['slug'],
                'sort'       => $catDef['sort'],
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $categoryIdBySlug[$catDef['slug']] = $newCategoryId;
            $output->writeln("[apply] resource_category {$catDef['name']} (slug={$catDef['slug']})");
        }

        foreach (ResourceSeedData::tags() as $tagDef) {
            $existing = Db::table('resource_tag')->where('slug', $tagDef['slug'])->find();
            if ($existing !== null) {
                $output->writeln("[skip] resource_tag slug={$tagDef['slug']} 已存在");
                continue;
            }
            Db::table('resource_tag')->insert([
                'name'       => $tagDef['name'],
                'slug'       => $tagDef['slug'],
                'status'     => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $output->writeln("[apply] resource_tag {$tagDef['name']} (slug={$tagDef['slug']})");
        }

        $output->writeln(
            'db:seed 完成：setting=' . Db::table('setting')->count()
            . ', admin_user=' . Db::table('admin_user')->count()
            . ', permission=' . Db::table('permission')->count()
            . ', role=' . Db::table('role')->count()
            . ', role_permission=' . Db::table('role_permission')->count()
            . ', user_role=' . Db::table('user_role')->count()
            . ', resource_category=' . Db::table('resource_category')->count()
            . ', resource_tag=' . Db::table('resource_tag')->count()
        );

        return 0;
    }
}
