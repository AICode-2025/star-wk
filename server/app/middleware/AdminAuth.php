<?php
declare(strict_types=1);

namespace app\middleware;

use app\support\AdminContext;
use Closure;
use think\Request;
use think\Response;

class AdminAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        AdminContext::ensure($request);

        return $next($request);
    }
}
