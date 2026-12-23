<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TariffCode extends Model
{
    use HasFactory;

    protected $fillable = [
        'hs_code',
        'description_en',
        'description_es',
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
    ];

    protected $casts = [
        'base_tariff_rate' => 'decimal:4',
        'specific_tariff_rate' => 'decimal:4',
        'iva_rate' => 'decimal:4',
        'fodinfa_rate' => 'decimal:4',
        'ice_rate' => 'decimal:4',
        'has_ice' => 'boolean',
        'is_active' => 'boolean',
        'hierarchy_level' => 'integer',
        'order_number' => 'integer',
    ];

    public function tlcSchedules()
    {
        return $this->hasMany(TlcSchedule::class, 'hs_code', 'hs_code');
    }

    public function calculationItems()
    {
        return $this->hasMany(CalculationItem::class, 'hs_code', 'hs_code');
    }

    public function getRouteKeyName()
    {
        return 'hs_code';
    }

    public function getEffectiveTariffRate(string $countryCode = 'CHN', ?int $year = null): float
    {
        $year = $year ?? (int) date('Y');
        $mfnRate = (float) ($this->base_tariff_rate ?? 0.0);

        $tlcSchedule = $this->findActiveTlcSchedule($countryCode);

        if (! $tlcSchedule) {
            return $mfnRate;
        }

        $tlcSchedule->setRelation('tariffCode', $this);
        $tlcRate = $tlcSchedule->getEffectiveRate($year);

        return min($mfnRate, $tlcRate);
    }

    public function getEffectiveSpecificTariffRate(string $countryCode = 'CHN', ?int $year = null): float
    {
        $year = $year ?? (int) date('Y');
        $mfnSpecific = (float) ($this->specific_tariff_rate ?? 0.0);

        if ($mfnSpecific <= 0) {
            return 0.0;
        }

        $tlcSchedule = $this->findActiveTlcSchedule($countryCode);

        if (! $tlcSchedule) {
            return $mfnSpecific;
        }

        $tlcSchedule->setRelation('tariffCode', $this);
        $tlcSpecific = $tlcSchedule->getEffectiveSpecificRate($year);

        return min($mfnSpecific, $tlcSpecific);
    }

    public function hasSpecificTariff(): bool
    {
        return (float) ($this->specific_tariff_rate ?? 0) > 0;
    }

    protected function findActiveTlcSchedule(string $countryCode): ?TlcSchedule
    {
        if ($this->relationLoaded('tlcSchedules')) {
            return $this->tlcSchedules
                ->where('country_code', $countryCode)
                ->where('is_active', true)
                ->first();
        }

        return $this->tlcSchedules()
            ->where('country_code', $countryCode)
            ->where('is_active', true)
            ->first();
    }
}
