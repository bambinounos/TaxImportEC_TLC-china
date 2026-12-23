<?php

namespace Tests\Feature;

use App\Models\Calculation;
use App\Models\User;
use App\Services\CsvExportService;
use App\Services\CsvImportService;
use App\Services\TaxCalculationService;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class CsvImportExportTest extends TestCase
{
    public function test_imports_real_cal2026049_ups_csv_with_vii_enmienda_oled_and_roundtrips_cleanly(): void
    {
        $user = User::factory()->create();
        $calc = Calculation::create([
            'name' => 'UPS 1ZB87Y260403942247',
            'user_id' => $user->id,
            'use_tlc_china' => false,
            'calculation_year' => 2026,
            'proration_method' => 'weight',
            'freight_cost' => 0,
            'insurance_rate' => 0,
            'profit_margin_percent' => 60,
            'additional_costs_pre_tax' => [],
            'additional_costs_post_tax' => [],
        ]);

        $csvContent = <<<'CSV'
part_number,description_en,description_es,hs_code,liberation_code,ice_exempt,ice_exempt_reason,iva_exempt,iva_exempt_reason,unit_weight,quantity,unit_price_fob
AMANDA-ENGINE-PIPE-01,SHAPED RIGID ENGINE PIPE CONDUCT FOR DIESEL INTERNAL COMBUSTION ENGINE OF HEAVY MACHINERY,TUBO CONDUCTO RIGIDO CONFORMADO PARA MOTOR DIESEL DE COMBUSTION INTERNA DE MAQUINARIA PESADA,8409999900,,false,N/A,false,N/A,2.0,1,22.50
AMANDA-RUBBER-HOSE-01,VULCANIZED RUBBER HOSE REINFORCED ONLY WITH TEXTILE MATERIALS WITHOUT FITTINGS FOR DIESEL ENGINE COOLING SYSTEM,MANGUERA DE CAUCHO VULCANIZADO REFORZADA SOLAMENTE CON MATERIA TEXTIL SIN ACCESORIOS PARA SISTEMA DE MOTOR DE MAQUINARIA PESADA,4009310000,,false,N/A,false,N/A,1.5,1,22.50
AMANDA-HYD-HOSE-02,VULCANIZED RUBBER HYDRAULIC HOSE REINFORCED ONLY WITH METAL WITH END FITTINGS FOR HEAVY MACHINERY,MANGUERA HIDRAULICA DE CAUCHO VULCANIZADO REFORZADA SOLAMENTE CON METAL CON ACCESORIOS PARA MAQUINARIA PESADA,4009220000,,false,N/A,false,N/A,2.0,1,22.50
AMANDA-STARTER-MOTOR-01,ELECTRICAL STARTER MOTOR ASSEMBLY FOR DIESEL INTERNAL COMBUSTION ENGINE OF HEAVY MACHINERY,MOTOR DE ARRANQUE ELECTRICO COMPLETO PARA MOTOR DIESEL DE COMBUSTION INTERNA DE MAQUINARIA PESADA,8511409000,,false,N/A,false,N/A,26.0,1,112.50
AMANDA-CONTROL-RELAY-24V,ELECTRICAL CONTROL RELAY VOLTAGE UP TO 60V NOMINAL CURRENT UP TO 30A FOR HEAVY MACHINERY ELECTRICAL SYSTEM,RELE ELECTRICO DE CONTROL TENSION INFERIOR O IGUAL A 60V Y CORRIENTE NOMINAL INFERIOR O IGUAL A 30A PARA MAQUINARIA PESADA,8536411000,,false,N/A,false,N/A,0.3,1,7.50
AMANDA-MAIN-SWITCH-01,MASTER BATTERY DISCONNECT MAIN SWITCH NOMINAL CURRENT OVER 30A FOR HEAVY MACHINERY ELECTRICAL CIRCUIT,INTERRUPTOR SECCIONADOR PRINCIPAL CORTACORRIENTE DE BATERIA CORRIENTE SUPERIOR A 30A PARA CIRCUITO ELECTRICO DE MAQUINARIA PESADA,8536509000,,false,N/A,false,N/A,0.8,1,15.00
AMANDA-OLED-DISPLAY-01,FLAT PANEL OLED DISPLAY MODULE WITH TOUCH SCREEN FOR CELLULAR SMARTPHONE REPLACEMENT OF HEADING 8517,MODULO DE VISUALIZACION DISPLAY DE PANTALLA PLANA OLED CON PANTALLA TACTIL DE REPUESTO PARA TELEFONO CELULAR DE LA PARTIDA 8517,8524920010,,false,N/A,false,N/A,0.5,1,36.50
CSV;

        $file = UploadedFile::fake()->createWithContent('CAL2026049.csv', $csvContent);

        $res = app(CsvImportService::class)->importFromCsv($file, $calc);
        $this->assertEmpty($res['errors'], 'No debe haber errores al importar CAL2026049: '.implode('; ', $res['errors']));
        $this->assertCount(7, $res['toCreate']);

        foreach ($res['toCreate'] as $item) {
            $item->calculation_id = $calc->id;
            $item->save();
        }

        app(TaxCalculationService::class)->calculateTaxes($calc->fresh());
        $calc->refresh();

        $this->assertEqualsWithDelta(239.00, (float) $calc->total_fob_value, 0.01);
        // Solo el display OLED ($36.50 * 5% = $1.825) grava Ad-Valorem; los otros 6 ítems tienen 0% en SENAE Live
        $this->assertEqualsWithDelta(1.825, (float) $calc->items->sum('tariff_amount'), 0.01);

        // Exportación de reporte detallado NO debe tener comas de miles en números grandes
        $tractor = $calc->items()->where('part_number', 'AMANDA-STARTER-MOTOR-01')->first();
        $tractor->update(['unit_price_fob' => 6180.00, 'total_fob_value' => 6180.00]);
        app(TaxCalculationService::class)->calculateTaxes($calc->fresh());

        $reportCsvPath = app(CsvExportService::class)->exportCalculationToCsv($calc->fresh());
        $reportText = file_get_contents($reportCsvPath);
        @unlink($reportCsvPath);
        $this->assertStringContainsString('6180.0000', $reportText);
        $this->assertStringNotContainsString('6,180.0000', $reportText);

        // Exportación de plantilla 12 columnas debe reimportarse sin errores (round-trip)
        $inputCsvPath = app(CsvExportService::class)->exportCalculationInputTemplateCsv($calc->fresh());
        $reimportFile = new UploadedFile($inputCsvPath, 'reimport.csv', 'text/csv', null, true);
        $reimportRes = app(CsvImportService::class)->importFromCsv($reimportFile, $calc->fresh());
        @unlink($inputCsvPath);

        $this->assertEmpty($reimportRes['errors']);
        $this->assertCount(7, $reimportRes['toUpdate']);
    }

    public function test_liberation_code_auto_activates_exemptions_even_when_boolean_columns_are_blank(): void
    {
        $user = User::factory()->create();
        $calc = Calculation::create([
            'name' => 'Test Blank Boolean TPNG',
            'user_id' => $user->id,
            'calculation_year' => 2026,
            'proration_method' => 'weight',
            'freight_cost' => 0,
            'insurance_rate' => 0,
            'profit_margin_percent' => 40,
        ]);

        // Celda iva_exempt vacía ("") pero liberation_code = 0672
        $csvContent = <<<'CSV'
part_number,description_en,description_es,hs_code,liberation_code,ice_exempt,ice_exempt_reason,iva_exempt,iva_exempt_reason,unit_weight,quantity,unit_price_fob
TE504,AGRICULTURAL TRACTOR 50HP,TRACTOR AGRICOLA 50HP,8701920000,0672,false,N/A,,,1650.0,1.5,6180.00
CSV;

        $file = UploadedFile::fake()->createWithContent('tractor.csv', $csvContent);
        $res = app(CsvImportService::class)->importFromCsv($file, $calc);

        $this->assertEmpty($res['errors']);
        $created = $res['toCreate'][0];
        $this->assertTrue($created->iva_exempt, 'liberation_code=0672 debe activar iva_exempt aunque la celda venga vacía');
        $this->assertEqualsWithDelta(1.5, (float) $created->quantity, 0.001, 'Debe preservar cantidades decimales');
    }

    public function test_ambiguous_or_obsolete_hs_code_is_rejected_instead_of_mutating_chapter(): void
    {
        $user = User::factory()->create();
        $calc = Calculation::create([
            'name' => 'Test Reject Ambiguous HS',
            'user_id' => $user->id,
            'calculation_year' => 2026,
            'proration_method' => 'price',
            'freight_cost' => 0,
            'insurance_rate' => 0,
            'profit_margin_percent' => 40,
        ]);

        // 4011201000 fue dividida en VII Enmienda en 4011201010 y 4011201090; 9999999999 no existe
        $csvContent = <<<'CSV'
part_number,description_en,quantity,unit_price_fob,hs_code
BAD-01,NONEXISTENT ITEM,1,50.00,8599999999
CSV;

        $file = UploadedFile::fake()->createWithContent('bad.csv', $csvContent);
        $res = app(CsvImportService::class)->importFromCsv($file, $calc);

        $this->assertNotEmpty($res['errors'], 'No debe adivinar a nivel de capítulo 85 con levenshtein');
    }
}
