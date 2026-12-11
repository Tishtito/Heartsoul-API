<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Users signed in with a temporary password may only see who they are, sign out,
 * or change their password until they have chosen their own.
 */
class EnsurePasswordChanged
{
    private const ALLOWED = ['api/auth/me', 'api/auth/logout', 'api/auth/change-password'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->must_change_password && ! $request->is(...self::ALLOWED)) {
            return response()->json([
                'message' => 'You must change your temporary password before continuing.',
                'code' => 'password_change_required',
            ], 403);
        }

        return $next($request);
    }
}
