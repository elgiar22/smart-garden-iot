<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Intentionally empty for production safety.
     * - Production: provision real admins via `php artisan garden:create-admin`.
     * - Local acceptance only: run `php artisan db:seed --class=SyntheticDemoSeeder`.
     */
    public function run(): void
    {
        // Do not seed demo credentials or synthetic telemetry by default.
    }
}
