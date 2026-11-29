<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DemoDataCleanSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Tidak boleh dijalankan di production.');

            return;
        }

        DemoDataSeeder::clean();

        $this->command?->info('Data demo dihapus.');
    }
}
