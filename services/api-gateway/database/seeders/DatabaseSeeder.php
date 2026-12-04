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
    }
}
