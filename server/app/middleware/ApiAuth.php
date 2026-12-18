<?php
declare(strict_types=1);

namespace app\middleware;

use app\support\UserContext;
use Closure;
use think\Request;
use think\Response;

class ApiAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        UserContext::ensure($request);

        return $next($request);
    }
}
