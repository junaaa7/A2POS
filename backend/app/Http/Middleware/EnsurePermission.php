<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        $required = array_filter(array_map('trim', explode('|', $permission)));
        $allowed = false;

        if ($user) {
            foreach ($required as $perm) {
                if ($user->hasPermission($perm)) {
                    $allowed = true;
                    break;
                }
            }
        }

        if (!$allowed) {
            return response()->json([
                'message' => 'Anda tidak memiliki izin untuk mengakses fitur ini.',
                'required_permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}