<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    /**
     * Allow CLENRO Super Admins and Barangay Admins (admin / barangay_admin).
     */
    public function handle(Request $request, Closure $next): Response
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
                'message' => 'This account has been archived and cannot access administrative endpoints.',
            ], 403);
        }

        $hasAccess = $user->roles()
            ->whereIn('name', ['super_admin', 'admin', 'barangay_admin'])
            ->exists();

        if (!$hasAccess) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Administrative access required.',
            ], 403);
        }

        return $next($request);
    }
}
