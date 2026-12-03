<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{Cache, Hash};
class DatabaseSeeder extends Seeder {
    public function run(): void {
        foreach (config('gateway.users') as $user) {
            Cache::forever('gateway:user:'.$user['email'], [...$user, 'password_hash' => Hash::make('password')]);
        }
    }
}
