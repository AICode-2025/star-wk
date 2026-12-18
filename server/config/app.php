<?php
declare(strict_types=1);

return [
    'app_host'           => env('APP_URL', ''),
    'app_debug'          => (bool) env('APP_DEBUG', false),
    'show_error_msg'     => (bool) env('APP_DEBUG', false),
    'default_timezone'   => 'Asia/Shanghai',
    'cors_allow_origin'  => env('CORS_ALLOW_ORIGIN', '*'),
];
