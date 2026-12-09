<?php

namespace App\Http\Middleware;

use App\Domain\Tenant\TenantContext;
use App\Models\IdempotencyKey;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckIdempotency
{
    public function __construct(private readonly TenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = trim((string) $request->header('Idempotency-Key', ''));
        if ($key === '') {
            return $next($request);
        }

        $tenantId = $this->context->tenantId() ?? $request->user()?->tenant_id;
        if (!$tenantId) {
            return $next($request);
        }

        $requestHash = hash('sha256', (string) $request->getContent());

        $existing = IdempotencyKey::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('key', $key)
            ->first();

        if ($existing) {
            if ($existing->expires_at && $existing->expires_at->isPast()) {
                $existing->delete();
            } else {
                if ($existing->request_hash !== $requestHash) {
                    return response()->json([
                        'message' => 'Idempotency-Key sudah digunakan untuk payload yang berbeda.',
                    ], 409);
                }

                return response()
                    ->json($existing->response_body, $existing->response_status)
                    ->header('X-Idempotency-Replayed', 'true');
            }
        }

        $response = $next($request);

        $status = $response->getStatusCode();
        if (in_array($status, [200, 201], true)) {
            $decoded = json_decode((string) $response->getContent(), true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $ttlHours = max(1, (int) env('A2POS_IDEMPOTENCY_TTL_HOURS', 48));
                try {
                    IdempotencyKey::withoutGlobalScopes()->create([
                        'tenant_id' => $tenantId,
                        'key' => $key,
                        'endpoint' => substr($request->method() . ' ' . $request->path(), 0, 150),
                        'request_hash' => $requestHash,
                        'response_status' => $status,
                        'response_body' => $decoded,
                        'expires_at' => now()->addHours($ttlHours),
                        'created_at' => now(),
                    ]);
                } catch (QueryException) {
                    // Abaikan race condition jika kunci yang sama baru saja ditulis oleh request paralel
                }
            }
        }

        return $response;
    }
}
