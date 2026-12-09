<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Backup\TenantBackupService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class BackupController extends Controller
{
    public function __construct(private readonly TenantBackupService $backupService) {}

    public function download(Request $request): BinaryFileResponse|JsonResponse
    {
        $user = $request->user();

        if (!$user->hasPermission('reports.view') && !$user->hasPermission('settings.view')) {
            return response()->json([
                'message' => 'Anda tidak memiliki izin mengunduh backup data toko.',
            ], 403);
        }

        $tenant = $user->tenant;
        if (!$tenant) {
            return response()->json(['message' => 'Konteks tenant tidak valid.'], 403);
        }

        $zipPath = $this->backupService->generateZipArchive($tenant);
        $filename = 'A2POS-Backup-' . preg_replace('/[^A-Za-z0-9\-_]/', '', $tenant->code) . '-' . now()->format('Y-m-d') . '.zip';

        return response()->download($zipPath, $filename, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }
}
