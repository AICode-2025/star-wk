<?php
declare(strict_types=1);

return [
    'default'     => 'mysql',
    'connections' => [
        'mysql' => [
            'type'             => 'mysql',
            'hostname'         => env('DB_HOST', '127.0.0.1'),
            'database'         => env('DB_NAME', 'bxb_v2'),
            'username'         => env('DB_USER', 'root'),
            'password'         => env('DB_PASS', ''),
            'hostport'         => env('DB_PORT', '3306'),
            'charset'          => 'utf8mb4',
            // 连接时区与 app.php default_timezone 对齐，避免 NOW()/CURRENT_TIMESTAMP 与 PHP date() 差 8 小时
            'timezone'         => '+08:00',
            'prefix'           => env('DB_PREFIX', ''),
            'deploy'           => 0,
            'rw_separate'      => false,
            'fields_strict'    => true,
            'break_reconnect'  => true,
            'params'           => [
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::ATTR_STRINGIFY_FETCHES  => false,
            ],
        ],
    ],
];
