<?php

namespace App\Console\Commands;

use App\Services\ActivityLogger;
use App\Services\Import\LegacyFiles;
use App\Services\Import\OrderflowImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-way import of OrderFlow data into the ERP. Reads the `orderflow`
 * database connection (ORDERFLOW_DB_* in .env). Re-runnable.
 */
class ImportOrderflowCommand extends Command
{
    protected $signature = 'erp:import-orderflow
        {--only= : Comma-separated steps: companies,customers,products,orders,dispatches,raw-materials,history (default: all)}
        {--files= : Path to a copy of OrderFlow\'s backend/storage folder, used for logos, images and documents}
        {--download : Download files that are not found locally from ORDERFLOW_FILES_URL}
        {--dry-run : Show what would be imported, then roll everything back}';

    protected $description = 'Import selling companies, customers, products, orders, dispatches, raw material requests and history from the old OrderFlow database (users and factories are not imported)';

    public function handle(ActivityLogger $activity): int
    {
        $steps = $this->option('only') ? array_map('trim', explode(',', $this->option('only'))) : OrderflowImporter::STEPS;
        if ($unknown = array_diff($steps, OrderflowImporter::STEPS)) {
            $this->components->error('Unknown step(s): '.implode(', ', $unknown).'. Use: '.implode(', ', OrderflowImporter::STEPS).'.');

            return self::INVALID;
        }

        try {
            $source = DB::connection('orderflow');
            $source->getPdo();
        } catch (\Throwable $e) {
            $this->components->error('Cannot connect to the OrderFlow database. Check ORDERFLOW_DB_* in .env. ('.$e->getMessage().')');

            return self::FAILURE;
        }

        $files = new LegacyFiles($this->option('files') ?: null, (bool) $this->option('download'), config('services.orderflow.files_url'));
        $importer = new OrderflowImporter($source, $files);
        $dryRun = (bool) $this->option('dry-run');

        DB::beginTransaction();
        try {
            $importer->run($steps);
            if ($dryRun) {
                DB::rollBack();
                $files->rollback();
            } else {
                $activity->log('orderflow.imported', null, ['steps' => $steps, 'stats' => $importer->stats], 'Imported data from OrderFlow');
                DB::commit();
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            $files->rollback();
            $this->components->error('Import failed; nothing was saved. '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Records', 'Created', 'Updated', 'Linked to existing', 'Skipped'],
            collect($importer->stats)->map(fn ($s, $entity) => [$entity, $s['created'], $s['updated'], $s['linked'], $s['skipped']])->values());
        foreach ($importer->warnings as $warning) {
            $this->components->warn($warning);
        }
        $dryRun
            ? $this->components->info('Dry run: nothing was saved.')
            : $this->components->info('OrderFlow import finished.');

        return self::SUCCESS;
    }
}
