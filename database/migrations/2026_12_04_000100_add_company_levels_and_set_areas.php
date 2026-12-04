<?php

use App\Services\Catalog\CatalogStructure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Items List by company, the doctor's way:
 *  - Arthroplasty → ENOVIS (LimaCorporate, Mathys, Empowr, DonJoy) / Ortonom / Covision → Hip / Knee /
 *    Shoulder → Implants / Instruments;
 *  - Trauma → Mikron / Covision (Ortopro, Tipsan) / MediMetal / Orthomedical / Sharma → Plates / Nails /
 *    Cannulated Screws (with their subgroups) / Instrument Sets;
 *  - Spine → Mikron / Sharma; Sport Medicine → Aleda / Doratek / Sharma.
 *
 * brands (the companies) get a parent company, whether they open on the companies inside them, the
 * specialties they work in with their order there (brand_specialties), and the groups they sell
 * (brand_category). Instrument sets (kit_types) get their area and company. Then the doctor's list is
 * written in (CatalogStructure): companies, Trauma's groups, and Mikron's items moved into them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('id')->constrained('brands');
            // ENOVIS: its companies are windows of their own. Covision: Ortopro and Tipsan are shown with it.
            $table->boolean('shows_companies')->default(false)->after('country');
        });

        Schema::create('brand_specialties', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $table->string('specialty', 32);
            $table->unsignedSmallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['brand_id', 'specialty']);
        });

        Schema::create('brand_category', function (Blueprint $table) {
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $table->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $table->primary(['brand_id', 'category_id']);
        });

        Schema::table('kit_types', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('code')->constrained('categories');
            $table->foreignId('brand_id')->nullable()->after('category_id')->constrained('brands');
        });

        // The Lima workbook's company, by the doctor's name.
        if (! DB::table('brands')->where('name', 'LimaCorporate')->exists()) {
            DB::table('brands')->where('name', 'Lima (Enovis)')->update(['name' => 'LimaCorporate', 'updated_at' => now()]);
        }

        // Sets already imported: their area is the start of their description ("Hip · …").
        $areas = DB::table('categories')->whereNull('parent_id')->whereIn('code', ['HIP', 'KNEE', 'SHOULDER', 'TRAUMA'])->pluck('id', 'code');
        $companies = ['TRAUMA' => DB::table('brands')->where('name', 'Mikron')->value('id'), 'OTHER' => DB::table('brands')->where('name', 'LimaCorporate')->value('id')];

        foreach (DB::table('kit_types')->whereNull('category_id')->get(['id', 'description']) as $set) {
            $english = strtolower((string) (json_decode((string) $set->description, true)['en'] ?? ''));
            $area = collect(['HIP' => 'hip', 'KNEE' => 'knee', 'SHOULDER' => 'shoulder', 'TRAUMA' => 'trauma'])
                ->search(fn (string $word) => str_starts_with($english, $word));

            if ($area !== false && isset($areas[$area])) {
                DB::table('kit_types')->where('id', $set->id)->update([
                    'category_id' => $areas[$area],
                    'brand_id' => $area === 'TRAUMA' ? $companies['TRAUMA'] : $companies['OTHER'],
                ]);
            }
        }

        app(CatalogStructure::class)->apply();
    }

    public function down(): void
    {
        Schema::table('kit_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('brand_id');
            $table->dropConstrainedForeignId('category_id');
        });

        Schema::dropIfExists('brand_category');
        Schema::dropIfExists('brand_specialties');

        Schema::table('brands', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('shows_companies');
        });
    }
};
