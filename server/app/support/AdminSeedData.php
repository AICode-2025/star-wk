<?php
declare(strict_types=1);

namespace app\support;

/**
 * 管理端 RBAC 种子定义（共 42 个权限码与内置角色；取消内容审核，角色收敛为超管/运营，
 * 移除 resource.review 权限码；新增 article.view/edit/publish；新增 compliance.view/manage/override；
 * 新增 topic.view/edit/publish；新增内容中台 content.* 10 个权限码，对应 contracts/admin.yaml 2.2.0）。
 */
final class AdminSeedData
{
    public const ROLE_SUPER = '超管';
    public const ROLE_OPERATOR = '运营';

    /**
     * @return array<int, array{perm_code: string, name: string, module: string, description: string}>
     */
    public static function permissions(): array
    {
        return [
            ['perm_code' => 'resource.view', 'name' => '查看资源', 'module' => 'resource', 'description' => '查看资源、分类与标签（只读）'],
            ['perm_code' => 'resource.edit', 'name' => '创建/编辑资源', 'module' => 'resource', 'description' => '创建、编辑资源'],
            ['perm_code' => 'resource.import', 'name' => '导入资源', 'module' => 'resource', 'description' => '从知识库或外部来源导入资源'],
            ['perm_code' => 'resource.publish', 'name' => '发布/上下架', 'module' => 'resource', 'description' => '发布、下架资源'],
            ['perm_code' => 'resource.price', 'name' => '改价/批量改价', 'module' => 'resource', 'description' => '修改资源价格与付费策略（敏感操作）'],
            ['perm_code' => 'resource.takedown', 'name' => '侵权下架', 'module' => 'resource', 'description' => '处理侵权投诉并下架资源（敏感操作）'],
            ['perm_code' => 'license.manage', 'name' => '授权管理', 'module' => 'resource', 'description' => '维护资源授权信息'],
            ['perm_code' => 'channel.visibility', 'name' => '通道可见性', 'module' => 'resource', 'description' => '配置资源在各端的可见性'],
            ['perm_code' => 'order.view', 'name' => '查看订单', 'module' => 'order', 'description' => '查看订单'],
            ['perm_code' => 'refund.approve', 'name' => '退款审批', 'module' => 'order', 'description' => '退款处理（敏感操作）'],
            ['perm_code' => 'withdraw.approve', 'name' => '提现审批', 'module' => 'finance', 'description' => '提现审批（敏感操作）'],
            ['perm_code' => 'integration.manage', 'name' => '集成管理', 'module' => 'integration', 'description' => '第三方集成配置'],
            ['perm_code' => 'setting.payment', 'name' => '支付配置', 'module' => 'setting', 'description' => '支付配置读取与编辑（仅超管）'],
            ['perm_code' => 'admin.manage', 'name' => '管理员管理', 'module' => 'admin', 'description' => '管理员账号管理（仅超管）'],
            ['perm_code' => 'role.manage', 'name' => '角色权限管理', 'module' => 'admin', 'description' => '角色与权限配置（仅超管）'],
            ['perm_code' => 'audit.view', 'name' => '审计日志查看', 'module' => 'audit', 'description' => '只读查询审计日志'],
            ['perm_code' => 'entitlement.manage', 'name' => '权益管理', 'module' => 'entitlement', 'description' => '权益查询、授予与撤销（仅超管）'],
            ['perm_code' => 'membership_plan.manage', 'name' => '会员计划管理', 'module' => 'membership', 'description' => '会员计划 CRUD、改价与上下架（敏感操作）'],
            ['perm_code' => 'order.manage', 'name' => '订单管理', 'module' => 'order', 'description' => '关闭未支付订单（敏感操作）'],
            ['perm_code' => 'setting.manage', 'name' => '会员设置管理', 'module' => 'setting', 'description' => '会员折扣、每月免费额度与开关读写（默认仅超管）'],
            ['perm_code' => 'reconcile.manage', 'name' => '对账差异管理', 'module' => 'reconcile', 'description' => '每日对账差异查询与处理标记'],
            ['perm_code' => 'link.manage', 'name' => '外链管理', 'module' => 'link', 'description' => '外链巡检、域名白名单与签名跳转管理'],
            ['perm_code' => 'report.view', 'name' => '报表查看', 'module' => 'report', 'description' => '报表概览、趋势与导出（契约 0.4.0-stage2 续段）'],
            ['perm_code' => 'article.view', 'name' => '查看资讯/周报', 'module' => 'article', 'description' => '查看资讯文章与周报（只读）'],
            ['perm_code' => 'article.edit', 'name' => '创建/编辑资讯', 'module' => 'article', 'description' => '创建、编辑、预览资讯文章与周报'],
            ['perm_code' => 'article.publish', 'name' => '发布/下线资讯', 'module' => 'article', 'description' => '发布、下线资讯文章与周报'],
            ['perm_code' => 'compliance.view', 'name' => '查看合规', 'module' => 'compliance', 'description' => '查看合规规则、扫描记录与内容合规状态（默认仅超管）'],
            ['perm_code' => 'compliance.manage', 'name' => '合规规则与扫描管理', 'module' => 'compliance', 'description' => '合规规则 CRUD、手动扫描与重扫任务（默认仅超管）'],
            ['perm_code' => 'compliance.override', 'name' => '合规灰区放行', 'module' => 'compliance', 'description' => '对 warn 内容带理由放行并写审计（默认仅超管）'],
            ['perm_code' => 'topic.view', 'name' => '查看专题合集', 'module' => 'topic', 'description' => '查看专题/合集与关联内容（只读）'],
            ['perm_code' => 'topic.edit', 'name' => '创建/编辑专题合集', 'module' => 'topic', 'description' => '创建、编辑专题/合集与关联内容'],
            ['perm_code' => 'topic.publish', 'name' => '发布/下线专题合集', 'module' => 'topic', 'description' => '发布、下线专题/合集（敏感操作）'],
            ['perm_code' => 'content.documents.view', 'name' => '查看内容文档', 'module' => 'content', 'description' => '查看内容中台文档列表与详情（只读）'],
            ['perm_code' => 'content.documents.manage', 'name' => '归档内容文档', 'module' => 'content', 'description' => '归档删除内容文档（敏感操作）'],
            ['perm_code' => 'content.documents.import', 'name' => '导入内容文档', 'module' => 'content', 'description' => '得到大脑导入与本地上传 PDF/Word'],
            ['perm_code' => 'content.slices.view', 'name' => '检索内容切片', 'module' => 'content', 'description' => '关键词检索内容切片（只读）'],
            ['perm_code' => 'content.slices.manage', 'name' => '切块与转草稿', 'module' => 'content', 'description' => '手动触发切块、切片转资讯草稿'],
            ['perm_code' => 'content.generations.view', 'name' => '查看生成任务', 'module' => 'content', 'description' => '查看 AI 生成任务列表与详情（只读）'],
            ['perm_code' => 'content.generations.manage', 'name' => '发起/重试生成任务', 'module' => 'content', 'description' => '创建与重试 AI 生成任务'],
            ['perm_code' => 'content.generations.audit', 'name' => '审核生成内容', 'module' => 'content', 'description' => '人工审核 AI 生成内容（通过/拒绝/撤回，敏感操作）'],
            ['perm_code' => 'content.distributions.view', 'name' => '查看渠道分发', 'module' => 'content', 'description' => '查看分发记录与飞书配置占位（只读）'],
            ['perm_code' => 'content.distributions.manage', 'name' => '执行渠道分发/撤回', 'module' => 'content', 'description' => '触发渠道分发与撤回（敏感操作）'],
        ];
    }

    /**
     * @return string[]
     */
    public static function permissionCodes(): array
    {
        return array_column(self::permissions(), 'perm_code');
    }

    /**
     * @return array<int, array{name: string, description: string, data_scope: string, permissions: string[]}>
     */
    public static function roles(): array
    {
        return [
            [
                'name'        => self::ROLE_SUPER,
                'description' => '内置超管角色，拥有全部权限，数据范围全部',
                'data_scope'  => 'all',
                'permissions' => self::permissionCodes(),
            ],
            [
                'name'        => self::ROLE_OPERATOR,
                'description' => '运营（D-022 合并原内容编辑/审核员）：录入/编辑/导入/发布/下架资源，通道可见性，只读审计，资讯/周报编辑与发布，专题合集编辑与发布；数据范围全部',
                'data_scope'  => 'all',
                'permissions' => [
                    'resource.view',
                    'resource.edit',
                    'resource.import',
                    'resource.publish',
                    'channel.visibility',
                    'audit.view',
                    'license.manage',
                    'article.view',
                    'article.edit',
                    'article.publish',
                    'topic.view',
                    'topic.edit',
                    'topic.publish',
                    'content.documents.view',
                    'content.documents.manage',
                    'content.documents.import',
                    'content.slices.view',
                    'content.slices.manage',
                    'content.generations.view',
                    'content.generations.manage',
                    'content.generations.audit',
                    'content.distributions.view',
                    'content.distributions.manage',
                ],
            ],
        ];
    }
}
