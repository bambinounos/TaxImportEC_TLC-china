<?php

namespace App\Console\Commands;

use App\Services\SenaeArancelSyncService;
use Illuminate\Console\Command;

class SyncSenaeArancelCommand extends Command
{
    protected $signature = 'senae:sync-arancel
                            {--chapter=* : Sincronizar únicamente capítulos específicos de 2 dígitos (ej. --chapter=84 --chapter=85)}
                            {--skip-tlc : Omitir cruce de preferencias TLC China (cod_lib=0808)}
                            {--dry-run : Ejecutar auditoría sin modificar la base de datos}
                            {--concurrency=20 : Peticiones concurrentes hacia SENAE Live}
                            {--export-seeders : Regenerar TariffCodeSeeder.php y TlcScheduleSeeder.php desde la BD sincronizada}';

    protected $description = 'Sincroniza el Arancel Nacional (VII Enmienda), tributos MFN/Específicos/ICE y preferencias TLC China (0808) contra SENAE Live';

    public function handle(SenaeArancelSyncService $syncService): int
    {
        if (function_exists('ini_set')) {
            @ini_set('memory_limit', '512M');
        }

        $chapters = (array) $this->option('chapter');
        $syncTlc = ! (bool) $this->option('skip-tlc');
        $dryRun = (bool) $this->option('dry-run');
        $concurrency = max(1, (int) $this->option('concurrency'));
        $exportSeeders = (bool) $this->option('export-seeders');

        $this->info('=== Sincronización Oficial SENAE Live (TaxImportEC) ===');
        if ($dryRun) {
            $this->warn('Modo DRY-RUN activo: no se escribirán cambios en la base de datos.');
        }

        try {
            $audit = $syncService->sync(
                $chapters,
                $syncTlc,
                $dryRun,
                $concurrency,
                fn (string $msg) => $this->line($msg)
            );
        } catch (\Throwable $e) {
            $this->error('Error durante la sincronización con SENAE Live: '.$e->getMessage());

            return self::FAILURE;
        }

        $counts = $audit['counts'];
        $this->newLine();
        $this->table(
            ['Métrica de Sincronización', 'Total'],
            [
                ['Encabezados Nivel 4 (Partidas)', number_format($counts['level_4'])],
                ['Encabezados Nivel 6 (Subpartidas)', number_format($counts['level_6'])],
                ['Subpartidas Nivel 10 Activas (VII Enmienda)', number_format($counts['level_10_active'])],
                ['Nuevas Subpartidas Incorporadas', number_format($counts['new_codes_added'])],
                ['Tasas Ad-Valorem MFN Actualizadas', number_format($counts['mfn_rate_updated'])],
                ['Subpartidas con Arancel Específico/Mixto Cargadas', number_format($counts['specific_tariffs_loaded'])],
                ['Subpartidas con ICE Oficial Detectadas', number_format($counts['ice_codes_detected'])],
                ['Partidas Derogadas Marcadas Inactivas', number_format($counts['closed_marked_inactive'])],
                ['Cronogramas TLC China Verificados/Actualizados', number_format($counts['tlc_schedules_upserted'])],
                ['Subpartidas con Preferencia SENAE 0808 Vigente', number_format($counts['tlc_senae_0808_matched'])],
                ['Subpartidas Excluidas del TLC (Categoría E)', number_format($counts['tlc_excluded_count'])],
            ]
        );

        $this->info('Reporte detallado guardado en: storage/app/senae_tlc_audit_report.json');

        if ($exportSeeders && ! $dryRun) {
            $this->info('Exportando TariffCodeSeeder.php y TlcScheduleSeeder.php actualizados...');
            $exported = $syncService->exportSeedersToDisk();
            $this->info("Seeders regenerados: {$exported['tariff_codes_exported']} códigos arancelarios y {$exported['tlc_schedules_exported']} cronogramas TLC.");
        }

        return self::SUCCESS;
    }
}
