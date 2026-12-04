<?php

namespace App\Services\Catalog;

use App\Enums\Specialty;
use App\Models\Brand;
use App\Models\BrandSpecialty;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The doctor's list of companies and groups, as the Items list shows them:
 *
 *  Arthroplasty: ENOVIS (LimaCorporate, Mathys, Empowr, DonJoy), Ortonom, Covision → Hip / Knee / Shoulder
 *  Trauma:       Mikron, Covision (Ortopro, Tipsan), MediMetal, Orthomedical, Sharma
 *                → Plates / Nails / Cannulated Screws (each with its subgroups) / Instrument Sets
 *  Spine:        Mikron, Sharma
 *  Sport medicine: Aleda, Doratek, Sharma
 *
 * apply() writes it in (again = nothing new; run by the migration and after every supplier import) and moves Mikron's items from the workbook's sections
 * ("SCREWS for SMALL FRAGMENT Plates") into the doctor's groups ("Plates → Screws for Plates").
 * New companies and groups are added in Catalog → Brands / Categories.
 */
class CatalogStructure
{
    /** Trauma: group code => [name, subgroups] (the doctor's order). */
    public const TRAUMA = [
        'PLATES' => ['Plates', ['Cranial Plates', 'Mini Plates', 'Small Fragment Plates', 'Large Fragment Plates', 'Screws for Plates']],
        'NAILS' => ['Nails', ['Humerus Nail', 'ESIN / Elastic Nails', 'PFNA', 'Long PFNA', 'Femur Nail', 'Retrograde Femur Nail', 'Tibia Nail', 'Ankle Arthrodesis Nail']],
        'CANNULATED-SCREWS' => ['Cannulated Screws', ['Cannulated Screws', 'Herbert Screws', 'Headless Screws']],
    ];

    /**
     * name => [inside company, opens on its companies, specialty => place, groups it sells]
     * Groups: an area code (HIP) or [group code, subgroup name]; '*' = every Trauma subgroup.
     *
     * @var array<string, array{0: ?string, 1: bool, 2: array<string, int>, 3: list<string|array{0: string, 1: string}>}>
     */
    public const COMPANIES = [
        'ENOVIS' => [null, true, ['arthroplasty' => 1], []],
        'LimaCorporate' => ['ENOVIS', false, ['arthroplasty' => 1], ['HIP', 'KNEE', 'SHOULDER']],
        'Mathys' => ['ENOVIS', false, ['arthroplasty' => 2], ['HIP']],
        'Empowr' => ['ENOVIS', false, ['arthroplasty' => 3], ['KNEE']],
        'DonJoy' => ['ENOVIS', false, ['arthroplasty' => 4], []],
        'Ortonom' => [null, false, ['arthroplasty' => 2], ['HIP']],
        'Covision' => [null, false, ['arthroplasty' => 3, 'trauma' => 2], [
            'HIP', 'KNEE',
            ['PLATES', 'Small Fragment Plates'], ['PLATES', 'Large Fragment Plates'], ['PLATES', 'Screws for Plates'],
            ['NAILS', 'PFNA'], ['NAILS', 'Femur Nail'], ['NAILS', 'Tibia Nail'],
            ['CANNULATED-SCREWS', 'Cannulated Screws'], ['CANNULATED-SCREWS', 'Herbert Screws'], ['CANNULATED-SCREWS', 'Headless Screws'],
        ]],
        'Ortopro' => ['Covision', false, ['trauma' => 1], []],
        'Tipsan' => ['Covision', false, ['trauma' => 2], []],
        'Mikron' => [null, false, ['trauma' => 1, 'spine' => 1], ['*']],
        'MediMetal' => [null, false, ['trauma' => 3], []],
        'Orthomedical' => [null, false, ['trauma' => 4], []],
        'Sharma' => [null, false, ['trauma' => 5, 'sport_medicine' => 3, 'spine' => 2], []],
        'Aleda' => [null, false, ['sport_medicine' => 1], []],
        'Doratek' => [null, false, ['sport_medicine' => 2], []],
    ];

    public function __construct(private readonly SupplierCatalogService $catalog) {}

    /**
     * Where a Mikron workbook item goes: [group code, subgroup].
     *
     * @return array{0: string, 1: ?string}
     */
    public static function placeTrauma(?string $section, string $name): array
    {
        $s = mb_strtoupper((string) $section);
        $n = mb_strtoupper($name);
        $has = fn (string $text, string ...$words) => collect($words)->contains(fn (string $w) => str_contains($text, $w));

        if ($has($s, 'SCREW') && $has($s, 'PLATE', 'CAP')) {
            return ['PLATES', 'Screws for Plates'];
        }

        if ($has($s, 'HERBERT')) {
            return ['CANNULATED-SCREWS', 'Herbert Screws'];
        }

        if ($has($s, 'HEADLESS')) {
            return ['CANNULATED-SCREWS', 'Headless Screws'];
        }

        if ($has($s, 'CANNULATED') && ! $has($s, 'NAIL')) {
            return ['CANNULATED-SCREWS', 'Cannulated Screws'];
        }

        if ($has($s, 'NAIL', 'ESIN', 'ELASTIC')) {
            return ['NAILS', match (true) {
                $has($s, 'HUMERUS') => 'Humerus Nail',
                $has($s, 'FLEXIBLE', 'ELASTIC', 'ESIN') => 'ESIN / Elastic Nails',
                // The long PFNA nails come in right and left; the short ones do not.
                $has($s, 'PFNA') => preg_match('/\b(RIGHT|LEFT)\b/', $n) === 1 ? 'Long PFNA' : 'PFNA',
                $has($s, 'ARTHRODESIS') => 'Ankle Arthrodesis Nail',
                $has($s.' '.$n, 'RETROGRADE') => 'Retrograde Femur Nail',
                $has($s, 'FEMUR', 'FEMORAL') => 'Femur Nail',
                $has($s, 'TIBIA') => 'Tibia Nail',
                default => self::title((string) $section),
            }];
        }

        if ($has($s, 'PLATE')) {
            return ['PLATES', match (true) {
                $has($s, 'CRANIAL') => 'Cranial Plates',
                $has($s, 'MINI') => 'Mini Plates',
                $has($s, 'SMALL FRAGMENT') => 'Small Fragment Plates',
                $has($s, 'LARGE FRAGMENT') => 'Large Fragment Plates',
                default => self::title((string) $section),
            }];
        }

        return ['TRAUMA', blank($section) ? null : (string) $section];
    }

    /**
     * Which Trauma group a Mikron instrument set belongs to, by its name.
     */
    public static function traumaSetGroup(string $name): string
    {
        $n = mb_strtoupper($name);

        return match (true) {
            str_contains($n, 'NAIL') => 'NAILS',
            str_contains($n, 'CANNULATED') || str_contains($n, 'HERBERT') || str_contains($n, 'HEADLESS') => 'CANNULATED-SCREWS',
            default => 'PLATES',
        };
    }

    /**
     * @return array{companies: int, moved_items: int, moved_sets: int}
     */
    public function apply(): array
    {
        $summary = ['companies' => 0, 'moved_items' => 0, 'moved_sets' => 0];

        // 1. Trauma's groups, in the doctor's order, once the site has trauma items (a new site gets
        //    them with its first Mikron import: SupplierCatalogImporter runs this again).
        $hasTrauma = Category::query()->whereNull('parent_id')->whereIn('code', ['TRAUMA', ...array_keys(self::TRAUMA)])->exists();

        if ($hasTrauma) {
            foreach (self::TRAUMA as $group => [, $subgroups]) {
                foreach ($subgroups as $place => $subgroup) {
                    // In the doctor's order, whatever order the workbook brought them in.
                    $this->catalog->category($group, $subgroup)->forceFill(['sort' => $place + 1])->save();
                }
            }
        }

        // 2. The companies.
        foreach (self::COMPANIES as $name => [$parent, $showsCompanies, $specialties, $groups]) {
            $values = [
                'parent_id' => $parent === null ? null : Brand::query()->where('name', $parent)->value('id'),
                'shows_companies' => $showsCompanies,
            ];
            $brand = Brand::query()->where('name', $name)->first();

            if ($brand === null) {
                $brand = Brand::query()->create(['name' => $name, 'is_active' => true] + $values);
                $summary['companies']++;
            } else {
                $brand->forceFill($values)->save(); // logged only when something changed
            }

            foreach ($specialties as $specialty => $place) {
                BrandSpecialty::query()->updateOrCreate(['brand_id' => $brand->id, 'specialty' => $specialty], ['sort' => $place]);
            }

            $brand->categories()->syncWithoutDetaching($this->groupIds($groups));
        }

        // 3. Mikron's items and sets out of the workbook's sections into the doctor's groups.
        $trauma = Category::query()->whereNull('parent_id')->where('code', 'TRAUMA')->first();

        if ($trauma !== null) {
            $sections = Category::query()->where('parent_id', $trauma->id)->get();

            foreach ($sections as $section) {
                foreach (DB::table('products')->where('category_id', $section->id)->get(['id', 'name']) as $product) {
                    $english = (string) (json_decode((string) $product->name, true)['en'] ?? '');
                    [$group, $subgroup] = self::placeTrauma($section->getTranslation('name', 'en', false), $english);

                    if ($group !== 'TRAUMA') {
                        DB::table('products')->where('id', $product->id)->update(['category_id' => $this->catalog->category($group, $subgroup)->id]);
                        $summary['moved_items']++;
                    }
                }
            }

            foreach (DB::table('kit_types')->where('category_id', $trauma->id)->get(['id', 'name']) as $set) {
                $english = (string) (json_decode((string) $set->name, true)['en'] ?? '');
                DB::table('kit_types')->where('id', $set->id)->update(['category_id' => $this->catalog->category(self::traumaSetGroup($english), null)->id]);
                $summary['moved_sets']++;
            }

            // The emptied sections go (kept, switched off, when something else still points at them).
            foreach ([...$sections, $trauma] as $old) {
                $this->removeIfUnused($old);
            }
        }

        return $summary;
    }

    /**
     * @param  list<string|array{0: string, 1: string}>  $groups
     * @return list<int>
     */
    private function groupIds(array $groups): array
    {
        $wanted = [];

        foreach ($groups as $group) {
            if ($group === '*') {
                foreach (self::TRAUMA as $code => [, $subgroups]) {
                    foreach ($subgroups as $subgroup) {
                        $wanted[] = [$code, $subgroup];
                    }
                }
            } else {
                $wanted[] = is_array($group) ? $group : [$group, null];
            }
        }

        // Only groups the site already has: nothing is created for a company's sake.
        $ids = array_map(fn (array $g) => $this->find($g[0], $g[1])?->id, $wanted);

        return array_values(array_unique(array_filter($ids)));
    }

    private function find(string $area, ?string $section): ?Category
    {
        $parent = Category::query()->whereNull('parent_id')->where('code', $area)->first();

        if ($parent === null || $section === null) {
            return $parent;
        }

        return Category::query()->where('parent_id', $parent->id)->get()
            ->first(fn (Category $c) => mb_strtolower($c->getTranslation('name', 'en', false)) === mb_strtolower($section));
    }

    private function removeIfUnused(Category $category): void
    {
        $used = DB::table('products')->where('category_id', $category->id)->exists()
            || DB::table('kit_types')->where('category_id', $category->id)->exists()
            || DB::table('categories')->where('parent_id', $category->id)->exists();

        if ($used) {
            return;
        }

        try {
            // Its own savepoint: a reference elsewhere (a stock count, a commission rule) only stops this one.
            DB::transaction(function () use ($category) {
                DB::table('brand_category')->where('category_id', $category->id)->delete();
                DB::table('categories')->where('id', $category->id)->delete();
            });
        } catch (Throwable) {
            DB::table('categories')->where('id', $category->id)->update(['is_active' => false]);
        }
    }

    private static function title(string $section): string
    {
        return mb_convert_case(mb_strtolower(trim($section)), MB_CASE_TITLE);
    }
}
