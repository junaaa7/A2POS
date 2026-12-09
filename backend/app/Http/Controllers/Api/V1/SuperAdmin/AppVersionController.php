<?php

namespace App\Http\Controllers\Api\V1\SuperAdmin;

use App\Domain\Audit\AuditService;
use App\Http\Controllers\Controller;
use App\Models\ApplicationVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AppVersionController extends Controller
{
    public function __construct(private readonly AuditService $audit) {}

    public function index(): JsonResponse
    {
        $versions = ApplicationVersion::orderByDesc('released_at')
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $versions]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'version' => ['required', 'string', 'max:30', 'unique:application_versions,version'],
            'channel' => ['required', Rule::in(['stable', 'beta'])],
            'min_supported_version' => ['nullable', 'string', 'max:30'],
            'is_force_update' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'release_notes' => ['nullable', 'string', 'max:2000'],
            'download_url' => ['nullable', 'string', 'max:255'],
            'released_at' => ['nullable', 'date'],
        ]);

        $version = ApplicationVersion::create(array_merge($validated, [
            'released_at' => $validated['released_at'] ?? now(),
        ]));

        $this->audit->log('app_version.created', $version, null, $version->only(['version', 'channel', 'is_force_update']));

        return response()->json(['data' => $version], 201);
    }

    public function update(Request $request, ApplicationVersion $version): JsonResponse
    {
        $validated = $request->validate([
            'version' => ['sometimes', 'required', 'string', 'max:30', Rule::unique('application_versions', 'version')->ignore($version->id)],
            'channel' => ['sometimes', Rule::in(['stable', 'beta'])],
            'min_supported_version' => ['nullable', 'string', 'max:30'],
            'is_force_update' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'release_notes' => ['nullable', 'string', 'max:2000'],
            'download_url' => ['nullable', 'string', 'max:255'],
            'released_at' => ['nullable', 'date'],
        ]);

        $old = $version->only(['version', 'channel', 'is_force_update', 'is_active']);
        $version->update($validated);
        $this->audit->log('app_version.updated', $version, $old, $version->only(['version', 'channel', 'is_force_update', 'is_active']));

        return response()->json(['data' => $version->fresh()]);
    }

    public function latest(): JsonResponse
    {
        $latest = ApplicationVersion::where('is_active', true)
            ->orderByDesc('released_at')
            ->orderByDesc('id')
            ->first();

        return response()->json(['data' => $latest]);
    }
}
