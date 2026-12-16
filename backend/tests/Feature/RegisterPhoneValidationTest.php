<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegisterPhoneValidationTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED_MESSAGE = 'Nomor HP / WhatsApp hanya boleh berisi angka dan maksimal 13 digit.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolePermissionSeeder::class, PlanSeeder::class]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function baseRegisterPayload(array $overrides = []): array
    {
        return array_merge([
            'owner_name' => 'Budi Santoso',
            'email' => 'budi@tokobudi.id',
            'password' => 'Rahasia#2026',
            'password_confirmation' => 'Rahasia#2026',
            'phone' => '0812345678901',
            'store_name' => 'Toko Budi Jaya',
            'business_type' => 'retail',
            'address' => 'Jl. Sudirman No. 10, Jakarta',
        ], $overrides);
    }

    public function test_register_accepts_valid_numeric_phone_up_to_13_digits(): void
    {
        $res = $this->postJson('/api/v1/auth/register', $this->baseRegisterPayload([
            'phone' => '0812345678901',
        ]));

        $res->assertCreated()
            ->assertJsonPath('user.phone', '0812345678901');

        $this->assertDatabaseHas('users', [
            'email' => 'budi@tokobudi.id',
            'phone' => '0812345678901',
        ]);
        $this->assertDatabaseHas('tenants', [
            'owner_email' => 'budi@tokobudi.id',
            'phone' => '0812345678901',
        ]);
    }

    public function test_register_rejects_phone_exceeding_13_digits(): void
    {
        $res = $this->postJson('/api/v1/auth/register', $this->baseRegisterPayload([
            'email' => 'budi14@tokobudi.id',
            'phone' => '08123456789012',
        ]));

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['phone'])
            ->assertJsonPath('errors.phone.0', self::EXPECTED_MESSAGE);
    }

    public function test_register_rejects_phone_containing_letters_or_symbols(): void
    {
        $this->postJson('/api/v1/auth/register', $this->baseRegisterPayload([
            'email' => 'budidash@tokobudi.id',
            'phone' => '0812-3456-789',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'])
            ->assertJsonPath('errors.phone.0', self::EXPECTED_MESSAGE);

        $this->postJson('/api/v1/auth/register', $this->baseRegisterPayload([
            'email' => 'budialpha@tokobudi.id',
            'phone' => '0812abc12345',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'])
            ->assertJsonPath('errors.phone.0', self::EXPECTED_MESSAGE);
    }

    public function test_super_admin_create_tenant_enforces_same_phone_validation(): void
    {
        $superAdmin = User::create([
            'name' => 'Super Admin Platform',
            'email' => 'sa@a2pos.id',
            'password' => 'SuperAdmin#2026',
            'is_active' => true,
        ]);
        $superAdmin->roles()->sync([Role::where('name', 'super_admin')->firstOrFail()->id]);

        $this->actingAs($superAdmin, 'sanctum');

        $basePayload = [
            'name' => 'Toko Baru SA',
            'business_type' => 'retail',
            'owner_name' => 'Siti Aminah',
            'owner_email' => 'siti@tokobarusa.id',
            'owner_password' => 'Rahasia#2026',
        ];

        $this->postJson('/api/v1/super-admin/tenants', array_merge($basePayload, [
            'phone' => '0812-3456-789',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'])
            ->assertJsonPath('errors.phone.0', self::EXPECTED_MESSAGE);

        $this->postJson('/api/v1/super-admin/tenants', array_merge($basePayload, [
            'phone' => '08123456789012',
        ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['phone'])
            ->assertJsonPath('errors.phone.0', self::EXPECTED_MESSAGE);

        $this->postJson('/api/v1/super-admin/tenants', array_merge($basePayload, [
            'phone' => '0812345678901',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.tenant.phone', '0812345678901');
    }
}
