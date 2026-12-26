<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * AdminMiddleware ensures only users with is_admin=true can access admin routes.
 *
 * This replaces the old system where admin pages had ZERO access guards —
 * anyone who found the URL could insert or delete products without logging in.
 */
class AdminMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! auth()->check()) {
            return redirect('/login')->with('error', 'Please log in to continue.');
        }

        if (! auth()->user()->isAdmin()) {
            abort(403, 'Access denied.');
        }

        return $next($request);
    }
}
