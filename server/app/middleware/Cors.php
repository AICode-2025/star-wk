<?php
declare(strict_types=1);

namespace app\middleware;

use Closure;
use think\Request;
use think\Response;

class Cors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = (string) $request->header('origin', '');
        $allowed = $this->resolveAllowedOrigin($origin);

        $corsHeaders = [
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Authorization, Content-Type, X-Request-Id, X-App-Code, X-Client-Platform, X-Client-OS, Idempotency-Key, X-CSRF-Token',
            'Access-Control-Expose-Headers' => 'X-Request-Id, Retry-After, X-RateLimit-Limit, X-RateLimit-Remaining, X-RateLimit-Reset',
            'Access-Control-Max-Age'       => '86400',
            'Vary'                         => 'Origin',
        ];
        if ($allowed !== '') {
            $corsHeaders['Access-Control-Allow-Origin'] = $allowed;
            if ($allowed !== '*') {
                $corsHeaders['Access-Control-Allow-Credentials'] = 'true';
            }
        }

        if ($request->method() === 'OPTIONS') {
            return Response::create('', 'html', 204)->header($corsHeaders);
        }

        $response = $next($request);
        $response->header($corsHeaders);

        return $response;
    }

    private function resolveAllowedOrigin(string $origin): string
    {
        $configured = trim((string) config('app.cors_allow_origin', '*'));
        if ($configured === '' ) {
            return '';
        }
        if ($configured === '*') {
            return '*';
        }
        if ($origin === '') {
            return '';
        }
        $list = array_map('trim', explode(',', $configured));

        return in_array($origin, $list, true) ? $origin : '';
    }
}
