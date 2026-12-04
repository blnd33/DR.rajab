<?php

use App\Enums\KitItemKind;
use App\Enums\Role;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InstrumentType;
use App\Models\KitType;
use App\Models\Product;
use App\Services\Catalog\CatalogStructure;
use App\Services\Catalog\SupplierCatalogService;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\InventoryBaseSeeder;

/*
 * Stock → Items list, laid out like the doctor's list (CatalogStructure):
 *  Arthroplasty → ENOVIS (LimaCorporate, Mathys, Empowr, DonJoy) / Ortonom / Covision → Hip / Knee /
 *  Shoulder → Implants / Instruments;
 *  Trauma → Mikron / Covision (Ortopro, Tipsan) / MediMetal / Orthomedical / Sharma → Plates / Nails /
 *  Cannulated Screws (→ Cranial Plates, PFNA…) / Instrument Sets;
 *  Spine → Mikron / Sharma; Sport medicine → Aleda / Doratek / Sharma.
 */

beforeEach(function () {
    $this->seed(InventoryBaseSeeder::class);
    app(SettingsRepository::class)->set('security.require_admin_mfa', false);
    $this->actingAs(userWithRole(Role::SuperAdmin, [branch('DHK')], ['all_branches' => true]));

    // The site's groups (as the Lima and Mikron imports leave them), then the doctor's structure.
    $catalog = app(SupplierCatalogService::class);
    $catalog->category('HIP', 'Femoral Stems');
    $catalog->category('KNEE', null);
    $catalog->category('SHOULDER', null);
    $catalog->category('NAILS', 'PFNA');
    app(CatalogStructure::class)->apply();

    $this->lima = Brand::query()->where('name', 'LimaCorporate')->firstOrFail();
    $this->mikron = Brand::query()->where('name', 'Mikron')->firstOrFail();
    $this->covision = Brand::query()->where('name', 'Covision')->firstOrFail();
    $this->hip = Category::query()->where('code', 'HIP')->firstOrFail();
    $this->nails = Category::query()->where('code', 'NAILS')->firstOrFail();
    $this->pfna = $catalog->category('NAILS', 'PFNA');

    Product::factory()->create(['sku' => 'LIMA-STEM-1', 'category_id' => $catalog->category('HIP', 'Femoral Stems')->id, 'brand_id' => $this->lima->id]);
    Product::factory()->create(['sku' => 'LIMA-KNEE-1', 'category_id' => $catalog->category('KNEE', null)->id, 'brand_id' => $this->lima->id]);
    Product::factory()->create(['sku' => 'MK-PFNA-1', 'category_id' => $this->pfna->id, 'brand_id' => $this->mikron->id]);
    Product::factory()->create(['sku' => 'MK-PLATE-1', 'category_id' => $catalog->category('PLATES', 'Cranial Plates')->id, 'brand_id' => $this->mikron->id]);
    Product::factory()->create(['sku' => 'TIP-PFNA-1', 'category_id' => $this->pfna->id, 'brand_id' => Brand::query()->where('name', 'Tipsan')->value('id')]);

    $rasp = InstrumentType::query()->create(['code' => 'RASP-1', 'name' => ['en' => 'Rasp 1'], 'is_active' => true]);
    $set = KitType::query()->create(['code' => 'HIP-SET-1', 'name' => ['en' => 'H-Max instrument set'], 'category_id' => $this->hip->id, 'brand_id' => $this->lima->id, 'is_active' => true]);
    $set->templateItems()->create(['item_kind' => KitItemKind::Instrument, 'instrument_type_id' => $rasp->id, 'expected_qty' => 1, 'is_required' => true, 'sort' => 1]);
    KitType::query()->create(['code' => 'MTFB00', 'name' => ['en' => 'MIKRON PROXIMAL FEMUR NAIL INSTRUMENT SET'], 'category_id' => $this->nails->id, 'brand_id' => $this->mikron->id, 'is_active' => true]);
});

it('opens on the four specialties, each with the doctor\'s companies in order', function () {
    $this->get('/admin/items')->assertOk()
        ->assertSeeInOrder(['Arthroplasty', 'Trauma', 'Spine', 'Sport medicine', 'All items']);

    $this->get('/admin/items?specialty=arthroplasty')->assertOk()
        ->assertSeeInOrder(['ENOVIS', 'Ortonom', 'Covision'])
        ->assertDontSee('Mikron')->assertDontSee('Tipsan');

    $enovis = Brand::query()->where('name', 'ENOVIS')->firstOrFail();
    $this->get('/admin/items?specialty=arthroplasty&company='.$enovis->id)->assertOk()
        ->assertSeeInOrder(['LimaCorporate', 'Mathys', 'Empowr', 'DonJoy']);

    // Covision shows Ortopro and Tipsan with it in Trauma.
    $this->get('/admin/items?specialty=trauma')->assertOk()
        ->assertSeeInOrder(['Mikron', 'Covision / Ortopro / Tipsan', 'MediMetal', 'Orthomedical', 'Sharma'])
        ->assertDontSee('ENOVIS');

    $this->get('/admin/items?specialty=spine')->assertOk()->assertSeeInOrder(['Mikron', 'Sharma']);
    $this->get('/admin/items?specialty=sport_medicine')->assertOk()->assertSeeInOrder(['Aleda', 'Doratek', 'Sharma']);
});

it('shows a Lima area as Implants and Instruments, then the lists', function () {
    $base = '/admin/items?specialty=arthroplasty&company='.$this->lima->id;

    $this->get($base)->assertOk()->assertSeeInOrder(['Hip', 'Knee', 'Shoulder'])->assertDontSee('Nails');

    $this->get($base.'&area='.$this->hip->id)->assertOk()->assertSeeInOrder(['Implants', 'Instruments'])
        ->assertSeeInOrder(['Items list', 'Arthroplasty', 'ENOVIS', 'LimaCorporate', 'Hip']);

    $this->get($base.'&area='.$this->hip->id.'&kind=implants')->assertOk()
        ->assertSee('LIMA-STEM-1')->assertDontSee('LIMA-KNEE-1')->assertDontSee('MK-PFNA-1');

    $this->get($base.'&area='.$this->hip->id.'&kind=instruments')->assertOk()->assertSee('HIP-SET-1');
});

it('shows Trauma as Plates / Nails / Cannulated Screws / Instrument Sets, then the subgroups', function () {
    $base = '/admin/items?specialty=trauma&company='.$this->mikron->id;

    $this->get($base)->assertOk()->assertSeeInOrder(['Plates', 'Nails', 'Cannulated Screws', 'Instrument Sets']);

    // Every Nails subgroup Mikron sells, even one with no items yet.
    $this->get($base.'&area='.$this->nails->id)->assertOk()
        ->assertSeeInOrder(['Humerus Nail', 'ESIN / Elastic Nails', 'PFNA', 'Long PFNA', 'Femur Nail', 'Retrograde Femur Nail', 'Tibia Nail', 'Ankle Arthrodesis Nail']);

    $this->get($base.'&area='.$this->nails->id.'&group='.$this->pfna->id)->assertOk()
        ->assertSee('MK-PFNA-1')->assertDontSee('TIP-PFNA-1')->assertDontSee('MK-PLATE-1');

    $this->get($base.'&kind=instruments')->assertOk()->assertSee('MTFB00')->assertDontSee('HIP-SET-1');

    // Covision: only its own subgroups, with Tipsan's items.
    $covision = '/admin/items?specialty=trauma&company='.$this->covision->id;
    $this->get($covision.'&area='.$this->nails->id)->assertOk()
        ->assertSeeInOrder(['PFNA', 'Femur Nail', 'Tibia Nail'])->assertDontSee('Humerus Nail');
    $this->get($covision.'&area='.$this->nails->id.'&group='.$this->pfna->id)->assertOk()
        ->assertSee('TIP-PFNA-1')->assertDontSee('MK-PFNA-1');
});

it('places Mikron\'s workbook sections into the doctor\'s groups', function () {
    expect(CatalogStructure::placeTrauma('SCREWS for SMALL FRAGMENT Plates', 'CORTICAL SCREW 3.5'))->toBe(['PLATES', 'Screws for Plates'])
        ->and(CatalogStructure::placeTrauma('Mini Plates 1.5, 2.0, 2.5 & 2.7', 'MINI PLATE'))->toBe(['PLATES', 'Mini Plates'])
        ->and(CatalogStructure::placeTrauma('PFNA Nail', 'PFNA NAIL 10.0X200 MM'))->toBe(['NAILS', 'PFNA'])
        ->and(CatalogStructure::placeTrauma('PFNA Nail', 'PFNA NAIL RIGHT 10.0X300 MM'))->toBe(['NAILS', 'Long PFNA'])
        ->and(CatalogStructure::placeTrauma('FLEXIBLE NAIL', 'TITANIUM ELASTIC NAIL'))->toBe(['NAILS', 'ESIN / Elastic Nails'])
        ->and(CatalogStructure::placeTrauma('LATERAL FEMUR Nail', 'FEMUR NAIL'))->toBe(['NAILS', 'Femur Nail'])
        ->and(CatalogStructure::placeTrauma('ARTHRODESIS Nail', 'NAIL'))->toBe(['NAILS', 'Ankle Arthrodesis Nail'])
        ->and(CatalogStructure::placeTrauma('HEADLESS Screws', 'SCREW'))->toBe(['CANNULATED-SCREWS', 'Headless Screws'])
        ->and(CatalogStructure::traumaSetGroup('MIKRON 3.5 CANNULATED SCREW INSTRUMENT SET'))->toBe('CANNULATED-SCREWS')
        ->and(CatalogStructure::traumaSetGroup('MIKRON SMALL FRAGMENT SET 3.5 MM'))->toBe('PLATES');

    // Running it again adds nothing.
    expect(app(CatalogStructure::class)->apply()['companies'])->toBe(0);
});

it('refuses unknown steps and keeps the full table under All items', function () {
    $this->get('/admin/items?specialty=nonsense')->assertNotFound();
    $this->get('/admin/items?specialty=trauma&company=999999')->assertNotFound();
    $this->get('/admin/items?specialty=trauma&company='.$this->mikron->id.'&kind=other')->assertNotFound();
    $this->get('/admin/items?specialty=trauma&company='.$this->mikron->id.'&area='.$this->hip->id.'&group='.$this->pfna->id)->assertNotFound();

    $this->get('/admin/products')->assertOk()->assertSee('MK-PLATE-1');
    $this->get('/admin/brands')->assertOk();
});
