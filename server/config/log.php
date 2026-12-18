<?php
declare(strict_types=1);

$levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
$threshold = strtolower((string) env('LOG_LEVEL', 'info'));
$index = array_search($threshold, $levels, true);
$allow = $index === false ? $levels : array_slice($levels, $index);

return [
    'default'  => env('LOG_CHANNEL', 'file'),
    'level'    => $allow,
    'channels' => [
        'file' => [
            'type'        => 'File',
            'path'        => root_path('runtime/log/'),
            'json'        => true,
            'apart_level' => [],
        ],
    ],
];
