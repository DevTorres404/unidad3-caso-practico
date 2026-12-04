<?php

namespace Database\Seeders;

use App\Services\AuthService;
use App\Services\TenantRegistryService;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $tenants = app(TenantRegistryService::class);
        $auth = app(AuthService::class);

        $auth->seedDefaultUsers($tenants);

        $seededSlugs = array_map(
            static fn (array $tenant): string => (string) ($tenant['slug'] ?? ''),
            $tenants->all(),
        );

        $this->command?->info('Seeded API Gateway tenants and unified users (gateway:user:*): '.implode(', ', array_filter($seededSlugs)));
    }
}
