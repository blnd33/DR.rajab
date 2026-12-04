<?php

use App\Enums\KitItemKind;
use App\Enums\Role;
use App\Enums\Specialty;
use App\Models\Brand;
use App\Models\Category;
use App\Models\InstrumentType;
use App\Models\KitType;
use App\Models\Product;
use App\Services\Settings\SettingsRepository;
use Database\Seeders\InventoryBaseSeeder;

/*
 * Stock → Items list, laid out like the doctor's workbooks: specialty → company (ENOVIS, Ortonom,
 * Covision; inside ENOVIS: LimaCorporate, Mathys, Empowr, DonJoy) → Hip / Knee / Shoulder →
 * Implants / Instruments (the instrument sets) → the list.
 */

beforeEach(function () {
    $this->seed(InventoryBaseSeeder::class);
    app(SettingsRepository::class)->set('security.require_admin_mfa', false);
    $this->actingAs(userWithRole(Role::SuperAdmin, [branch('DHK')], ['all_branches' => true]));

    $this->lima = Brand::query()->where('name', 'LimaCorporate')->firstOrFail();
    $this->mikron = Brand::query()->where('name', 'Mikron')->firstOrFail();

    $this->hip = Category::query()->create(['code' => 'HIP', 'name' => ['en' => 'Hip'], 'specialty' => Specialty::Arthroplasty, 'is_active' => true]);
    $stems = Category::query()->create(['code' => 'HIP-STEMS', 'parent_id' => $this->hip->id, 'name' => ['en' => 'Stems'], 'is_active' => true]);
    $knee = Category::query()->create(['code' => 'KNEE', 'name' => ['en' => 'Knee'], 'specialty' => Specialty::Arthroplasty, 'is_active' => true]);
    $trauma = Category::query()->create(['code' => 'TRAUMA', 'name' => ['en' => 'Trauma'], 'specialty' => Specialty::Trauma, 'is_active' => true]);

    Product::factory()->create(['sku' => 'LIMA-STEM-1', 'name' => ['en' => 'H-Max stem 1'], 'category_id' => $stems->id, 'brand_id' => $this->lima->id]);
    Product::factory()->create(['sku' => 'LIMA-KNEE-1', 'name' => ['en' => 'Knee femur 1'], 'category_id' => $knee->id, 'brand_id' => $this->lima->id]);
    Product::factory()->create(['sku' => 'MK-PLATE-1', 'name' => ['en' => 'Plate 1'], 'category_id' => $trauma->id, 'brand_id' => $this->mikron->id]);

    $set = KitType::query()->create(['code' => 'HIP-SET-1', 'name' => ['en' => 'H-Max instrument set'], 'category_id' => $this->hip->id, 'brand_id' => $this->lima->id, 'is_active' => true]);
    $rasp = InstrumentType::query()->create(['code' => 'RASP-1', 'name' => ['en' => 'Rasp 1'], 'is_active' => true]);
    $set->templateItems()->create(['item_kind' => KitItemKind::Instrument, 'instrument_type_id' => $rasp->id, 'expected_qty' => 1, 'is_required' => true, 'sort' => 1]);
});

it('opens on the four specialties, then the companies, ENOVIS and its companies', function () {
    $this->get('/admin/items')->assertOk()
        ->assertSeeInOrder(['Arthroplasty', 'Trauma', 'Spine', 'Sport medicine', 'All items']);

    // Arthroplasty: ENOVIS (with LimaCorporate inside), Ortonom, Covision in the client's order.
    $this->get('/admin/items?specialty=arthroplasty')->assertOk()
        ->assertSeeInOrder(['ENOVIS', 'Ortonom', 'Covision'])
        ->assertDontSee('Mikron');

    $enovis = Brand::query()->where('name', 'ENOVIS')->firstOrFail();
    $this->get('/admin/items?specialty=arthroplasty&company='.$enovis->id)->assertOk()
        ->assertSeeInOrder(['LimaCorporate', 'Mathys', 'Empowr', 'DonJoy']);

    $this->get('/admin/items?specialty=trauma')->assertOk()->assertSee('Mikron')->assertDontSee('ENOVIS');
});

it('shows a company\'s Hip / Knee / Shoulder, then Implants and Instruments, then the lists', function () {
    $base = '/admin/items?specialty=arthroplasty&company='.$this->lima->id;

    $this->get($base)->assertOk()->assertSeeInOrder(['Hip', 'Knee'])->assertDontSee('>Trauma<', false);

    $this->get($base.'&area='.$this->hip->id)->assertOk()
        ->assertSeeInOrder(['Implants', 'Instruments'])
        ->assertSee('LimaCorporate'); // breadcrumbs

    $this->get($base.'&area='.$this->hip->id.'&kind=implants')->assertOk()
        ->assertSee('LIMA-STEM-1')->assertSee('Stems')
        ->assertDontSee('LIMA-KNEE-1')->assertDontSee('MK-PLATE-1');

    $this->get($base.'&area='.$this->hip->id.'&kind=instruments')->assertOk()
        ->assertSee('HIP-SET-1')->assertSee('H-Max instrument set');
});

it('refuses unknown steps and keeps the full table under All items', function () {
    $this->get('/admin/items?specialty=nonsense')->assertNotFound();
    $this->get('/admin/items?specialty=trauma&company=999999')->assertNotFound();
    $this->get('/admin/items?specialty=trauma&company='.$this->mikron->id.'&kind=other')->assertNotFound();

    $this->get('/admin/products')->assertOk()->assertSee('MK-PLATE-1');
});
