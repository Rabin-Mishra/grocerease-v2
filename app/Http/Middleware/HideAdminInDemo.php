<?php

namespace App\Http\Middleware;

use App\Support\DemoMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * In demo mode the admin area does not exist. This runs before routing, so every
 * path and method below /admin gets the same 404.
 */
class HideAdminInDemo
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if(DemoMode::enabled() && $request->is('admin', 'admin/*'), 404);

        return $next($request);
    }
}
