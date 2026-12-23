<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TlcScheduleSeeder extends Seeder
{
    public function run(): void
    {
        Log::info('Starting TlcScheduleSeeder verified with SENAE Live 0808');

        $path = database_path('seeders/data/tlc_schedules.jsonl');
        if (! is_file($path)) {
            throw new \RuntimeException("Archivo de datos TLC no encontrado: {$path}");
        }

        $now = now();
        $handle = fopen($path, 'r');
        $batch = [];

        DB::table('tlc_schedules')->where('country_code', 'CHN')->delete();

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row)) {
                continue;
            }
            $row['yearly_rates'] = json_encode($row['yearly_rates'] ?? []);
            $row['specific_yearly_rates'] = $row['specific_yearly_rates'] !== null
                ? json_encode($row['specific_yearly_rates'])
                : null;
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            $batch[] = $row;

            if (count($batch) >= 500) {
                DB::table('tlc_schedules')->insert($batch);
                $batch = [];
            }
        }

        if (! empty($batch)) {
            DB::table('tlc_schedules')->insert($batch);
        }

        fclose($handle);
    }
}
