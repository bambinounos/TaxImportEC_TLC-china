<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (function_exists('ini_set')) {
            @ini_set('memory_limit', '512M');
        }

        $this->call([
            SystemSettingsSeeder::class,
            TariffCodeSeeder::class,
            IceTaxSeeder::class,
            TlcScheduleSeeder::class,
            SenaeLiberationSeeder::class,
        ]);
    }
}
