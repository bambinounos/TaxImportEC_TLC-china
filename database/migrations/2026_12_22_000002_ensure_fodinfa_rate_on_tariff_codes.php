<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tariff_codes', 'fodinfa_rate')) {
            Schema::table('tariff_codes', function (Blueprint $table) {
                $table->decimal('fodinfa_rate', 8, 4)->default(0.5)->after('iva_rate');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE tariff_codes ALTER COLUMN iva_rate SET DEFAULT 15.00');
        }
    }

    public function down(): void
    {
        // Se preserva fodinfa_rate por formar parte de la definición base de tariff_codes
    }
};
