<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class IceTax extends Model
{
    use HasFactory;

    protected $fillable = [
        'product_category',
        'hs_prefixes',
        'description',
        'taxable_subjects',
        'taxable_event',
        'base_type',
        'specific_base_description',
        'specific_rate_usd',
        'advalorem_rate_percent',
        'exemptions',
        'reductions',
        'benefits',
        'is_active',
    ];

    protected $casts = [
        'hs_prefixes' => 'array',
        'specific_rate_usd' => 'decimal:4',
        'advalorem_rate_percent' => 'decimal:4',
        'is_active' => 'boolean',
    ];

    public function matchesHsCode(string $hsCode): bool
    {
        $clean = preg_replace('/[^0-9]/', '', $hsCode);
        if ($clean === '') {
            return false;
        }

        if (is_array($this->hs_prefixes) && ! empty($this->hs_prefixes)) {
            foreach ($this->hs_prefixes as $prefix) {
                $p = preg_replace('/[^0-9]/', '', (string) $prefix);
                if ($p !== '' && str_starts_with($clean, $p)) {
                    return true;
                }
            }
        }

        return str_contains((string) $this->product_category, substr($clean, 0, 4));
    }

    public function calculateIceAmount(float $baseValue, float $quantity = 1.0, string $unit = 'unit'): float
    {
        if (! $this->is_active) {
            return 0.0;
        }

        $amount = 0.0;

        if ($this->base_type === 'specific' || $this->base_type === 'both') {
            if ($this->specific_rate_usd) {
                $amount += (float) $this->specific_rate_usd * $quantity;
            }
        }

        if ($this->base_type === 'advalorem' || $this->base_type === 'both') {
            if ($this->advalorem_rate_percent) {
                $amount += $baseValue * ((float) $this->advalorem_rate_percent / 100);
            }
        }

        return $amount;
    }
}
