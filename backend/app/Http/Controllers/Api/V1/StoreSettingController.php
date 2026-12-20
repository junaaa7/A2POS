<?php
// app/Http/Controllers/Api/V1/StoreSettingController.php
namespace App\Http\Controllers\Api\V1;

use App\Domain\Tenant\BusinessCategoryPresetService;
use App\Domain\Tenant\StoreSettingService;
use App\Domain\Tenant\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateStoreSettingsRequest;
use App\Http\Requests\Settings\UploadStoreLogoRequest;
use App\Http\Requests\Settings\UploadStoreQrisRequest;
use App\Models\Store;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StoreSettingController extends Controller
{
    public function __construct(
        private readonly StoreSettingService $service,
        private readonly BusinessCategoryPresetService $categoryPresets,
        private readonly TenantContext $context
    ) {}

    public function show(): JsonResponse
    {
        $store = Store::findOrFail($this->context->storeId());

        return response()->json($this->service->getStructuredSettings($store));
    }

    public function update(UpdateStoreSettingsRequest $request): JsonResponse
    {
        $store = Store::findOrFail($this->context->storeId());
        $data = $request->validated();

        $updated = $this->service->update(
            $store,
            $data['store'] ?? [],
            $data['settings'] ?? []
        );

        return response()->json([
            'message' => 'Pengaturan toko berhasil diperbarui.',
            ...$updated,
        ]);
    }

    public function applyBusinessPreset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preset' => ['required', 'string', Rule::in(['retail', 'fashion', 'cafe_restaurant', 'grocery', 'service', 'general'])],
            'seed_categories' => ['sometimes', 'boolean'],
        ]);

        $store = Store::findOrFail($this->context->storeId());
        $updated = $this->service->applyBusinessPreset($store, $validated['preset']);

        $seededCount = 0;
        if ((bool) ($validated['seed_categories'] ?? false)) {
            $seeded = $this->categoryPresets->seedDefaultCategories($store->tenant_id, $validated['preset']);
            $seededCount = count($seeded);
        }

        return response()->json([
            'message' => 'Preset profil bisnis berhasil diterapkan.',
            'preset' => $validated['preset'],
            'seeded_categories_count' => $seededCount,
            ...$updated,
        ]);
    }

    public function uploadLogo(UploadStoreLogoRequest $request): JsonResponse
    {
        $store = Store::findOrFail($this->context->storeId());
        $updated = $this->service->uploadLogo($store, $request->file('logo'));

        return response()->json([
            'message' => 'Logo toko berhasil diperbarui.',
            ...$updated,
        ]);
    }

    public function deleteLogo(): JsonResponse
    {
        $store = Store::findOrFail($this->context->storeId());
        $updated = $this->service->deleteLogo($store);

        return response()->json([
            'message' => 'Logo toko berhasil dihapus.',
            ...$updated,
        ]);
    }

    public function uploadQris(UploadStoreQrisRequest $request): JsonResponse
    {
        $store = Store::findOrFail($this->context->storeId());
        $updated = $this->service->uploadQrisImage($store, $request->file('qris_image'));

        return response()->json([
            'message' => 'Gambar QRIS statis berhasil diunggah.',
            ...$updated,
        ]);
    }

    public function deleteQris(): JsonResponse
    {
        $store = Store::findOrFail($this->context->storeId());
        $updated = $this->service->deleteQrisImage($store);

        return response()->json([
            'message' => 'Gambar QRIS statis berhasil dihapus.',
            ...$updated,
        ]);
    }
}