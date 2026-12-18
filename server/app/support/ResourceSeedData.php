<?php
declare(strict_types=1);

namespace app\support;

/**
 * 资源分类/标签最小种子（可重复执行，只补缺不覆盖）。
 */
final class ResourceSeedData
{
    /**
     * @return array<int, array{slug: string, name: string, parent_slug: string|null, sort: int}>
     */
    public static function categories(): array
    {
        return [
            ['slug' => 'info-gap', 'name' => '信息差', 'parent_slug' => null, 'sort' => 10],
            ['slug' => 'project-teardown', 'name' => '项目拆解', 'parent_slug' => null, 'sort' => 20],
            ['slug' => 'source-code', 'name' => '源码资源', 'parent_slug' => null, 'sort' => 30],
            ['slug' => 'source-code-frontend', 'name' => '前端源码', 'parent_slug' => 'source-code', 'sort' => 10],
        ];
    }

    /**
     * @return array<int, array{slug: string, name: string}>
     */
    public static function tags(): array
    {
        return [
            ['slug' => 'ai', 'name' => 'AI'],
            ['slug' => 'side-hustle', 'name' => '副业'],
            ['slug' => 'efficiency', 'name' => '效率工具'],
        ];
    }
}
