<?php

namespace App\Services;

use App\Models\Calculation;
use App\Models\CalculationItem;
use App\Models\SenaeLiberation;
use App\Models\TariffCode;
use Illuminate\Http\UploadedFile;

class CsvImportService
{
    protected array $requiredColumns = [
        'part_number',
        'description_en',
        'quantity',
        'unit_price_fob',
    ];

    protected array $optionalColumns = [
        'description_es',
        'unit_weight',
        'hs_code',
        'ice_exempt',
        'ice_exempt_reason',
        'iva_exempt',
        'iva_exempt_reason',
        'liberation_code',
        'tpng_code',
        'tariff_exempt',
        'tariff_exempt_reason',
        'profit_margin_percent',
    ];

    public function importFromCsv(UploadedFile $file, Calculation $calculation): array
    {
        $results = [
            'toCreate' => [],
            'toUpdate' => [],
            'toDelete' => [],
            'errors' => [],
            'warnings' => [],
        ];

        try {
            $csvData = $this->parseCsvFile($file);

            if (count($csvData) < 2) {
                throw new \Exception('El archivo CSV está vacío o solo contiene la cabecera.');
            }

            $headers = array_map('strtolower', array_map('trim', $csvData[0]));
            $this->validateCsvHeaders($headers);

            $existingItems = $calculation->items()->get()->keyBy('part_number');
            $csvPartNumbers = [];

            for ($i = 1; $i < count($csvData); $i++) {
                $row = $csvData[$i];
                $rowNumber = $i + 1;

                try {
                    if (count($row) !== count($headers)) {
                        $results['errors'][] = "Fila {$rowNumber}: El número de columnas (".count($row).') no coincide con la cabecera ('.count($headers).').';

                        continue;
                    }

                    $data = array_combine($headers, $row);
                    $partNumber = isset($data['part_number']) ? trim((string) $data['part_number']) : '';

                    if ($partNumber === '') {
                        $results['errors'][] = "Fila {$rowNumber}: El 'part_number' es obligatorio.";

                        continue;
                    }

                    $csvPartNumbers[$partNumber] = true;
                    $data['part_number'] = $partNumber;

                    $itemData = $this->mapCsvDataToItem($data);
                    $newItem = null;
                    $item = null;

                    if (! empty($itemData['_row_warnings'])) {
                        foreach ($itemData['_row_warnings'] as $warn) {
                            $results['warnings'][] = "Fila {$rowNumber}: {$warn}";
                        }
                    }
                    unset($itemData['_row_warnings']);

                    if ($existingItems->has($partNumber)) {
                        $item = $existingItems->get($partNumber);
                        $results['toUpdate'][] = ['item' => $item, 'data' => $itemData];
                    } else {
                        $newItem = new CalculationItem($itemData);
                        $results['toCreate'][] = $newItem;
                    }

                    $currentItem = $item ?? $newItem;
                    if ($currentItem && empty($currentItem->hs_code)) {
                        $suggestion = $this->suggestTariffCode($currentItem);
                        if ($suggestion) {
                            $results['warnings'][] = "Fila {$rowNumber}: Se sugiere el código arancelario {$suggestion['hs_code']} para '{$currentItem->description_en}'";
                        }
                    }
                } catch (\Exception $e) {
                    $results['errors'][] = "Fila {$rowNumber}: ".$e->getMessage();
                }
            }

            $itemsToDelete = $existingItems->filter(function ($item, $partNumber) use ($csvPartNumbers) {
                return ! isset($csvPartNumbers[$partNumber]);
            });

            foreach ($itemsToDelete as $item) {
                $results['toDelete'][] = $item;
            }
        } catch (\Exception $e) {
            $results['errors'][] = "Error general: {$e->getMessage()}";
        }

        return $results;
    }

    protected function parseCsvFile(UploadedFile $file): array
    {
        $content = file_get_contents($file->getPathname());
        if ($content === false) {
            throw new \Exception('No se pudo leer el archivo CSV.');
        }

        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            $content = substr($content, 3);
        }

        $encoding = mb_detect_encoding($content, ['UTF-8', 'ISO-8859-1', 'Windows-1252'], true);
        if ($encoding && $encoding !== 'UTF-8') {
            $content = mb_convert_encoding($content, 'UTF-8', $encoding);
        }

        // Normalizar saltos de línea \r\n y \r solitarios
        $content = str_replace(["\r\n", "\r"], "\n", $content);

        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $csvData = [];
        while (($row = fgetcsv($stream, 0, ',', '"', '')) !== false) {
            if ($row === [null] || empty(array_filter($row, fn ($cell) => trim((string) $cell) !== ''))) {
                continue;
            }
            $csvData[] = $row;
        }
        fclose($stream);

        return $csvData;
    }

    protected function validateCsvHeaders(array $headers): void
    {
        $headers = array_map('strtolower', array_map('trim', $headers));

        foreach ($this->requiredColumns as $required) {
            if (! in_array(strtolower($required), $headers, true)) {
                throw new \Exception("Columna requerida '{$required}' no encontrada en el CSV.");
            }
        }
    }

    protected function mapCsvDataToItem(array $data): array
    {
        $warnings = [];

        if (empty($data['part_number'])) {
            throw new \Exception("'part_number' es requerido.");
        }
        $descriptionEn = trim((string) ($data['description_en'] ?? ''));
        if ($descriptionEn === '') {
            throw new \Exception('Descripción en inglés es requerida.');
        }

        $quantity = $this->parseNumeric($data['quantity'] ?? null);
        $unitPriceFob = $this->parseNumeric($data['unit_price_fob'] ?? null);

        if ($quantity === null || $quantity <= 0) {
            throw new \Exception('Cantidad debe ser mayor a 0.');
        }
        if ($unitPriceFob === null || $unitPriceFob <= 0) {
            throw new \Exception('Precio unitario FOB debe ser mayor a 0.');
        }

        $totalFobValue = $quantity * $unitPriceFob;
        $unitWeight = $this->parseNumeric($data['unit_weight'] ?? null);
        $profitMargin = $this->parseNumeric($data['profit_margin_percent'] ?? null);

        $liberationCode = ! empty($data['liberation_code'])
            ? trim((string) $data['liberation_code'])
            : (! empty($data['tpng_code']) ? trim((string) $data['tpng_code']) : null);

        $senaeLib = null;
        if (! empty($liberationCode)) {
            $senaeLib = SenaeLiberation::where('code', $liberationCode)
                ->where('is_active', true)
                ->first();
        }

        $explicitIva = $this->parseOptionalBoolean($data['iva_exempt'] ?? null);
        $explicitTariff = $this->parseOptionalBoolean($data['tariff_exempt'] ?? null);
        $explicitIce = $this->parseOptionalBoolean($data['ice_exempt'] ?? null);

        $ivaExempt = $explicitIva ?? (
            $senaeLib
                ? (bool) $senaeLib->exempts_iva
                : (! empty($liberationCode) && in_array($liberationCode, ['0672', '0411', '0671', '0673', '0001', '0021'], true))
        );

        $tariffExempt = $explicitTariff ?? (
            $senaeLib
                ? ((bool) $senaeLib->exempts_tariff && (float) $senaeLib->tariff_reduction_percent >= 100.0)
                : (! empty($liberationCode) && in_array($liberationCode, ['0001', '0021'], true))
        );

        $iceExempt = $explicitIce ?? (
            $senaeLib
                ? (bool) $senaeLib->exempts_ice
                : ($liberationCode === '0021')
        );

        $defaultLibBasis = $senaeLib
            ? ("TPNG {$senaeLib->code} - {$senaeLib->description}".($senaeLib->legal_basis ? " ({$senaeLib->legal_basis})" : ''))
            : (! empty($liberationCode) ? "Código Liberatorio SENAE: {$liberationCode}" : null);

        $ivaExemptReason = $this->cleanReason($data['iva_exempt_reason'] ?? null);
        if ($ivaExempt && $ivaExemptReason === null && $defaultLibBasis !== null) {
            $ivaExemptReason = $defaultLibBasis;
        }

        $tariffExemptReason = $this->cleanReason($data['tariff_exempt_reason'] ?? null);
        if ($tariffExempt && $tariffExemptReason === null && $defaultLibBasis !== null) {
            $tariffExemptReason = $defaultLibBasis;
        }

        $iceExemptReason = $this->cleanReason($data['ice_exempt_reason'] ?? null);
        if ($iceExempt && $iceExemptReason === null && $defaultLibBasis !== null) {
            $iceExemptReason = $defaultLibBasis;
        }

        if ($iceExempt && empty($iceExemptReason)) {
            throw new \Exception('Razón de exoneración de ICE es requerida cuando el producto está exento.');
        }

        // Validar y resolver hs_code de forma estricta (solo código hoja nivel 10 activo o equivalente seguro bajo padre de 6 dígitos)
        $cleanedHs = $this->cleanHsCode($data['hs_code'] ?? null);
        $activeTariff = null;

        if ($cleanedHs !== null) {
            $activeTariff = TariffCode::where('hs_code', $cleanedHs)
                ->where('hierarchy_level', 10)
                ->where('is_active', true)
                ->first();

            if (! $activeTariff) {
                $resolved = $this->resolveHsCode($cleanedHs);
                if ($resolved) {
                    $warnings[] = "Código '{$data['hs_code']}' auto-resuelto a '{$resolved['hs_code']}' ({$resolved['description']}) vía {$resolved['strategy']}.";
                    $cleanedHs = $resolved['hs_code'];
                    $activeTariff = $resolved['model'];
                } else {
                    $suggestions = $this->findActiveSuggestionsForInvalidHs($cleanedHs);
                    $sugText = ! empty($suggestions)
                        ? ' Subpartidas activas cercanas: '.implode(', ', $suggestions).'.'
                        : '';
                    throw new \Exception("Código arancelario '{$data['hs_code']}' está derogado o no existe en el Arancel vigente (VII Enmienda) y no puede resolverse sin ambigüedad.{$sugText}");
                }
            }
        }

        if ($activeTariff && (float) $activeTariff->specific_tariff_rate > 0) {
            $specUnit = strtoupper((string) $activeTariff->specific_tariff_unit);
            $isWeightUnit = $specUnit === '' || str_contains($specUnit, 'PESO') || str_contains($specUnit, 'KILO') || $specUnit === 'KG';
            if ($isWeightUnit && ($unitWeight === null || $unitWeight <= 0)) {
                $warnings[] = "La partida '{$cleanedHs}' grava Arancel Específico de USD ".number_format((float) $activeTariff->specific_tariff_rate, 2, '.', '')." por {$activeTariff->specific_tariff_unit}, pero 'unit_weight' está vacío o en 0 kg.";
            }
        }

        return [
            'part_number' => $data['part_number'],
            'description_en' => $descriptionEn,
            'description_es' => isset($data['description_es']) && trim((string) $data['description_es']) !== '' ? trim((string) $data['description_es']) : null,
            'hs_code' => $cleanedHs,
            'ice_exempt' => $iceExempt,
            'ice_exempt_reason' => $iceExemptReason,
            'iva_exempt' => $ivaExempt,
            'iva_exempt_reason' => $ivaExemptReason,
            'liberation_code' => $liberationCode,
            'tariff_exempt' => $tariffExempt,
            'tariff_exempt_reason' => $tariffExemptReason,
            'unit_weight' => $unitWeight,
            'quantity' => $quantity,
            'unit_price_fob' => $unitPriceFob,
            'total_fob_value' => $totalFobValue,
            'cif_value' => $totalFobValue,
            'tariff_rate' => 0,
            'specific_tariff_rate' => 0,
            'specific_tariff_unit' => null,
            'specific_tariff_amount' => 0,
            'tariff_amount' => 0,
            'fodinfa_rate' => 0.5,
            'fodinfa_amount' => 0,
            'ice_rate' => 0,
            'ice_amount' => 0,
            'iva_rate' => 15.0,
            'iva_amount' => 0,
            'total_taxes' => 0,
            'total_cost' => $totalFobValue,
            'unit_cost' => $unitPriceFob,
            'sale_price' => $totalFobValue,
            'unit_sale_price' => $unitPriceFob,
            'profit_margin_percent' => $profitMargin,
            '_row_warnings' => $warnings,
        ];
    }

    protected function parseNumeric(mixed $value): ?float
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }
        $cleaned = str_replace(['$', ' ', ','], '', $str);
        if (! is_numeric($cleaned)) {
            return null;
        }

        return (float) $cleaned;
    }

    protected function parseOptionalBoolean(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        $str = strtolower(trim((string) $value));
        if ($str === '' || $str === 'n/a') {
            return null;
        }
        if (in_array($str, ['1', 'true', 'yes', 'si', 'sí', 's'], true)) {
            return true;
        }
        if (in_array($str, ['0', 'false', 'no', 'n'], true)) {
            return false;
        }

        return filter_var($str, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    protected function cleanReason(mixed $reason): ?string
    {
        if ($reason === null) {
            return null;
        }
        $trimmed = trim((string) $reason);
        if ($trimmed === '' || strtoupper($trimmed) === 'N/A') {
            return null;
        }

        return $trimmed;
    }

    protected function cleanHsCode(?string $hsCode): ?string
    {
        if (empty($hsCode)) {
            return null;
        }

        $cleaned = preg_replace('/[^0-9]/', '', $hsCode);

        if (strlen($cleaned) < 6) {
            return null;
        }

        return substr($cleaned, 0, 10);
    }

    /**
     * Resuelve un código HS únicamente cuando existe equivalencia segura y sin ambigüedad arancelaria
     * dentro de la misma subpartida internacional de 6 dígitos.
     */
    protected function resolveHsCode(string $invalidCode): ?array
    {
        $parent6 = substr($invalidCode, 0, 6);

        // 1. Si el usuario ingresó 8 dígitos (ej. 85364110) y existe un único código activo de 10 dígitos con ese prefijo exacto
        if (strlen($invalidCode) >= 8 && strlen($invalidCode) < 10) {
            $prefixMatches = TariffCode::where('is_active', true)
                ->where('hierarchy_level', 10)
                ->where('hs_code', 'LIKE', $invalidCode.'%')
                ->get();

            if ($prefixMatches->count() === 1) {
                $match = $prefixMatches->first();

                return [
                    'hs_code' => $match->hs_code,
                    'description' => $match->description_es ?: $match->description_en,
                    'strategy' => 'prefijo exacto de 8 dígitos '.$invalidCode,
                    'model' => $match,
                ];
            }
        }

        // 2. Buscar hijos activos bajo el mismo padre de 6 dígitos
        $siblings = TariffCode::where('is_active', true)
            ->where('hierarchy_level', 10)
            ->where('parent_code', $parent6)
            ->get();

        if ($siblings->isEmpty()) {
            return null;
        }

        // Si solo existe un único código activo de 10 dígitos bajo ese padre de 6 dígitos (ej. 84314999 -> 8431490000)
        if ($siblings->count() === 1) {
            $match = $siblings->first();

            return [
                'hs_code' => $match->hs_code,
                'description' => $match->description_es ?: $match->description_en,
                'strategy' => 'única subpartida activa bajo '.$parent6,
                'model' => $match,
            ];
        }

        // Si todos los hermanos activos bajo el mismo padre de 6 dígitos comparten exactamente la misma tasa Ad-Valorem y Específica,
        // permitir resolver al residual "Los demás / Las demás" bajo ese mismo padre de 6 dígitos
        $distinctRates = $siblings->map(fn ($s) => ((float) $s->base_tariff_rate).'|'.((float) $s->specific_tariff_rate))->unique();
        if ($distinctRates->count() === 1) {
            $catchAll = $siblings->first(function ($code) {
                $desc = mb_strtolower($code->description_es.' '.$code->description_en, 'UTF-8');

                return str_contains($desc, 'los demás') || str_contains($desc, 'las demás') || str_contains($desc, 'los demas') || str_contains($desc, 'las demas');
            });

            if ($catchAll) {
                return [
                    'hs_code' => $catchAll->hs_code,
                    'description' => $catchAll->description_es ?: $catchAll->description_en,
                    'strategy' => 'residual con idéntica tasa arancelaria bajo '.$parent6,
                    'model' => $catchAll,
                ];
            }
        }

        return null;
    }

    protected function findActiveSuggestionsForInvalidHs(string $invalidCode): array
    {
        $parent6 = substr($invalidCode, 0, 6);
        $candidates = TariffCode::where('is_active', true)
            ->where('hierarchy_level', 10)
            ->where('hs_code', 'LIKE', $parent6.'%')
            ->limit(5)
            ->get(['hs_code', 'base_tariff_rate']);

        if ($candidates->isEmpty()) {
            $parent4 = substr($invalidCode, 0, 4);
            $candidates = TariffCode::where('is_active', true)
                ->where('hierarchy_level', 10)
                ->where('hs_code', 'LIKE', $parent4.'%')
                ->limit(5)
                ->get(['hs_code', 'base_tariff_rate']);
        }

        return $candidates->map(fn ($c) => "{$c->hs_code} (".number_format((float) $c->base_tariff_rate, 2, '.', '').'%)')->all();
    }

    public function suggestTariffCode(CalculationItem $item): ?array
    {
        $description = strtolower($item->description_en);
        $words = explode(' ', $description);

        $suggestions = TariffCode::where('is_active', true)
            ->where('hierarchy_level', 10)
            ->where(function ($query) use ($words) {
                foreach ($words as $word) {
                    if (strlen($word) > 3) {
                        $query->orWhere('description_en', 'LIKE', "%{$word}%")
                            ->orWhere('description_es', 'LIKE', "%{$word}%");
                    }
                }
            })
            ->limit(5)
            ->get(['hs_code', 'description_en', 'description_es']);

        if ($suggestions->isEmpty() && ! empty($words[0])) {
            $previousItems = CalculationItem::whereNotNull('hs_code')
                ->where('description_en', 'LIKE', "%{$words[0]}%")
                ->limit(3)
                ->get(['hs_code', 'description_en']);

            if ($previousItems->isNotEmpty()) {
                $hsCode = $previousItems->first()->hs_code;
                $tariffCode = TariffCode::where('hs_code', $hsCode)->where('is_active', true)->first();

                if ($tariffCode) {
                    return [
                        'hs_code' => $tariffCode->hs_code,
                        'description' => $tariffCode->description_es ?: $tariffCode->description_en,
                        'source' => 'previous_calculations',
                    ];
                }
            }
        }

        if ($suggestions->isNotEmpty()) {
            $best = $suggestions->first();

            return [
                'hs_code' => $best->hs_code,
                'description' => $best->description_es ?: $best->description_en,
                'source' => 'database_match',
            ];
        }

        return null;
    }
}
