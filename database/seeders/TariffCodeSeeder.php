<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TariffCodeSeeder extends Seeder
{
    public function run(): void
    {
        Log::info('Starting TariffCodeSeeder synchronized with SENAE Live (VII Enmienda)');

        $path = database_path('seeders/data/tariff_codes.jsonl');
        if (! is_file($path)) {
            throw new \RuntimeException("Archivo de datos arancelarios no encontrado: {$path}");
        }

        $now = now();
        $handle = fopen($path, 'r');
        $batch = [];

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row)) {
                continue;
            }
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            $batch[] = $row;

            if (count($batch) >= 500) {
                $this->upsertBatch($batch);
                $batch = [];
            }
        }

        if (! empty($batch)) {
            $this->upsertBatch($batch);
        }

        fclose($handle);
    }

    protected function upsertBatch(array $batch): void
    {
        DB::table('tariff_codes')->upsert(
            $batch,
            ['hs_code'],
            [
                'description_es',
                'description_en',
                'base_tariff_rate',
                'specific_tariff_rate',
                'specific_tariff_unit',
                'iva_rate',
                'fodinfa_rate',
                'unit',
                'has_ice',
                'ice_rate',
                'is_active',
                'hierarchy_level',
                'parent_code',
                'order_number',
                'updated_at',
            ]
        );
    }
}
