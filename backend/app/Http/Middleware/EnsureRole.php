<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    public function handle(Request $request, Closure $next, string $roles, ?string $context = null): Response
    {
        $user = $request->user();
        $required = array_values(array_filter(array_map('trim', explode('|', $roles))));

        if (!$user || !$user->hasAnyRole($required)) {
            $message = match ($context) {
                'license_activate' => 'Hanya Pemilik Toko (Owner) yang dapat mengelola aktivasi lisensi.',
                'backup' => 'Hanya Pemilik Toko (Owner) yang diizinkan mengunduh backup data toko.',
                'device_unbind' => 'Hanya Pemilik Toko (Owner) yang dapat melepas perangkat dari lisensi.',
                'opname_approve' => 'Hanya Pemilik Toko (Owner) yang dapat menyetujui, menolak, atau memfinalisasi Stock Opname.',
                default => 'Anda tidak memiliki hak akses untuk fitur ini.',
            };

            return response()->json([
                'message' => $message,
                'required_roles' => $required,
            ], 403);
        }

        return $next($request);
    }
}
