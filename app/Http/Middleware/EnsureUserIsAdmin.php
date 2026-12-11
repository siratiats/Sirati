<?php

namespace App\Http\Middleware;

use App\Services\Admin\AdminAllowList;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Fail-closed gate ensuring the authenticated user is on the admin allow-list.
 */
class EnsureUserIsAdmin
{
    public function __construct(private readonly AdminAllowList $allowList)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->allowList->allows($request->user()?->email)) {
            throw new AccessDeniedHttpException('This account is not allowed to access the admin panel.');
        }

        return $next($request);
    }
}
