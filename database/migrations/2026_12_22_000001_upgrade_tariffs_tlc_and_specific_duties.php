<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        // 1. Ampliar tariff_codes para soportar Arancel Específico/Mixto, ICE oficial SENAE y unidades largas
        Schema::table('tariff_codes', function (Blueprint $table) {
            if (! Schema::hasColumn('tariff_codes', 'specific_tariff_rate')) {
                $table->decimal('specific_tariff_rate', 10, 4)->default(0)->after('base_tariff_rate');
            }
            if (! Schema::hasColumn('tariff_codes', 'specific_tariff_unit')) {
                $table->string('specific_tariff_unit', 40)->nullable()->after('specific_tariff_rate');
            }
            if (! Schema::hasColumn('tariff_codes', 'ice_rate')) {
                $table->decimal('ice_rate', 8, 4)->nullable()->after('has_ice');
            }
        });

        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE tariff_codes ALTER COLUMN unit TYPE VARCHAR(40)');
        }

        // 2. Ampliar tlc_schedules para soportar categoría 'excluded', tasas específicas y fecha real 2024-05-01
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE tlc_schedules ALTER COLUMN hs_code TYPE VARCHAR(20)');
            DB::statement('ALTER TABLE tlc_schedules DROP CONSTRAINT IF EXISTS tlc_schedules_reduction_type_check');
            DB::statement("ALTER TABLE tlc_schedules ADD CONSTRAINT tlc_schedules_reduction_type_check CHECK (reduction_type::text = ANY (ARRAY['immediate'::text, 'linear'::text, 'staged'::text, 'excluded'::text]))");
        }

        Schema::table('tlc_schedules', function (Blueprint $table) {
            if (! Schema::hasColumn('tlc_schedules', 'specific_base_rate')) {
                $table->decimal('specific_base_rate', 10, 4)->default(0)->after('base_rate');
            }
            if (! Schema::hasColumn('tlc_schedules', 'specific_yearly_rates')) {
                $table->json('specific_yearly_rates')->nullable()->after('yearly_rates');
            }
            if (! Schema::hasColumn('tlc_schedules', 'senae_verified_rate')) {
                $table->decimal('senae_verified_rate', 8, 4)->nullable()->after('specific_yearly_rates');
            }
        });

        // Saneamiento en vivo de cronogramas TLC China existentes
        DB::table('tlc_schedules')
            ->where('country_code', 'CHN')
            ->where('start_date', '2020-01-01')
            ->update(['start_date' => '2024-05-01']);

        DB::table('tlc_schedules')
            ->where('country_code', 'CHN')
            ->where('tlc_category', 'E')
            ->update([
                'reduction_type' => 'excluded',
                'elimination_years' => 0,
            ]);

        DB::table('tlc_schedules')
            ->where('country_code', 'CHN')
            ->where('tlc_category', 'A0')
            ->update([
                'reduction_type' => 'immediate',
                'elimination_years' => 0,
            ]);

        $categoryMap = [
            'A5' => ['years' => 5, 'type' => 'linear'],
            'A10' => ['years' => 10, 'type' => 'linear'],
            'A15' => ['years' => 15, 'type' => 'linear'],
            'A15-3' => ['years' => 15, 'type' => 'staged'],
            'A15-5' => ['years' => 15, 'type' => 'staged'],
            'A17' => ['years' => 17, 'type' => 'linear'],
            'A17-3' => ['years' => 17, 'type' => 'staged'],
            'A17-5' => ['years' => 17, 'type' => 'staged'],
            'A20' => ['years' => 20, 'type' => 'linear'],
            'A20-3' => ['years' => 20, 'type' => 'staged'],
            'A20-5' => ['years' => 20, 'type' => 'staged'],
        ];

        foreach ($categoryMap as $cat => $cfg) {
            DB::table('tlc_schedules')
                ->where('country_code', 'CHN')
                ->where('tlc_category', $cat)
                ->update([
                    'elimination_years' => $cfg['years'],
                    'reduction_type' => $cfg['type'],
                ]);
        }

        // 3. Ampliar calculation_items para soportar cantidades decimales y arancel específico
        if ($driver === 'pgsql') {
            DB::statement('ALTER TABLE calculation_items ALTER COLUMN hs_code TYPE VARCHAR(20)');
            DB::statement('ALTER TABLE calculation_items ALTER COLUMN quantity TYPE NUMERIC(12, 4) USING quantity::numeric(12, 4)');
        }

        Schema::table('calculation_items', function (Blueprint $table) {
            if (! Schema::hasColumn('calculation_items', 'specific_tariff_rate')) {
                $table->decimal('specific_tariff_rate', 10, 4)->default(0)->after('tariff_rate');
            }
            if (! Schema::hasColumn('calculation_items', 'specific_tariff_unit')) {
                $table->string('specific_tariff_unit', 40)->nullable()->after('specific_tariff_rate');
            }
            if (! Schema::hasColumn('calculation_items', 'specific_tariff_amount')) {
                $table->decimal('specific_tariff_amount', 12, 4)->default(0)->after('specific_tariff_unit');
            }
        });

        // 4. Vincular prefijos HS reales en ice_taxes
        Schema::table('ice_taxes', function (Blueprint $table) {
            if (! Schema::hasColumn('ice_taxes', 'hs_prefixes')) {
                $table->json('hs_prefixes')->nullable()->after('product_category');
            }
        });

        $iceMappings = [
            'Cigarrillos' => ['2402'],
            'Cerveza' => ['2203'],
            'Bebidas alcohólicas' => ['2204', '2205', '2206', '2208'],
            'Vehículos' => ['8703', '8704', '8711'],
            'Perfumes y aguas de tocador' => ['3303'],
        ];

        foreach ($iceMappings as $catName => $prefixes) {
            DB::table('ice_taxes')
                ->where('product_category', $catName)
                ->update(['hs_prefixes' => json_encode($prefixes)]);
        }

        // 5. Actualizar fecha oficial TLC China en system_settings
        DB::table('system_settings')
            ->where('key', 'tlc_china_start_date')
            ->update(['value' => '2024-05-01']);
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        Schema::table('ice_taxes', function (Blueprint $table) {
            if (Schema::hasColumn('ice_taxes', 'hs_prefixes')) {
                $table->dropColumn('hs_prefixes');
            }
        });

        Schema::table('calculation_items', function (Blueprint $table) {
            $cols = array_filter(
                ['specific_tariff_rate', 'specific_tariff_unit', 'specific_tariff_amount'],
                fn ($c) => Schema::hasColumn('calculation_items', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('tlc_schedules', function (Blueprint $table) {
            $cols = array_filter(
                ['specific_base_rate', 'specific_yearly_rates', 'senae_verified_rate'],
                fn ($c) => Schema::hasColumn('tlc_schedules', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        if ($driver === 'pgsql') {
            DB::table('tlc_schedules')
                ->where('reduction_type', 'excluded')
                ->update(['reduction_type' => 'staged']);
            DB::statement('ALTER TABLE tlc_schedules DROP CONSTRAINT IF EXISTS tlc_schedules_reduction_type_check');
            DB::statement("ALTER TABLE tlc_schedules ADD CONSTRAINT tlc_schedules_reduction_type_check CHECK (reduction_type::text = ANY (ARRAY['immediate'::text, 'linear'::text, 'staged'::text]))");
        }

        Schema::table('tariff_codes', function (Blueprint $table) {
            $cols = array_filter(
                ['specific_tariff_rate', 'specific_tariff_unit', 'ice_rate'],
                fn ($c) => Schema::hasColumn('tariff_codes', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
