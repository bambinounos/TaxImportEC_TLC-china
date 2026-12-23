<?php

namespace Database\Seeders;

use App\Models\IceTax;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Log;

class IceTaxSeeder extends Seeder
{
    public function run(): void
    {
        Log::info('Starting IceTaxSeeder with HS prefixes');

        $iceTaxes = [
            [
                'product_category' => 'Cigarrillos',
                'hs_prefixes' => ['2402'],
                'description' => 'Cigarrillos',
                'taxable_subjects' => 'Sujetos Pasivos: Productor, Importador',
                'taxable_event' => 'Productor: Venta (primera transferencia). Importador: Importación.',
                'base_type' => 'advalorem',
                'specific_base_description' => null,
                'specific_rate_usd' => null,
                'advalorem_rate_percent' => 150.00,
                'exemptions' => null,
                'reductions' => null,
                'benefits' => null,
                'is_active' => true,
            ],
            [
                'product_category' => 'Cerveza',
                'hs_prefixes' => ['2203'],
                'description' => 'Cerveza Industrial por litro de alcohol puro',
                'taxable_subjects' => 'Sujetos Pasivos: Productor, Importador',
                'taxable_event' => 'Productor: Venta (primera transferencia). Importador: Importación.',
                'base_type' => 'advalorem',
                'specific_base_description' => null,
                'specific_rate_usd' => null,
                'advalorem_rate_percent' => 75.00,
                'exemptions' => null,
                'reductions' => null,
                'benefits' => null,
                'is_active' => true,
            ],
            [
                'product_category' => 'Bebidas alcohólicas',
                'hs_prefixes' => ['2204', '2205', '2206', '2208'],
                'description' => 'Bebidas Alcohólicas',
                'taxable_subjects' => 'Sujetos Pasivos: Productor, Importador',
                'taxable_event' => 'Productor: Venta (primera transferencia). Importador: Importación.',
                'base_type' => 'advalorem',
                'specific_base_description' => null,
                'specific_rate_usd' => null,
                'advalorem_rate_percent' => 75.00,
                'exemptions' => 'Exención: bebidas alcohólicas elaboradas localmente con ingredientes nacionales de al menos el 70%.',
                'reductions' => 'Rebaja: hasta el 50% de la tarifa específica para bebidas con ingredientes nacionales.',
                'benefits' => null,
                'is_active' => true,
            ],
            [
                'product_category' => 'Vehículos',
                'hs_prefixes' => ['8703', '8704', '8711'],
                'description' => 'Vehículos motorizados gravados con ICE',
                'taxable_subjects' => 'Sujetos Pasivos: Importador, Ensamblador',
                'taxable_event' => 'Importación o primera venta local',
                'base_type' => 'advalorem',
                'specific_base_description' => null,
                'specific_rate_usd' => null,
                'advalorem_rate_percent' => 35.00,
                'exemptions' => 'Exención: Vehículos para transporte público y carga pesada.',
                'reductions' => null,
                'benefits' => null,
                'is_active' => true,
            ],
            [
                'product_category' => 'Perfumes y aguas de tocador',
                'hs_prefixes' => ['3303'],
                'description' => 'Perfumes y aguas de tocador',
                'taxable_subjects' => 'Sujetos Pasivos: Productor, Importador',
                'taxable_event' => 'Productor: Venta (primera transferencia). Importador: Importación.',
                'base_type' => 'advalorem',
                'specific_base_description' => null,
                'specific_rate_usd' => null,
                'advalorem_rate_percent' => 20.00,
                'exemptions' => null,
                'reductions' => null,
                'benefits' => null,
                'is_active' => true,
            ],
        ];

        foreach ($iceTaxes as $iceTax) {
            IceTax::updateOrCreate(
                ['product_category' => $iceTax['product_category']],
                $iceTax
            );
        }

        Log::info('IceTaxSeeder completed successfully with '.count($iceTaxes).' entries');
    }
}
