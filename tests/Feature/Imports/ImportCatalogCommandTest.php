<?php

use App\Enums\Role;
use App\Enums\Specialty;
use App\Models\Category;
use App\Models\Product;
use App\Services\Imports\ImportPipeline;
use Database\Seeders\InventoryBaseSeeder;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/*
 * `orthotrack:import-catalog`: a supplier's workbook imported at once from the command line, the
 * same import as Stock → Excel imports → Supplier catalog. Again = only what is new or changed.
 */

beforeEach(function () {
    Storage::fake(ImportPipeline::DISK);
    $this->seed(InventoryBaseSeeder::class);
    userWithRole(Role::SuperAdmin, [branch('DHK')], ['username' => 'rajab']);
});

function commandWorkbook(): string
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);

    $sheets = [
        'ALL PLATES' => [
            1 => ['MIKRON PLATES with their SCREWS'],
            2 => [null, 'Ref. Code', 'EAN CODE (GTIN) BARCODE', 'Description'],
            3 => ['PLATE', null, null, 'Cranial Plates'],
            4 => ['PLATE', 'MX1051011545', '8680618946390', '0.6 MM MINI SQUARE PLATE 4 HOLES'],
            5 => ['PLATE', 'MX1011313509', '8680618946383', 'CLAVICULA DISTAL LOCKING PLATE RIGHT 9 HOLES'],
        ],
        'ALL Instrument Sets Summary' => [
            1 => ['MIKRON Instrument Sets Summary'],
            2 => ['Seq.', null, 'Ref Code', 'EAN CODE (GTIN) BARCODE', 'Description'],
            4 => ['1', 'Cranial Plate', 'MTCS00', '0', 'CRANIAL SET'],
        ],
        'ALL Instrument Sets Details' => [
            1 => ['MIKRON Instrument Sets Details'],
            3 => ['Seq.', 'Ref. Code', 'EAN CODE (GTIN) BARCODE', 'Description'],
            5 => ['1', 'MTCS00', null, 'CRANIAL SET'],
            6 => [null, 'MTCS01', null, 'Mini Plate Quick Coupling Handle'],
        ],
    ];

    foreach ($sheets as $title => $rows) {
        $sheet = $book->createSheet()->setTitle($title);

        foreach ($rows as $r => $values) {
            foreach ($values as $i => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit(chr(ord('A') + $i).$r, $value, 's');
                }
            }
        }
    }

    $path = tempnam(sys_get_temp_dir(), 'catalog').'.xlsx';
    (new Xlsx($book))->save($path);

    return $path;
}

it('imports a supplier workbook from the command line, under its category', function () {
    $file = commandWorkbook();

    $this->artisan('orthotrack:import-catalog', ['files' => [$file]])
        ->expectsOutputToContain('Company: KurdishMedicus')
        ->assertSuccessful();

    $plate = Product::query()->where('sku', 'MX1051011545')->firstOrFail();
    expect($plate->category->parent->code)->toBe('TRAUMA')
        ->and(Category::query()->where('code', 'TRAUMA')->value('specialty'))->toBe(Specialty::Trauma)
        ->and(Product::query()->whereIn('sku', ['MX1051011545', 'MX1011313509'])->count())->toBe(2);

    // Again: nothing new, nothing doubled.
    $this->artisan('orthotrack:import-catalog', ['files' => [$file]])->assertSuccessful();
    expect(Product::query()->where('sku', 'MX1051011545')->count())->toBe(1);
});

it('says so when a workbook is missing, and goes on with the others', function () {
    $this->artisan('orthotrack:import-catalog', ['files' => ['/nowhere.xlsx', commandWorkbook()]])
        ->expectsOutputToContain('Workbook not found')
        ->assertFailed();

    expect(Product::query()->where('sku', 'MX1011313509')->exists())->toBeTrue();
});
