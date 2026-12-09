<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'code' => 'trial',
                'name' => 'Trial 14 Hari',
                'description' => 'Uji coba penuh fitur inti A2POS selama 14 hari untuk 1 perangkat.',
                'price' => 0,
                'duration_days' => 14,
                'max_devices' => 1,
                'max_branches' => 1,
                'max_users' => 2,
                'offline_grace_days' => 3,
                'features' => ['pos', 'inventory', 'reports_basic', 'offline_mode'],
                'is_active' => true,
                'sort_order' => 1,
            ],
            [
                'code' => 'personal',
                'name' => 'Personal',
                'description' => 'Cocok untuk usaha mikro, kedai kopi, atau toko tunggal dengan hingga 2 perangkat.',
                'price' => 99000,
                'duration_days' => 30,
                'max_devices' => 2,
                'max_branches' => 1,
                'max_users' => 4,
                'offline_grace_days' => 7,
                'features' => ['pos', 'inventory', 'reports_full', 'expenses', 'offline_mode'],
                'is_active' => true,
                'sort_order' => 2,
            ],
            [
                'code' => 'business',
                'name' => 'Business',
                'description' => 'Solusi lengkap untuk UMKM berkembang multi-cabang hingga 5 perangkat kasir.',
                'price' => 249000,
                'duration_days' => 30,
                'max_devices' => 5,
                'max_branches' => 3,
                'max_users' => 15,
                'offline_grace_days' => 7,
                'features' => ['pos', 'inventory', 'multi_branch', 'reports_full', 'expenses', 'shifts', 'returns', 'offline_mode'],
                'is_active' => true,
                'sort_order' => 3,
            ],
            [
                'code' => 'enterprise',
                'name' => 'Enterprise',
                'description' => 'Skala jaringan gerai besar tahunan hingga 20 perangkat dan prioritas dukungan.',
                'price' => 2490000,
                'duration_days' => 365,
                'max_devices' => 20,
                'max_branches' => 15,
                'max_users' => 100,
                'offline_grace_days' => 14,
                'features' => ['pos', 'inventory', 'multi_branch', 'reports_full', 'expenses', 'shifts', 'returns', 'offline_mode', 'priority_support'],
                'is_active' => true,
                'sort_order' => 4,
            ],
            [
                'code' => 'lifetime',
                'name' => 'Lifetime',
                'description' => 'Lisensi sekali bayar tanpa batas waktu untuk hingga 10 perangkat kasir.',
                'price' => 4990000,
                'duration_days' => null,
                'max_devices' => 10,
                'max_branches' => 10,
                'max_users' => 50,
                'offline_grace_days' => 30,
                'features' => ['pos', 'inventory', 'multi_branch', 'reports_full', 'expenses', 'shifts', 'returns', 'offline_mode', 'lifetime_updates'],
                'is_active' => true,
                'sort_order' => 5,
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['code' => $plan['code']], $plan);
        }
    }
}
