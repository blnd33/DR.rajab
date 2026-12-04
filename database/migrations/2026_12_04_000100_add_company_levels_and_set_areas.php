<?php

use App\Enums\Specialty;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Items List by company, the doctor's way: Arthroplasty → ENOVIS (LimaCorporate, Mathys, Empowr,
 * DonJoy) / Ortonom / Covision → Hip / Knee / Shoulder → Implants / Instruments.
 *  - brands (the companies) get a parent company and the specialties they work in;
 *  - instrument sets (kit_types) get their area (Hip, Knee, Shoulder, Trauma) and company.
 */
return new class extends Migration
{
    /** The doctor's list: name => [specialties, parent, order]. */
    private const COMPANIES = [
        'ENOVIS' => [['arthroplasty'], null, 1],
        'LimaCorporate' => [['arthroplasty'], 'ENOVIS', 1],
        'Mathys' => [['arthroplasty'], 'ENOVIS', 2],
        'Empowr' => [['arthroplasty'], 'ENOVIS', 3],
        'DonJoy' => [['arthroplasty'], 'ENOVIS', 4],
        'Ortonom' => [['arthroplasty'], null, 2],
        'Covision' => [['arthroplasty'], null, 3],
        'Mikron' => [['trauma'], null, 1],
    ];

    public function up(): void
    {
        Schema::table('brands', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('id')->constrained('brands');
            $table->jsonb('specialties')->nullable()->after('country');
            $table->unsignedSmallInteger('sort')->default(0)->after('specialties');
        });

        Schema::table('kit_types', function (Blueprint $table) {
            $table->foreignId('category_id')->nullable()->after('code')->constrained('categories');
            $table->foreignId('brand_id')->nullable()->after('category_id')->constrained('brands');
        });

        $now = now();

        // The Lima workbook's company, by the doctor's name.
        if (! DB::table('brands')->where('name', 'LimaCorporate')->exists()) {
            DB::table('brands')->where('name', 'Lima (Enovis)')->update(['name' => 'LimaCorporate', 'updated_at' => $now]);
        }

        foreach (self::COMPANIES as $name => [$specialties, $parent, $sort]) {
            $values = [
                'specialties' => json_encode($specialties),
                'parent_id' => $parent === null ? null : DB::table('brands')->where('name', $parent)->value('id'),
                'sort' => $sort,
                'updated_at' => $now,
            ];

            DB::table('brands')->where('name', $name)->exists()
                ? DB::table('brands')->where('name', $name)->update($values)
                : DB::table('brands')->insert($values + ['name' => $name, 'is_active' => true, 'created_at' => $now]);
        }

        // Other companies of the Lima workbook (e.g. Dedienne Santé) are arthroplasty too.
        DB::table('brands')->whereNull('specialties')->whereIn('id', function ($q) {
            $q->select('brand_id')->from('products')->whereNotNull('brand_id')
                ->whereIn('category_id', function ($c) {
                    $c->select('id')->from('categories')->whereIn('parent_id', DB::table('categories')->whereIn('code', ['HIP', 'KNEE', 'SHOULDER'])->select('id'));
                });
        })->update(['specialties' => json_encode([Specialty::Arthroplasty->value]), 'sort' => 9]);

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
    }

    public function down(): void
    {
        Schema::table('kit_types', function (Blueprint $table) {
            $table->dropConstrainedForeignId('brand_id');
            $table->dropConstrainedForeignId('category_id');
        });

        Schema::table('brands', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn(['specialties', 'sort']);
        });
    }
};
