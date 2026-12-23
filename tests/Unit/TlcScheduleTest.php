<?php

namespace Tests\Unit;

use App\Models\TariffCode;
use App\Models\TlcSchedule;
use Tests\TestCase;

class TlcScheduleTest extends TestCase
{
    public function test_year_2026_maps_to_treaty_year_3_and_not_year_7(): void
    {
        $schedule = new TlcSchedule([
            'hs_code' => '9999000100',
            'country_code' => 'CHN',
            'base_rate' => 20.0,
            'elimination_years' => 5,
            'start_date' => '2024-05-01',
            'reduction_type' => 'linear',
            'tlc_category' => 'A5',
            'yearly_rates' => [
                'year_1' => 16.0,
                'year_2' => 12.0,
                'year_3' => 8.0,
                'year_4' => 4.0,
                'year_5' => 0.0,
                'year_6' => 0.0,
                'year_7' => 0.0,
            ],
            'is_active' => true,
        ]);

        $this->assertEqualsWithDelta(16.0, $schedule->getEffectiveRate(2024), 0.001);
        $this->assertEqualsWithDelta(12.0, $schedule->getEffectiveRate(2025), 0.001);
        $this->assertEqualsWithDelta(8.0, $schedule->getEffectiveRate(2026), 0.001);
        $this->assertEqualsWithDelta(4.0, $schedule->getEffectiveRate(2027), 0.001);
        $this->assertEqualsWithDelta(0.0, $schedule->getEffectiveRate(2028), 0.001);
        $this->assertSame(2026, $schedule->getCalendarYearForKey('year_3'));
    }

    public function test_category_e_excluded_never_reduces_tariff_even_after_20_years(): void
    {
        $tariff = new TariffCode([
            'hs_code' => '0203110000',
            'base_tariff_rate' => 45.0,
            'specific_tariff_rate' => 0.0,
            'is_active' => true,
        ]);

        $schedule = new TlcSchedule([
            'hs_code' => '0203110000',
            'country_code' => 'CHN',
            'base_rate' => 45.0,
            'elimination_years' => 0,
            'start_date' => '2024-05-01',
            'reduction_type' => 'excluded',
            'tlc_category' => 'E',
            'yearly_rates' => [],
            'is_active' => true,
        ]);
        $schedule->setRelation('tariffCode', $tariff);

        $this->assertTrue($schedule->isExcluded());
        $this->assertEqualsWithDelta(45.0, $schedule->getEffectiveRate(2026), 0.001);
        $this->assertEqualsWithDelta(45.0, $schedule->getEffectiveRate(2045), 0.001);
    }

    public function test_staged_grace_period_formula_and_nmf_cap(): void
    {
        // A15-3 con base 15%: años 1..3 (2024..2026) mantienen 15%, año 4 (2027) inicia 12 cortes iguales hasta año 15 (2038)
        $schedule = new TlcSchedule([
            'hs_code' => '5106100000',
            'country_code' => 'CHN',
            'base_rate' => 15.0,
            'elimination_years' => 15,
            'start_date' => '2024-05-01',
            'reduction_type' => 'staged',
            'tlc_category' => 'A15-3',
            'yearly_rates' => [], // Forzar cálculo por fórmula matemática de respaldo
            'is_active' => true,
        ]);

        $this->assertEqualsWithDelta(15.0, $schedule->getEffectiveRate(2026), 0.01);
        $this->assertEqualsWithDelta(13.75, $schedule->getEffectiveRate(2027), 0.05);
        $this->assertEqualsWithDelta(0.0, $schedule->getEffectiveRate(2038), 0.001);

        // Si COMEX rebajó el arancel general MFN a 0%, activar TLC nunca debe cobrar más de 0%
        $zeroMfnTariff = new TariffCode([
            'hs_code' => '5106100000',
            'base_tariff_rate' => 0.0,
            'is_active' => true,
        ]);
        $zeroMfnTariff->setRelation('tlcSchedules', collect([$schedule]));

        $this->assertEqualsWithDelta(0.0, $zeroMfnTariff->getEffectiveTariffRate('CHN', 2026), 0.001);
    }

    public function test_seeded_database_contains_vii_enmienda_and_verified_compound_rates(): void
    {
        // 1. Display OLED VII Enmienda (8524920010): MFN 5%, TLC China 0%
        $oled = TariffCode::with('tlcSchedules')->where('hs_code', '8524920010')->first();
        $this->assertNotNull($oled, '8524920010 debe existir en tariff_codes tras sincronizar VII Enmienda');
        $this->assertTrue($oled->is_active);
        $this->assertEqualsWithDelta(5.0, (float) $oled->base_tariff_rate, 0.01);
        $this->assertEqualsWithDelta(0.0, $oled->getEffectiveTariffRate('CHN', 2026), 0.01);

        // 2. Neumáticos radiales camión/bus (4011201090): Excluido E, mixto 1% + $0.83/kg
        $radialTire = TariffCode::with('tlcSchedules')->where('hs_code', '4011201090')->first();
        $this->assertNotNull($radialTire);
        $this->assertEqualsWithDelta(1.0, (float) $radialTire->base_tariff_rate, 0.01);
        $this->assertEqualsWithDelta(0.83, (float) $radialTire->specific_tariff_rate, 0.01);
        $this->assertEqualsWithDelta(1.0, $radialTire->getEffectiveTariffRate('CHN', 2026), 0.01);
        $this->assertEqualsWithDelta(0.83, $radialTire->getEffectiveSpecificTariffRate('CHN', 2026), 0.01);

        // 3. Neumáticos no radiales camión/bus (4011209090): TLC China 0808 en 2026 -> 0.82% + $0.68/kg
        $biasTire = TariffCode::with('tlcSchedules')->where('hs_code', '4011209090')->first();
        $this->assertNotNull($biasTire);
        $this->assertEqualsWithDelta(0.82, $biasTire->getEffectiveTariffRate('CHN', 2026), 0.02);
        $this->assertEqualsWithDelta(0.68, $biasTire->getEffectiveSpecificTariffRate('CHN', 2026), 0.02);

        // 4. Excavadoras hidráulicas (8429520090): MFN actual SENAE Live = 0%
        $excavator = TariffCode::where('hs_code', '8429520090')->first();
        $this->assertNotNull($excavator);
        $this->assertEqualsWithDelta(0.0, (float) $excavator->base_tariff_rate, 0.001);
    }
}
