<?php

namespace App\Services;

use App\Models\TariffCode;
use App\Models\TlcSchedule;
use GuzzleHttp\Client;
use GuzzleHttp\Pool;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Support\Facades\DB;

class SenaeArancelSyncService
{
    public const SENAE_BASE_URL = 'https://mesadeservicios.aduana.gob.ec/arancel/rest/data';

    public const TLC_CHINA_START_DATE = '2024-05-01';

    public const TLC_CHINA_START_YEAR = 2024;

    protected Client $client;

    public function __construct(?array $clientOverrides = null)
    {
        $this->client = new Client(array_merge([
            'base_uri' => self::SENAE_BASE_URL.'/',
            'timeout' => 25,
            'connect_timeout' => 10,
            'verify' => false,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => 'TaxImportEC-SenaeSync/2.0',
                'Connection' => 'keep-alive',
            ],
            'curl' => [
                \CURLOPT_TCP_KEEPALIVE => 1,
            ],
        ], $clientOverrides ?? []));
    }

    public function setClient(Client $client): self
    {
        $this->client = $client;

        return $this;
    }

    /**
     * Sincroniza nomenclatura VII Enmienda, tributos MFN (Ad-Valorem, Específico, IVA, FODINFA, ICE)
     * y preferencias TLC China (cod_lib = 0808) contra SENAE Live.
     *
     * @param  array<int, string>  $chapters  Lista opcional de capítulos de 2 dígitos ('01'..'98')
     */
    public function sync(
        array $chapters = [],
        bool $syncTlc = true,
        bool $dryRun = false,
        int $concurrency = 20,
        ?callable $onProgress = null
    ): array {
        $targetChapters = $this->normalizeChapters($chapters);
        $progress = $onProgress ?? static function (string $msg): void {};

        $progress('Fase 1/3: Descargando árbol de subpartidas VII Enmienda desde SENAE Live ('.count($targetChapters).' capítulos)...');

        $headers4 = [];
        $headers6 = [];
        $activeLeaves = [];
        $closedCodes = [];

        foreach ($targetChapters as $ch) {
            if ($ch === '77') {
                continue; // Reservado en el Sistema Armonizado
            }

            $rows = $this->postWithRetry('subpartidas', ['codigo_subpartida' => $ch]);
            foreach ($rows as $row) {
                $code = trim((string) ($row['codigo_subpartida'] ?? ''));
                if (strlen($code) !== 10 || ! ctype_digit($code)) {
                    continue;
                }

                // Ignorar fila raíz de capítulo XX00000000
                if (substr($code, 2) === '00000000') {
                    continue;
                }

                $isClosed = ! empty($row['fecha_fin_vigencia']);
                $unit = ! empty($row['unidades_fisicas']) ? trim((string) $row['unidades_fisicas']) : null;
                $desc = $this->cleanDescription((string) ($row['descripcion_elemento'] ?? ''));

                if ($isClosed) {
                    if ($unit !== null) {
                        $closedCodes[$code] = $desc ?: "Partida cerrada {$code}";
                    }

                    continue;
                }

                if ($unit !== null) {
                    // Hoja declarable de 10 dígitos; preferir suplementario 0000 (o el menor suplementario general activo)
                    $comp = trim((string) ($row['codigo_complementario'] ?? '0000')) ?: '0000';
                    $supl = trim((string) ($row['codigo_suplementario'] ?? '0000')) ?: '0000';

                    if (! isset($activeLeaves[$code]) || strcmp($supl, $activeLeaves[$code]['supl']) < 0) {
                        $activeLeaves[$code] = [
                            'hs_code' => $code,
                            'comp' => $comp,
                            'supl' => $supl,
                            'description_es' => $desc ?: "Subpartida {$code}",
                            'unit' => substr($unit, 0, 40),
                        ];
                    }
                } else {
                    // Encabezado jerárquico (4 o 6 dígitos)
                    if (substr($code, 4, 6) === '000000') {
                        $h4 = substr($code, 0, 4);
                        if (! isset($headers4[$h4]) || ($desc !== '' && $headers4[$h4] === '')) {
                            $headers4[$h4] = $desc ?: "Partida {$h4}";
                        }
                    } elseif (substr($code, 6, 4) === '0000') {
                        $h6 = substr($code, 0, 6);
                        if (! isset($headers6[$h6]) || ($desc !== '' && $headers6[$h6] === '')) {
                            $headers6[$h6] = $desc ?: "Subpartida {$h6}";
                        }
                    }
                }
            }
        }

        // Asegurar que toda hoja de 10 dígitos tenga padres 4 y 6 consistentes
        ksort($activeLeaves);
        foreach ($activeLeaves as $code => $leaf) {
            $h4 = substr($code, 0, 4);
            $h6 = substr($code, 0, 6);
            if (! isset($headers4[$h4])) {
                $headers4[$h4] = $leaf['description_es'];
            }
            if (! isset($headers6[$h6])) {
                $headers6[$h6] = $leaf['description_es'];
            }
        }
        ksort($headers4);
        ksort($headers6);

        $leafKeys = array_keys($activeLeaves);
        $progress('  -> Hojas activas detectadas: '.count($leafKeys).' | Encabezados N4: '.count($headers4).' | N6: '.count($headers6));

        // Fase 2: Descarga concurrente de tributos fijos MFN (Ad-Valorem, Específico, IVA, FODINFA, ICE)
        $progress('Fase 2/3: Consultando tributos vigentes MFN en SENAE Live (concurrencia='.$concurrency.')...');
        $tributosMap = $this->fetchEndpointPool('tributos', $activeLeaves, $concurrency, $progress);

        // Fase 3: Descarga concurrente de liberaciones / preferencias TLC China (cod_lib = 0808)
        $liberacionesMap = [];
        if ($syncTlc) {
            $progress('Fase 3/3: Consultando preferencias oficiales TLC China (cod_lib=0808) en SENAE Live...');
            $liberacionesMap = $this->fetchEndpointPool('liberaciones', $activeLeaves, $concurrency, $progress);
        }

        // Cargar estado previo en BD para auditoría y herencia de categorías Anexo 2
        $existingTariffs = TariffCode::query()
            ->get(['hs_code', 'base_tariff_rate', 'specific_tariff_rate', 'is_active', 'description_en', 'description_es'])
            ->keyBy('hs_code');

        $existingTlc = TlcSchedule::where('country_code', 'CHN')
            ->get(['hs_code', 'base_rate', 'tlc_category', 'yearly_rates'])
            ->keyBy('hs_code');

        $annex2Fallback = $this->loadAnnex2ReferenceMap();
        $prefixTlcCategory = $this->buildPrefixCategoryIndex($existingTlc, $annex2Fallback);

        $audit = [
            'timestamp' => now()->toIso8601String(),
            'chapters_synced' => $targetChapters,
            'dry_run' => $dryRun,
            'counts' => [
                'level_4' => count($headers4),
                'level_6' => count($headers6),
                'level_10_active' => count($activeLeaves),
                'closed_marked_inactive' => 0,
                'new_codes_added' => 0,
                'mfn_rate_updated' => 0,
                'specific_tariffs_loaded' => 0,
                'ice_codes_detected' => 0,
                'tlc_schedules_upserted' => 0,
                'tlc_excluded_count' => 0,
                'tlc_senae_0808_matched' => 0,
            ],
            'sample_mfn_corrections' => [],
            'sample_specific_tariffs' => [],
            'sample_new_vii_enmienda' => [],
            'sample_tlc_corrections' => [],
        ];

        $now = now();
        $upsertTariffRows = [];

        foreach ($headers4 as $h4 => $desc) {
            $prev = $existingTariffs->get($h4);
            $upsertTariffRows[] = [
                'hs_code' => $h4,
                'description_es' => $desc,
                'description_en' => ($prev && $prev->description_en && $prev->description_en !== $prev->description_es) ? $prev->description_en : $desc,
                'base_tariff_rate' => null,
                'specific_tariff_rate' => 0,
                'specific_tariff_unit' => null,
                'iva_rate' => 15.0,
                'fodinfa_rate' => 0.5,
                'unit' => null,
                'has_ice' => false,
                'ice_rate' => null,
                'is_active' => true,
                'hierarchy_level' => 4,
                'parent_code' => null,
                'order_number' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach ($headers6 as $h6 => $desc) {
            $prev = $existingTariffs->get($h6);
            $upsertTariffRows[] = [
                'hs_code' => $h6,
                'description_es' => $desc,
                'description_en' => ($prev && $prev->description_en && $prev->description_en !== $prev->description_es) ? $prev->description_en : $desc,
                'base_tariff_rate' => null,
                'specific_tariff_rate' => 0,
                'specific_tariff_unit' => null,
                'iva_rate' => 15.0,
                'fodinfa_rate' => 0.5,
                'unit' => null,
                'has_ice' => false,
                'ice_rate' => null,
                'is_active' => true,
                'hierarchy_level' => 6,
                'parent_code' => substr($h6, 0, 4),
                'order_number' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $orderCounter = 1;
        $upsertTlcRows = [];
        $currentTreatyYear = max(1, ((int) date('Y')) - self::TLC_CHINA_START_YEAR + 1); // 2026 -> 3

        foreach ($activeLeaves as $code => $leaf) {
            $parsedTax = $this->parseSenaeTributos($tributosMap[$code] ?? [], $leaf['unit']);
            $prev = $existingTariffs->get($code);

            if (! $prev) {
                $audit['counts']['new_codes_added']++;
                if (count($audit['sample_new_vii_enmienda']) < 25) {
                    $audit['sample_new_vii_enmienda'][] = [
                        'hs_code' => $code,
                        'description_es' => $leaf['description_es'],
                        'ad_valorem' => $parsedTax['ad_valorem'],
                        'specific' => $parsedTax['specific_rate'],
                    ];
                }
            } elseif ($prev->base_tariff_rate !== null && abs((float) $prev->base_tariff_rate - $parsedTax['ad_valorem']) > 0.001) {
                $audit['counts']['mfn_rate_updated']++;
                if (count($audit['sample_mfn_corrections']) < 40) {
                    $audit['sample_mfn_corrections'][] = [
                        'hs_code' => $code,
                        'old_rate' => (float) $prev->base_tariff_rate,
                        'new_senae_rate' => $parsedTax['ad_valorem'],
                    ];
                }
            }

            if ($parsedTax['specific_rate'] > 0) {
                $audit['counts']['specific_tariffs_loaded']++;
                if (count($audit['sample_specific_tariffs']) < 25) {
                    $audit['sample_specific_tariffs'][] = [
                        'hs_code' => $code,
                        'ad_valorem' => $parsedTax['ad_valorem'],
                        'specific_rate' => $parsedTax['specific_rate'],
                        'specific_unit' => $parsedTax['specific_unit'],
                    ];
                }
            }

            if ($parsedTax['has_ice']) {
                $audit['counts']['ice_codes_detected']++;
            }

            $upsertTariffRows[] = [
                'hs_code' => $code,
                'description_es' => $leaf['description_es'],
                'description_en' => ($prev && $prev->description_en && $prev->description_en !== $prev->description_es) ? $prev->description_en : $leaf['description_es'],
                'base_tariff_rate' => $parsedTax['ad_valorem'],
                'specific_tariff_rate' => $parsedTax['specific_rate'],
                'specific_tariff_unit' => $parsedTax['specific_unit'],
                'iva_rate' => $parsedTax['iva_rate'],
                'fodinfa_rate' => $parsedTax['fodinfa_rate'],
                'unit' => $leaf['unit'],
                'has_ice' => $parsedTax['has_ice'],
                'ice_rate' => $parsedTax['ice_rate'],
                'is_active' => true,
                'hierarchy_level' => 10,
                'parent_code' => substr($code, 0, 6),
                'order_number' => $orderCounter++,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($syncTlc) {
                $existingTlcEntry = $existingTlc->get($code);
                $annex2Entry = $annex2Fallback[$code] ?? null;

                $tlcRow = $this->buildVerifiedTlcScheduleRow(
                    $code,
                    $parsedTax,
                    $liberacionesMap[$code] ?? [],
                    $existingTlcEntry,
                    $annex2Entry,
                    $prefixTlcCategory,
                    $currentTreatyYear,
                    $now
                );

                if ($tlcRow['tlc_category'] === 'E') {
                    $audit['counts']['tlc_excluded_count']++;
                }
                if ($tlcRow['senae_verified_rate'] !== null) {
                    $audit['counts']['tlc_senae_0808_matched']++;
                }

                $prevTlc = $existingTlc->get($code);
                if ($prevTlc && (abs((float) $prevTlc->base_rate - $tlcRow['base_rate']) > 0.01 || $prevTlc->tlc_category !== $tlcRow['tlc_category'])) {
                    if (count($audit['sample_tlc_corrections']) < 30) {
                        $audit['sample_tlc_corrections'][] = [
                            'hs_code' => $code,
                            'old_cat' => $prevTlc->tlc_category,
                            'new_cat' => $tlcRow['tlc_category'],
                            'old_base' => (float) $prevTlc->base_rate,
                            'new_base' => $tlcRow['base_rate'],
                            'specific_base' => $tlcRow['specific_base_rate'],
                            'senae_2026_adv' => $tlcRow['senae_verified_rate'],
                        ];
                    }
                }

                $upsertTlcRows[] = $tlcRow;
            }
        }

        // Identificar códigos que estaban activos en BD en los capítulos sincronizados pero ya fueron cerrados en SENAE
        $codesToDeactivate = [];
        foreach ($existingTariffs as $hs => $model) {
            if (! $model->is_active) {
                continue;
            }
            $ch = substr($hs, 0, 2);
            if (! in_array($ch, $targetChapters, true)) {
                continue;
            }
            $stillActive = (strlen($hs) === 10 && isset($activeLeaves[$hs]))
                || (strlen($hs) === 6 && isset($headers6[$hs]))
                || (strlen($hs) === 4 && isset($headers4[$hs]));
            if (! $stillActive) {
                $codesToDeactivate[] = $hs;
            }
        }
        $audit['counts']['closed_marked_inactive'] = count($codesToDeactivate);
        $audit['counts']['tlc_schedules_upserted'] = count($upsertTlcRows);

        if (! $dryRun) {
            DB::transaction(function () use ($upsertTariffRows, $upsertTlcRows, $codesToDeactivate, $syncTlc, $targetChapters) {
                foreach (array_chunk($upsertTariffRows, 500) as $chunk) {
                    DB::table('tariff_codes')->upsert(
                        $chunk,
                        ['hs_code'],
                        [
                            'description_es',
                            'description_en',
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
                            'updated_at',
                        ]
                    );
                }

                if (! empty($codesToDeactivate)) {
                    foreach (array_chunk($codesToDeactivate, 500) as $chunk) {
                        TariffCode::whereIn('hs_code', $chunk)->update(['is_active' => false]);
                    }
                }

                if ($syncTlc && ! empty($upsertTlcRows)) {
                    $placeholders = implode(',', array_fill(0, count($targetChapters), '?'));
                    TlcSchedule::where('country_code', 'CHN')
                        ->whereRaw("SUBSTRING(hs_code, 1, 2) IN ({$placeholders})", $targetChapters)
                        ->delete();

                    foreach (array_chunk($upsertTlcRows, 500) as $chunk) {
                        DB::table('tlc_schedules')->insert($chunk);
                    }
                }
            });
        }

        $reportDir = storage_path('app');
        if (! is_dir($reportDir)) {
            mkdir($reportDir, 0755, true);
        }
        file_put_contents(
            $reportDir.'/senae_tlc_audit_report.json',
            json_encode($audit, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
        );

        return $audit;
    }

    /**
     * Exporta el estado actual verificado de la base de datos a TariffCodeSeeder.php y TlcScheduleSeeder.php
     * respaldados por archivos JSONL en streaming por bloques de 500 filas (< 25 MB RAM incluso con memory_limit=128M).
     */
    public function exportSeedersToDisk(): array
    {
        $dataDir = database_path('seeders/data');
        if (! is_dir($dataDir)) {
            mkdir($dataDir, 0755, true);
        }

        $tariffJsonlPath = $dataDir.'/tariff_codes.jsonl';
        $tlcJsonlPath = $dataDir.'/tlc_schedules.jsonl';
        $tariffPath = database_path('seeders/TariffCodeSeeder.php');
        $tlcPath = database_path('seeders/TlcScheduleSeeder.php');

        $tariffCount = 0;
        $fpTariffData = fopen($tariffJsonlPath, 'w');
        TariffCode::orderBy('hierarchy_level')
            ->orderBy('hs_code')
            ->chunk(1000, function ($tariffs) use ($fpTariffData, &$tariffCount) {
                foreach ($tariffs as $t) {
                    $row = [
                        'hs_code' => (string) $t->hs_code,
                        'description_es' => (string) $t->description_es,
                        'description_en' => (string) $t->description_en,
                        'base_tariff_rate' => $t->base_tariff_rate !== null ? (float) $t->base_tariff_rate : null,
                        'specific_tariff_rate' => (float) ($t->specific_tariff_rate ?? 0),
                        'specific_tariff_unit' => $t->specific_tariff_unit,
                        'iva_rate' => (float) ($t->iva_rate ?? 15.0),
                        'fodinfa_rate' => (float) ($t->fodinfa_rate ?? 0.5),
                        'unit' => $t->unit,
                        'has_ice' => (bool) $t->has_ice,
                        'ice_rate' => $t->ice_rate !== null ? (float) $t->ice_rate : null,
                        'is_active' => (bool) $t->is_active,
                        'hierarchy_level' => (int) ($t->hierarchy_level ?? 10),
                        'parent_code' => $t->parent_code,
                        'order_number' => $t->order_number !== null ? (int) $t->order_number : null,
                    ];
                    fwrite($fpTariffData, json_encode($row, JSON_UNESCAPED_UNICODE)."\n");
                    $tariffCount++;
                }
            });
        fclose($fpTariffData);

        $tariffSeederPhp = <<<'PHP'
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TariffCodeSeeder extends Seeder
{
    public function run(): void
    {
        Log::info('Starting TariffCodeSeeder synchronized with SENAE Live (VII Enmienda)');

        $path = database_path('seeders/data/tariff_codes.jsonl');
        if (! is_file($path)) {
            throw new \RuntimeException("Archivo de datos arancelarios no encontrado: {$path}");
        }

        $now = now();
        $handle = fopen($path, 'r');
        $batch = [];

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row)) {
                continue;
            }
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            $batch[] = $row;

            if (count($batch) >= 500) {
                $this->upsertBatch($batch);
                $batch = [];
            }
        }

        if (! empty($batch)) {
            $this->upsertBatch($batch);
        }

        fclose($handle);
    }

    protected function upsertBatch(array $batch): void
    {
        DB::table('tariff_codes')->upsert(
            $batch,
            ['hs_code'],
            [
                'description_es',
                'description_en',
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
                'updated_at',
            ]
        );
    }
}
PHP;
        file_put_contents($tariffPath, $tariffSeederPhp."\n");

        $tlcCount = 0;
        $fpTlcData = fopen($tlcJsonlPath, 'w');
        TlcSchedule::orderBy('hs_code')
            ->orderBy('country_code')
            ->chunk(1000, function ($schedules) use ($fpTlcData, &$tlcCount) {
                foreach ($schedules as $s) {
                    $row = [
                        'hs_code' => (string) $s->hs_code,
                        'country_code' => (string) $s->country_code,
                        'base_rate' => (float) $s->base_rate,
                        'specific_base_rate' => (float) ($s->specific_base_rate ?? 0),
                        'elimination_years' => (int) $s->elimination_years,
                        'start_date' => $s->start_date ? $s->start_date->format('Y-m-d') : self::TLC_CHINA_START_DATE,
                        'reduction_type' => (string) $s->reduction_type,
                        'tlc_category' => $s->tlc_category,
                        'yearly_rates' => $s->yearly_rates ?? [],
                        'specific_yearly_rates' => $s->specific_yearly_rates,
                        'senae_verified_rate' => $s->senae_verified_rate !== null ? (float) $s->senae_verified_rate : null,
                        'notes' => $s->notes,
                        'is_active' => (bool) $s->is_active,
                    ];
                    fwrite($fpTlcData, json_encode($row, JSON_UNESCAPED_UNICODE)."\n");
                    $tlcCount++;
                }
            });
        fclose($fpTlcData);

        $tlcSeederPhp = <<<'PHP'
<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TlcScheduleSeeder extends Seeder
{
    public function run(): void
    {
        Log::info('Starting TlcScheduleSeeder verified with SENAE Live 0808');

        $path = database_path('seeders/data/tlc_schedules.jsonl');
        if (! is_file($path)) {
            throw new \RuntimeException("Archivo de datos TLC no encontrado: {$path}");
        }

        $now = now();
        $handle = fopen($path, 'r');
        $batch = [];

        DB::table('tlc_schedules')->where('country_code', 'CHN')->delete();

        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $row = json_decode($line, true);
            if (! is_array($row)) {
                continue;
            }
            $row['yearly_rates'] = json_encode($row['yearly_rates'] ?? []);
            $row['specific_yearly_rates'] = $row['specific_yearly_rates'] !== null
                ? json_encode($row['specific_yearly_rates'])
                : null;
            $row['created_at'] = $now;
            $row['updated_at'] = $now;
            $batch[] = $row;

            if (count($batch) >= 500) {
                DB::table('tlc_schedules')->insert($batch);
                $batch = [];
            }
        }

        if (! empty($batch)) {
            DB::table('tlc_schedules')->insert($batch);
        }

        fclose($handle);
    }
}
PHP;
        file_put_contents($tlcPath, $tlcSeederPhp."\n");

        return [
            'tariff_codes_exported' => $tariffCount,
            'tlc_schedules_exported' => $tlcCount,
            'tariff_seeder_path' => $tariffPath,
            'tlc_seeder_path' => $tlcPath,
        ];
    }

    /**
     * Construye y verifica matemáticamente una fila de cronograma TLC China cruzando Anexo 2 + SENAE Live 0808.
     */
    public function buildVerifiedTlcScheduleRow(
        string $hsCode,
        array $parsedTax,
        array $senaeLiberaciones,
        ?TlcSchedule $existing,
        ?array $annex2Entry,
        array $prefixCategoryIndex,
        int $currentTreatyYear,
        $now
    ): array {
        $mfnAdv = (float) $parsedTax['ad_valorem'];
        $mfnSpec = (float) $parsedTax['specific_rate'];

        // 1. Extraer preferencia oficial 0808 CHINA de SENAE Live si existe
        $china0808Adv = null;
        $china0808Spec = null;

        foreach ($senaeLiberaciones as $lib) {
            $codLib = trim((string) ($lib['cod_lib'] ?? ''));
            $pais = strtoupper(trim((string) ($lib['cod_pais_origen'] ?? '')));
            if ($codLib !== '0808' || $pais !== 'CHINA') {
                continue;
            }

            $trib = strtoupper(trim((string) ($lib['descrip_tributo'] ?? '')));
            $forma = strtoupper(trim((string) ($lib['form_afect_trib'] ?? 'REEMPLAZO')));
            $val = (float) ($lib['val_afect_trib'] ?? 0.0);

            if ($trib === 'ARANCEL ADVALOREM') {
                $china0808Adv = $forma === 'REBAJA' ? max(0.0, round($mfnAdv * (1 - $val / 100), 4)) : $val;
            } elseif ($trib === 'ARANCEL ESPECIFICO') {
                $china0808Spec = $forma === 'REBAJA' ? max(0.0, round($mfnSpec * (1 - $val / 100), 4)) : $val;
            }
        }

        $hasChina0808 = ($china0808Adv !== null || $china0808Spec !== null);

        // 2. Determinar categoría base heredada del Anexo 2 (código exacto o prefijo 8/6 dígitos para aperturas VII Enmienda)
        $inheritedCat = $existing?->tlc_category
            ?? ($annex2Entry['tlc_category'] ?? null)
            ?? ($prefixCategoryIndex[substr($hsCode, 0, 8)] ?? null)
            ?? ($prefixCategoryIndex[substr($hsCode, 0, 6)] ?? null);

        $category = $inheritedCat;

        if ($hasChina0808) {
            // Si en el año 3 (2026) SENAE 0808 ya reporta 0% tanto en Ad-Valorem como en Específico, es A0
            $effAdv = $china0808Adv ?? $mfnAdv;
            $effSpec = $china0808Spec ?? $mfnSpec;

            if ($effAdv <= 0.0001 && $effSpec <= 0.0001) {
                if (! $category || $category === 'E') {
                    $category = 'A0';
                }
            } elseif (! $category || $category === 'E' || $category === 'A0') {
                // Inferir categoría gradual exacta a partir de la relación (tasa 0808 / tasa base MFN) en el año actual del tratado
                $category = $this->inferGradualCategoryFromLiveRate($mfnAdv, $effAdv, $mfnSpec, $effSpec, $currentTreatyYear);
            }
        } else {
            // No hay registro 0808 activo en SENAE Live para este año
            if ($mfnAdv <= 0.0001 && $mfnSpec <= 0.0001) {
                $category = $category && $category !== 'E' ? $category : 'A0';
            } elseif ($category && $this->isCategoryInGracePeriod($category, $currentTreatyYear)) {
                // Categorías con período de gracia (ej. A17-3, A15-5, A20-3) donde en 2026 (Año 3) aún no inicia rebaja
                $category = $category;
            } else {
                // Partida gravada sin preferencia 0808 en SENAE Ecuapass -> Excluida (Categoría E)
                $category = 'E';
            }
        }

        // 3. Determinar tasas base del cronograma (reparando el truncamiento a 0% que hizo el parser PDF en mixtos/específicos)
        $historicalBase = $existing ? (float) $existing->base_rate : (float) ($annex2Entry['base_rate'] ?? 0.0);
        $baseAdv = $mfnAdv;
        if ($historicalBase > $baseAdv && $mfnSpec <= 0) {
            // Si COMEX redujo temporalmente MFN por debajo de la tasa base negociada en 2021, mantenemos la base histórica del cronograma
            // (TlcSchedule::getEffectiveRate aplica min(MFN, TLC) automáticamente)
            $baseAdv = $historicalBase;
        }

        // Si SENAE 0808 reporta una tasa mayor que baseAdv (caso raro donde base negociada > MFN actual), ajustar base para consistencia
        if ($china0808Adv !== null && $category !== 'E' && $category !== 'A0') {
            $impliedBase = $this->implyBaseFromCategory($china0808Adv, $category, $currentTreatyYear);
            if ($impliedBase !== null && $baseAdv <= 0.0001 && $impliedBase > 0) {
                $baseAdv = $impliedBase;
            }
        }

        $baseSpec = $mfnSpec;

        // 4. Construir parámetros y cronogramas matemáticos de 20 años (2024..2043)
        [$elimYears, $reductionType] = $this->mapCategoryMeta($category);

        if ($category === 'E') {
            $yearlyAdv = [];
            $yearlySpec = null;
        } else {
            $yearlyAdv = $this->generate20YearSchedule($baseAdv, $category);
            if ($china0808Adv !== null && isset($yearlyAdv["year_{$currentTreatyYear}"])) {
                $yearlyAdv["year_{$currentTreatyYear}"] = round($china0808Adv, 4);
            }

            if ($baseSpec > 0 || $china0808Spec !== null) {
                $yearlySpec = $this->generate20YearSchedule($baseSpec, $category);
                if ($china0808Spec !== null && isset($yearlySpec["year_{$currentTreatyYear}"])) {
                    $yearlySpec["year_{$currentTreatyYear}"] = round($china0808Spec, 4);
                }
            } else {
                $yearlySpec = null;
            }
        }

        return [
            'hs_code' => $hsCode,
            'country_code' => 'CHN',
            'base_rate' => round($baseAdv, 4),
            'specific_base_rate' => round($baseSpec, 4),
            'elimination_years' => $elimYears,
            'start_date' => self::TLC_CHINA_START_DATE,
            'reduction_type' => $reductionType,
            'tlc_category' => $category,
            'yearly_rates' => json_encode($yearlyAdv),
            'specific_yearly_rates' => $yearlySpec !== null ? json_encode($yearlySpec) : null,
            'senae_verified_rate' => $china0808Adv !== null ? round($china0808Adv, 4) : null,
            'notes' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /**
     * Genera los 20 años (year_1..year_20) exactos según fórmula del Anexo 2 del TLC Ecuador-China.
     */
    public function generate20YearSchedule(float $baseValue, string $category): array
    {
        $rates = [];
        if ($category === 'A0' || $baseValue <= 0) {
            for ($y = 1; $y <= 20; $y++) {
                $rates["year_{$y}"] = 0.0;
            }

            return $rates;
        }

        if (! preg_match('/^A(\d+)(?:-(\d+))?$/', $category, $m)) {
            for ($y = 1; $y <= 20; $y++) {
                $rates["year_{$y}"] = round($baseValue, 2);
            }

            return $rates;
        }

        $totalYears = (int) $m[1];
        $graceYears = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        $steps = max(1, $totalYears - $graceYears);

        for ($y = 1; $y <= 20; $y++) {
            if ($y <= $graceYears) {
                $rates["year_{$y}"] = round($baseValue, 2);
            } elseif ($y >= $totalYears) {
                $rates["year_{$y}"] = 0.0;
            } else {
                $cuts = $y - $graceYears;
                $rates["year_{$y}"] = round($baseValue * ($steps - $cuts) / $steps, 2);
            }
        }

        return $rates;
    }

    public function mapCategoryMeta(string $category): array
    {
        if ($category === 'E') {
            return [0, 'excluded'];
        }
        if ($category === 'A0') {
            return [0, 'immediate'];
        }
        if (preg_match('/^A(\d+)-(\d+)$/', $category, $m)) {
            return [(int) $m[1], 'staged'];
        }
        if (preg_match('/^A(\d+)$/', $category, $m)) {
            return [(int) $m[1], 'linear'];
        }

        return [0, 'excluded'];
    }

    protected function isCategoryInGracePeriod(string $category, int $treatyYear): bool
    {
        if (preg_match('/^A(\d+)-(\d+)$/', $category, $m)) {
            return $treatyYear <= (int) $m[2];
        }

        return false;
    }

    protected function inferGradualCategoryFromLiveRate(
        float $mfnAdv,
        float $liveAdv,
        float $mfnSpec,
        float $liveSpec,
        int $treatyYear
    ): string {
        $base = $mfnAdv > 0 ? $mfnAdv : $mfnSpec;
        $live = $mfnAdv > 0 ? $liveAdv : $liveSpec;

        if ($base <= 0 || $live <= 0) {
            return 'A0';
        }
        if (abs($live - $base) < 0.01) {
            return 'A15-3';
        }

        $candidates = ['A5', 'A10', 'A15', 'A17', 'A20'];
        $bestCat = 'A10';
        $bestDiff = PHP_FLOAT_MAX;

        foreach ($candidates as $cat) {
            $n = (int) substr($cat, 1);
            $expected = $treatyYear >= $n ? 0.0 : ($base * ($n - $treatyYear) / $n);
            $diff = abs($expected - $live);
            if ($diff < $bestDiff) {
                $bestDiff = $diff;
                $bestCat = $cat;
            }
        }

        return $bestCat;
    }

    protected function implyBaseFromCategory(float $liveRate, string $category, int $treatyYear): ?float
    {
        if (! preg_match('/^A(\d+)(?:-(\d+))?$/', $category, $m)) {
            return null;
        }
        $total = (int) $m[1];
        $grace = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        if ($treatyYear <= $grace) {
            return $liveRate;
        }
        if ($treatyYear >= $total) {
            return null;
        }
        $steps = $total - $grace;
        $cuts = $treatyYear - $grace;

        return round($liveRate * $steps / ($steps - $cuts), 2);
    }

    protected function parseSenaeTributos(array $rows, ?string $defaultUnit): array
    {
        $adValorem = 0.0;
        $specificRate = 0.0;
        $specificUnit = null;
        $ivaRate = 15.0;
        $fodinfaRate = 0.5;
        $hasIce = false;
        $iceRate = null;

        foreach ($rows as $t) {
            if (! empty($t['fehca_fin_vig']) || ! empty($t['fecha_fin_vig'])) {
                continue;
            }
            $desc = strtoupper(trim((string) ($t['desc_trib'] ?? '')));
            $val = (float) ($t['val_trib'] ?? 0.0);

            if ($desc === 'ARANCEL ADVALOREM') {
                $adValorem = $val;
            } elseif ($desc === 'ARANCEL ESPECIFICO') {
                $specificRate = $val;
                if ($val > 0) {
                    $apli = trim((string) ($t['cod_form_apli_trib'] ?? ''));
                    $specificUnit = substr($apli !== '' ? $apli : ($defaultUnit ?? 'KILOGRAMO'), 0, 40);
                }
            } elseif ($desc === 'IVA') {
                $ivaRate = $val;
            } elseif ($desc === 'FONDINFA' || $desc === 'FODINFA') {
                $fodinfaRate = $val;
            } elseif ($desc === 'ICE ADVALOREM' && $val > 0) {
                $hasIce = true;
                $iceRate = $val;
            }
        }

        return [
            'ad_valorem' => $adValorem,
            'specific_rate' => $specificRate,
            'specific_unit' => $specificRate > 0 ? $specificUnit : null,
            'iva_rate' => $ivaRate,
            'fodinfa_rate' => $fodinfaRate,
            'has_ice' => $hasIce,
            'ice_rate' => $iceRate,
        ];
    }

    protected function fetchEndpointPool(
        string $endpoint,
        array $activeLeaves,
        int $concurrency,
        callable $progress
    ): array {
        $results = [];
        $leavesList = array_values($activeLeaves);
        $total = count($leavesList);

        $requests = function () use ($endpoint, $leavesList) {
            foreach ($leavesList as $leaf) {
                $body = json_encode([
                    'codigo_subpartida' => $leaf['hs_code'],
                    'codigo_complementario' => $leaf['comp'],
                    'codigo_suplementario' => $leaf['supl'],
                ]);
                yield $leaf['hs_code'] => new GuzzleRequest(
                    'POST',
                    self::SENAE_BASE_URL.'/'.ltrim($endpoint, '/'),
                    [],
                    $body
                );
            }
        };

        $completed = 0;
        $failedLeaves = [];

        $pool = new Pool($this->client, $requests(), [
            'concurrency' => max(1, $concurrency),
            'fulfilled' => function ($response, $hsCode) use (&$results, &$completed, $total, $progress, $endpoint) {
                $bodyStream = $response->getBody();
                $json = json_decode((string) $bodyStream, true);
                $bodyStream->close();

                $rawRows = is_array($json['data'] ?? null) ? $json['data'] : [];
                $results[$hsCode] = $this->compactEndpointRows($endpoint, $rawRows);
                unset($json, $rawRows);

                $completed++;
                if ($completed % 1000 === 0 || $completed === $total) {
                    gc_collect_cycles();
                    $memMb = round(memory_get_usage(true) / 1048576, 1);
                    $progress("  -> [{$endpoint}] {$completed}/{$total} subpartidas procesadas (RAM={$memMb}MB)...");
                }
            },
            'rejected' => function ($reason, $hsCode) use (&$failedLeaves, $activeLeaves) {
                if (isset($activeLeaves[$hsCode])) {
                    $failedLeaves[] = $activeLeaves[$hsCode];
                }
            },
        ]);

        $pool->promise()->wait();

        // Reintento secuencial de cualquier petición fallida por timeout transitorio
        if (! empty($failedLeaves)) {
            $progress('  -> Reintentando '.count($failedLeaves)." subpartidas con timeout en [{$endpoint}]...");
            foreach ($failedLeaves as $leaf) {
                $retryRows = $this->postWithRetry($endpoint, [
                    'codigo_subpartida' => $leaf['hs_code'],
                    'codigo_complementario' => $leaf['comp'],
                    'codigo_suplementario' => $leaf['supl'],
                ]);
                $results[$leaf['hs_code']] = $this->compactEndpointRows($endpoint, $retryRows);
            }
        }

        return $results;
    }

    /**
     * Filtra en streaming únicamente las filas vigentes requeridas para mantener el consumo de RAM < 60 MB
     * al procesar los 97 capítulos completos (~7,600 subpartidas).
     */
    protected function compactEndpointRows(string $endpoint, array $rows): array
    {
        if ($endpoint === 'tributos') {
            $out = [];
            foreach ($rows as $t) {
                if (! empty($t['fehca_fin_vig']) || ! empty($t['fecha_fin_vig'])) {
                    continue;
                }
                $out[] = [
                    'desc_trib' => $t['desc_trib'] ?? null,
                    'val_trib' => $t['val_trib'] ?? 0,
                    'cod_form_apli_trib' => $t['cod_form_apli_trib'] ?? null,
                ];
            }

            return $out;
        }

        if ($endpoint === 'liberaciones') {
            $currentYear = (int) date('Y');
            $out = [];
            foreach ($rows as $lib) {
                if (
                    trim((string) ($lib['cod_lib'] ?? '')) !== '0808'
                    || strtoupper(trim((string) ($lib['cod_pais_origen'] ?? ''))) !== 'CHINA'
                ) {
                    continue;
                }
                if (! $this->isLiberationRowActiveForYear($lib, $currentYear)) {
                    continue;
                }
                $out[] = [
                    'cod_lib' => '0808',
                    'cod_pais_origen' => 'CHINA',
                    'descrip_tributo' => $lib['descrip_tributo'] ?? null,
                    'form_afect_trib' => $lib['form_afect_trib'] ?? 'REEMPLAZO',
                    'val_afect_trib' => $lib['val_afect_trib'] ?? 0,
                ];
            }

            return $out;
        }

        return $rows;
    }

    protected function isLiberationRowActiveForYear(array $lib, int $year): bool
    {
        $ini = trim((string) ($lib['fecha_ini_vig'] ?? ''));
        $fin = trim((string) ($lib['fecha_fin_vig'] ?? ''));

        if ($ini !== '' && preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $ini, $mIni)) {
            if ((int) $mIni[3] > $year) {
                return false;
            }
        }
        if ($fin !== '' && preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $fin, $mFin)) {
            if ((int) $mFin[3] < $year) {
                return false;
            }
        }

        return true;
    }

    protected function postWithRetry(string $endpoint, array $payload, int $maxAttempts = 3): array
    {
        $attempt = 0;
        while ($attempt < $maxAttempts) {
            $attempt++;
            try {
                $resp = $this->client->post(
                    self::SENAE_BASE_URL.'/'.ltrim($endpoint, '/'),
                    ['json' => $payload]
                );
                $json = json_decode((string) $resp->getBody(), true);

                return is_array($json['data'] ?? null) ? $json['data'] : [];
            } catch (\Throwable $e) {
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }
                usleep(400000 * $attempt);
            }
        }

        return [];
    }

    protected function loadAnnex2ReferenceMap(): array
    {
        $path = database_path('seeders/data/annex2_categories.json');
        if (! is_file($path)) {
            return [];
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }

    protected function buildPrefixCategoryIndex($existingTlc, array $annex2Fallback = []): array
    {
        $buckets = [];
        foreach ($annex2Fallback as $hs => $info) {
            $cat = $info['tlc_category'] ?? null;
            if (! $cat) {
                continue;
            }
            $p8 = substr((string) $hs, 0, 8);
            $p6 = substr((string) $hs, 0, 6);
            $buckets[$p8][$cat] = ($buckets[$p8][$cat] ?? 0) + 1;
            $buckets[$p6][$cat] = ($buckets[$p6][$cat] ?? 0) + 1;
        }
        foreach ($existingTlc as $hs => $row) {
            if (! $row->tlc_category) {
                continue;
            }
            $p8 = substr((string) $hs, 0, 8);
            $p6 = substr((string) $hs, 0, 6);
            $buckets[$p8][$row->tlc_category] = ($buckets[$p8][$row->tlc_category] ?? 0) + 1;
            $buckets[$p6][$row->tlc_category] = ($buckets[$p6][$row->tlc_category] ?? 0) + 1;
        }

        $index = [];
        foreach ($buckets as $prefix => $counts) {
            arsort($counts);
            $index[$prefix] = (string) array_key_first($counts);
        }

        return $index;
    }

    protected function normalizeChapters(array $chapters): array
    {
        if (empty($chapters)) {
            $all = [];
            for ($i = 1; $i <= 98; $i++) {
                if ($i === 77) {
                    continue;
                }
                $all[] = str_pad((string) $i, 2, '0', STR_PAD_LEFT);
            }

            return $all;
        }

        $out = [];
        foreach ($chapters as $ch) {
            foreach (explode(',', (string) $ch) as $part) {
                $clean = preg_replace('/[^0-9]/', '', trim($part));
                if ($clean !== '') {
                    $num = (int) $clean;
                    if ($num >= 1 && $num <= 98 && $num !== 77) {
                        $out[] = str_pad((string) $num, 2, '0', STR_PAD_LEFT);
                    }
                }
            }
        }

        return array_values(array_unique($out));
    }

    protected function cleanDescription(string $desc): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $desc));

        return $clean;
    }
}
