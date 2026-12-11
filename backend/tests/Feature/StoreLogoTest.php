<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Role;
use App\Models\Store;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class StoreLogoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;
    private Store $store;
    private Branch $branch;
    private User $owner;
    private User $admin;
    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->tenant = Tenant::create([
            'code' => 'TOKO-LOGO',
            'name' => 'Junss Mart',
            'owner_email' => 'owner@junssmart.id',
            'business_type' => 'retail',
            'status' => 'active',
        ]);

        $this->store = Store::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Junss Mart',
            'currency' => 'IDR',
            'timezone' => 'Asia/Jakarta',
        ]);

        $this->branch = Branch::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'code' => 'MAIN',
            'name' => 'Cabang Pusat',
            'is_main' => true,
        ]);

        $this->owner = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Pemilik Junss',
            'email' => 'owner@junssmart.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('123456'),
        ]);
        $this->owner->roles()->sync([Role::where('name', 'owner')->first()->id]);

        $this->admin = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Admin Junss',
            'email' => 'admin@junssmart.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('222333'),
        ]);
        $this->admin->roles()->sync([Role::where('name', 'admin')->first()->id]);

        $this->cashier = User::create([
            'tenant_id' => $this->tenant->id,
            'store_id' => $this->store->id,
            'branch_id' => $this->branch->id,
            'name' => 'Kasir Junss',
            'email' => 'kasir@junssmart.id',
            'password' => 'Password#123',
            'pin_hash' => Hash::make('654321'),
        ]);
        $this->cashier->roles()->sync([Role::where('name', 'cashier')->first()->id]);
    }

    public function test_owner_can_upload_valid_store_logo_and_it_appears_across_auth_and_store_payloads(): void
    {
        Storage::fake('public');

        $file = UploadedFile::fake()->image('junss-logo.png', 256, 256);

        $res = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', ['logo' => $file], ['Accept' => 'application/json'])
            ->assertOk();

        $logoPath = $res->json('store.logo_path');
        $logoUrl = $res->json('store.logo_url');

        $this->assertNotEmpty($logoPath);
        $this->assertStringStartsWith("store-logos/tenant-{$this->tenant->id}/", $logoPath);
        $this->assertSame('/storage/' . $logoPath, $logoUrl);
        Storage::disk('public')->assertExists($logoPath);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'store.logo_updated',
            'auditable_id' => $this->store->id,
        ]);

        // Verifikasi muncul di GET /api/v1/auth/me
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.store.logo_url', $logoUrl);

        // Verifikasi muncul di GET /api/v1/store dan GET /api/v1/settings/store
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/store')
            ->assertOk()
            ->assertJsonPath('store.logo_url', $logoUrl);

        // Verifikasi muncul di GET /api/v1/auth/branch-staff (kartu toko layar PIN kasir)
        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/auth/branch-staff')
            ->assertOk()
            ->assertJsonPath('terminal.store_logo_url', $logoUrl);

        // Verifikasi muncul saat login & pin-login
        $this->postJson('/api/v1/auth/pin-login', [
            'tenant_code' => 'TOKO-LOGO',
            'user_id' => $this->cashier->id,
            'pin' => '654321',
            'branch_id' => $this->branch->id,
        ])
            ->assertOk()
            ->assertJsonPath('user.store.logo_url', $logoUrl);
    }

    public function test_replacing_store_logo_deletes_old_file_from_public_disk(): void
    {
        Storage::fake('public');

        $firstRes = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', [
                'logo' => UploadedFile::fake()->image('logo-v1.png', 200, 200),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $firstPath = $firstRes->json('store.logo_path');
        Storage::disk('public')->assertExists($firstPath);

        $secondRes = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', [
                'logo' => UploadedFile::fake()->image('logo-v2.webp', 256, 256),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $secondPath = $secondRes->json('store.logo_path');

        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);
    }

    public function test_owner_can_delete_store_logo_and_logo_url_becomes_null(): void
    {
        Storage::fake('public');

        $uploadRes = $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', [
                'logo' => UploadedFile::fake()->image('logo.jpg', 200, 200),
            ], ['Accept' => 'application/json'])
            ->assertOk();
        $storedPath = $uploadRes->json('store.logo_path');
        Storage::disk('public')->assertExists($storedPath);

        $this->actingAs($this->owner, 'sanctum')
            ->deleteJson('/api/v1/store/logo')
            ->assertOk()
            ->assertJsonPath('store.logo_path', null)
            ->assertJsonPath('store.logo_url', null);

        Storage::disk('public')->assertMissing($storedPath);

        $this->actingAs($this->owner, 'sanctum')
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.store.logo_url', null);

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'store.logo_deleted',
            'auditable_id' => $this->store->id,
        ]);
    }

    public function test_cashier_cannot_upload_or_delete_store_logo(): void
    {
        Storage::fake('public');

        $this->actingAs($this->cashier, 'sanctum')
            ->post('/api/v1/store/logo', [
                'logo' => UploadedFile::fake()->image('hack.png', 100, 100),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        $this->actingAs($this->cashier, 'sanctum')
            ->deleteJson('/api/v1/store/logo')
            ->assertForbidden();

        // Admin (hanya punya settings.view, tanpa settings.update) juga ditolak 403
        $this->actingAs($this->admin, 'sanctum')
            ->post('/api/v1/store/logo', [
                'logo' => UploadedFile::fake()->image('admin.png', 100, 100),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();
    }

    public function test_upload_rejects_non_image_files_and_files_exceeding_2mb(): void
    {
        Storage::fake('public');

        // File PDF bukan gambar -> 422
        $pdfFile = UploadedFile::fake()->create('dokumen.pdf', 120, 'application/pdf');
        $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', ['logo' => $pdfFile], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo']);

        // File teks -> 422
        $txtFile = UploadedFile::fake()->create('catatan.txt', 10, 'text/plain');
        $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', ['logo' => $txtFile], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo']);

        // Gambar melebihi 2 MB (2500 KB) -> 422
        $oversized = UploadedFile::fake()->image('huge.png', 512, 512)->size(2500);
        $this->actingAs($this->owner, 'sanctum')
            ->post('/api/v1/store/logo', ['logo' => $oversized], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['logo']);
    }
}
