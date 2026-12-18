<?php
declare(strict_types=1);

// 路由配置：开启完全匹配。
// 默认 false 时 ThinkPHP 按定义顺序做前缀匹配，集合路由（如 GET api/resources、GET adminapi/membership-plans）
// 会吞掉其后的详情路由（api/resources/<id>、adminapi/membership-plans/<id>/...）；开启后按完整路径匹配。
return [
    'route_complete_match' => true,
];
