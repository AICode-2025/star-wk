<?php
declare(strict_types=1);

namespace app\middleware;

use app\exception\BusinessException;
use app\support\AdminContext;
use Closure;
use think\Request;
use think\Response;

class AdminCsrf
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        if (!in_array(strtoupper($request->method()), self::SAFE_METHODS, true)) {
            $context = AdminContext::ensure($request);
            $expected = (string) ($context['csrf_token'] ?? '');
            $headerName = (string) config('admin.csrf_header', 'X-CSRF-Token');
            $provided = (string) ($request->header($headerName, '') ?? '');
            if ($expected === '' || $provided === '' || !hash_equals($expected, $provided)) {
                throw new BusinessException(403, 40303, 'CSRF 校验失败');
            }
        }

        return $next($request);
    }
}
