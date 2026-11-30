<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SuperAdminMiddleware
{
    /**
     * Handle an incoming request.
     */
    public function handle(
        Request $request,
        Closure $next
    ): Response {

        /*
        |--------------------------------------------------------------------------
        | CHECK AUTHENTICATION
        |--------------------------------------------------------------------------
        */

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->is_archived) {
            return response()->json([
                'success' => false,
                'message' => 'This account has been archived.',
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | STRICT SUPER ADMIN ONLY CHECK
        |--------------------------------------------------------------------------
        */

        $hasAccess = $user
            ->roles()
            ->where('name', 'super_admin')
            ->exists();

        if (!$hasAccess) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Super Administrator access required.',
            ], 403);
        }

        /*
        |--------------------------------------------------------------------------
        | ALLOW REQUEST
        |--------------------------------------------------------------------------
        */

        return $next($request);
    }
}