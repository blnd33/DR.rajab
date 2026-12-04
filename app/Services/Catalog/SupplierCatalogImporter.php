<?php

namespace App\Services\Catalog;

use App\Enums\ImportStatus;
use App\Enums\ImportType;
use App\Models\DataImport;
use App\Models\User;
use App\Services\Imports\ImportPipeline;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A supplier's workbook (Lima / Enovis, Mikron) imported right away — the same checks and the same
 * writing as Stock → Excel imports → Supplier catalog, without waiting for the queue. Used by
 * `orthotrack:import-catalog` and the test site's sample data. Items are matched by their code,
 * so importing a workbook again only adds what is new and updates what changed.
 */
class SupplierCatalogImporter
{
    public function __construct(private readonly ImportPipeline $imports) {}

    /**
     * @return DataImport the finished import (new / updated / unchanged / error counts)
     */
    public function import(string $workbook, User $by): DataImport
    {
        if (! is_file($workbook)) {
            throw new RuntimeException("Workbook not found: {$workbook}");
        }

        $path = 'imports/catalog/'.Str::uuid().'.'.(pathinfo($workbook, PATHINFO_EXTENSION) ?: 'xlsx');
        Storage::disk(ImportPipeline::DISK)->put($path, (string) file_get_contents($workbook));

        // The check and the write are queued jobs; here they run at once.
        $queue = config('queue.default');
        config(['queue.default' => 'sync']);

        try {
            $import = $this->imports->startStored(ImportType::SupplierCatalog, $path, basename($workbook), $by)->fresh();

            if ($import->status === ImportStatus::Failed) {
                throw new RuntimeException('The workbook could not be imported: '.$import->failure_message);
            }

            if ($import->applicableCount() > 0) {
                $this->imports->confirm($import, $by);
            }

            return $import->fresh();
        } finally {
            config(['queue.default' => $queue]);
        }
    }
}
