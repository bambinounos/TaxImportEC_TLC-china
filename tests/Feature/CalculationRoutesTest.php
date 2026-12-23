<?php

namespace Tests\Feature;

use App\Models\Calculation;
use App\Models\TariffCode;
use App\Models\User;
use Tests\TestCase;

class CalculationRoutesTest extends TestCase
{
    public function test_create_manual_route_does_not_crash_with_postgresql_bigint_error(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('calculations.create-manual'));
        $response->assertStatus(200);
        $response->assertSee('Nuevo Cálculo Manual');
    }

    public function test_store_manual_and_update_calculation_parameters_recalculates_tlc(): void
    {
        $user = User::factory()->create();

        $storeResp = $this->actingAs($user)->post(route('calculations.store-manual'), [
            'calculation_name' => 'Cálculo Manual Bus',
            'products' => [
                [
                    'part_number' => 'BUS-01',
                    'description_en' => 'DIESEL BUS >16 PAX',
                    'description_es' => 'BUS DIESEL >16 PASAJEROS',
                    'hs_code' => '8702109090',
                    'quantity' => 1,
                    'unit_price_fob' => 40000,
                    'unit_weight' => 6500,
                    'ice_exempt' => 1,
                    'ice_exempt_reason' => 'RTE INEN 043 transporte público',
                ],
            ],
        ]);

        $calc = Calculation::where('user_id', $user->id)->where('name', 'Cálculo Manual Bus')->firstOrFail();
        $storeResp->assertRedirect(route('calculations.show', $calc));

        // Sin TLC China, 8702109090 paga 10% Ad-Valorem
        $item = $calc->items()->firstOrFail();
        $this->assertEqualsWithDelta(10.0, (float) $item->tariff_rate, 0.01);

        // Activar TLC China en 2026 vía PUT /calculations/{calculation} -> debe bajar a 8.2% (Año 3 SENAE 0808)
        $updResp = $this->actingAs($user)->put(route('calculations.update', $calc), [
            'name' => 'Cálculo Manual Bus TLC',
            'description' => 'Con certificado de origen China',
            'use_tlc_china' => 1,
            'calculation_year' => 2026,
            'proration_method' => 'weight',
            'freight_cost' => 3000,
            'insurance_rate' => 1.0,
        ]);

        $updResp->assertRedirect(route('calculations.show', $calc));
        $item->refresh();
        $this->assertEqualsWithDelta(8.2, (float) $item->tariff_rate, 0.02);

        // Verificar renderizado de vistas sin errores 500
        $this->actingAs($user)->get(route('calculations.show', $calc))->assertStatus(200);
    }

    public function test_admin_can_create_tariff_code_persisting_hierarchy_parent_and_specific_rate(): void
    {
        $admin = User::factory()->admin()->create();

        $resp = $this->actingAs($admin)->post(route('admin.tariff-codes.store'), [
            'hs_code' => '9899000099',
            'description_en' => 'TEST SPECIAL TARIFF ITEM',
            'description_es' => 'ITEM DE PRUEBA ARANCELARIA',
            'base_tariff_rate' => 5.0,
            'specific_tariff_rate' => 1.25,
            'specific_tariff_unit' => 'PESO NETO',
            'iva_rate' => 15.0,
            'unit' => 'KILOGRAMO BRUTO',
            'hierarchy_level' => 10,
            'parent_code' => '989900',
            'order_number' => 99999,
            'is_active' => 1,
        ]);

        $resp->assertRedirect(route('admin.tariff-codes'));

        $created = TariffCode::where('hs_code', '9899000099')->firstOrFail();
        $this->assertSame(10, $created->hierarchy_level);
        $this->assertSame('989900', $created->parent_code);
        $this->assertSame('KILOGRAMO BRUTO', $created->unit);
        $this->assertEqualsWithDelta(1.25, (float) $created->specific_tariff_rate, 0.001);

        // Vista de detalle admin con cronograma TLC en otra partida real
        $this->actingAs($admin)
            ->get(route('admin.tariff-codes.show', '8702109090'))
            ->assertStatus(200)
            ->assertSee('Año 3 (2026)');
    }
}
