<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RoleMiddleware
{
    /**
     * Restrict access to users possessing at least one of the listed roles.
     * Usage: ->middleware('role:driver,super_admin,admin,barangay_admin')
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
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

        $allowedRoles = array_values(array_filter(array_map('trim', $roles)));
        if (empty($allowedRoles)) {
            return $next($request);
        }

        $hasRole = $user->roles()
            ->whereIn('name', $allowedRoles)
            ->exists();

        if (!$hasRole) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. You do not have the required role for this action.',
            ], 403);
        }

        return $next($request);
    }
}
