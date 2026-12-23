<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TlcSchedule extends Model
{
    use HasFactory;

    protected $fillable = [
        'hs_code',
        'country_code',
        'base_rate',
        'specific_base_rate',
        'elimination_years',
        'start_date',
        'reduction_type',
        'tlc_category',
        'yearly_rates',
        'specific_yearly_rates',
        'senae_verified_rate',
        'notes',
        'is_active',
    ];

    protected $casts = [
        'base_rate' => 'decimal:4',
        'specific_base_rate' => 'decimal:4',
        'senae_verified_rate' => 'decimal:4',
        'elimination_years' => 'integer',
        'start_date' => 'date',
        'yearly_rates' => 'array',
        'specific_yearly_rates' => 'array',
        'is_active' => 'boolean',
    ];

    public function tariffCode()
    {
        return $this->belongsTo(TariffCode::class, 'hs_code', 'hs_code');
    }

    public function isExcluded(): bool
    {
        return $this->tlc_category === 'E' || $this->reduction_type === 'excluded';
    }

    public function getCalendarYearForKey(string $yearKey): int
    {
        $startYear = $this->start_date ? $this->start_date->year : 2024;
        if (preg_match('/^year_(\d+)$/', $yearKey, $matches)) {
            return $startYear + ((int) $matches[1]) - 1;
        }

        return is_numeric($yearKey) ? (int) $yearKey : $startYear;
    }

    public function getEffectiveRate(int $year): float
    {
        $mfnFallback = $this->relationLoaded('tariffCode') && $this->tariffCode
            ? (float) ($this->tariffCode->base_tariff_rate ?? $this->base_rate)
            : (float) $this->base_rate;

        if (! $this->is_active || $this->isExcluded()) {
            return $mfnFallback;
        }

        $rate = $this->computeScheduledValue(
            $year,
            (float) $this->base_rate,
            is_array($this->yearly_rates) ? $this->yearly_rates : []
        );

        return $this->relationLoaded('tariffCode') && $this->tariffCode
            ? min($mfnFallback, $rate)
            : $rate;
    }

    public function getEffectiveSpecificRate(int $year): float
    {
        $mfnSpecific = $this->relationLoaded('tariffCode') && $this->tariffCode
            ? (float) ($this->tariffCode->specific_tariff_rate ?? $this->specific_base_rate)
            : (float) ($this->specific_base_rate ?? 0.0);

        if (! $this->is_active || $this->isExcluded()) {
            return $mfnSpecific;
        }

        $baseSpecific = (float) ($this->specific_base_rate ?? 0.0);
        if ($baseSpecific <= 0 && $mfnSpecific > 0 && $this->tlc_category !== 'A0' && $this->reduction_type !== 'immediate') {
            $baseSpecific = $mfnSpecific;
        }

        $rate = $this->computeScheduledValue(
            $year,
            $baseSpecific,
            is_array($this->specific_yearly_rates) ? $this->specific_yearly_rates : []
        );

        return $mfnSpecific > 0 ? min($mfnSpecific, $rate) : $rate;
    }

    /**
     * Calcula la tasa del cronograma TLC para un año calendario dado.
     * En el Acuerdo Comercial Ecuador-China (vigente desde 2024-05-01):
     *   Año 1 (year_1) = 2024, Año 2 (year_2) = 2025, Año 3 (year_3) = 2026, ...
     */
    protected function computeScheduledValue(int $year, float $baseValue, array $scheduleMap): float
    {
        if ($baseValue <= 0 && empty($scheduleMap)) {
            return 0.0;
        }

        $startYear = $this->start_date ? $this->start_date->year : 2024;
        $yearsElapsed = $year - $startYear;

        if ($yearsElapsed < 0) {
            return $baseValue;
        }

        if ($this->reduction_type === 'immediate' || $this->tlc_category === 'A0') {
            return 0.0;
        }

        $treatyYearNumber = $yearsElapsed + 1; // 1-indexed (year_1 = 2024)

        if ($this->elimination_years > 0 && $treatyYearNumber >= $this->elimination_years) {
            return 0.0;
        }

        $yearKey = 'year_'.$treatyYearNumber;
        if (array_key_exists($yearKey, $scheduleMap) && $scheduleMap[$yearKey] !== null) {
            return (float) $scheduleMap[$yearKey];
        }

        // Respaldo matemático exacto según categoría Anexo 2 (ej. A5, A10, A15-3, A17-5, A20-3)
        if ($this->tlc_category && preg_match('/^A(\d+)(?:-(\d+))?$/', $this->tlc_category, $m)) {
            $totalYears = (int) $m[1];
            $graceYears = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;

            if ($totalYears <= 0) {
                return 0.0;
            }
            if ($treatyYearNumber <= $graceYears) {
                return $baseValue;
            }
            if ($treatyYearNumber >= $totalYears) {
                return 0.0;
            }

            $reductionSteps = $totalYears - $graceYears;
            $completedCuts = $treatyYearNumber - $graceYears;

            return max(0.0, round($baseValue * ($reductionSteps - $completedCuts) / $reductionSteps, 4));
        }

        if ($this->reduction_type === 'linear' && $this->elimination_years > 0) {
            return max(0.0, round($baseValue * ($this->elimination_years - $treatyYearNumber) / $this->elimination_years, 4));
        }

        return $baseValue;
    }
}
