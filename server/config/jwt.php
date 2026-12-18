<?php
declare(strict_types=1);

return [
    'secret' => env('JWT_SECRET', ''),
    'ttl'    => (int) env('JWT_TTL', 2592000),
    'alg'    => env('JWT_ALG', 'HS256'),
    'issuer' => env('JWT_ISSUER', 'xcwk'),
];
