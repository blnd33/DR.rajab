<?php

namespace App\Filament\Admin\Pages;

use App\Enums\KitItemKind;
use App\Enums\Specialty;
use App\Enums\UsageLevel;
use App\Filament\Admin\Resources\KitTypes\KitTypeResource;
use App\Filament\Admin\Resources\Products\ProductResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\KitType;
use App\Models\Product;
use App\Models\User;
use App\Support\Locale\Display;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * Stock → Items list, the way the doctor's workbooks are laid out (CatalogStructure):
 *
 *  Arthroplasty → ENOVIS (LimaCorporate, Mathys, Empowr, DonJoy) / Ortonom / Covision
 *               → Hip / Knee / Shoulder → Implants / Instruments → the list
 *  Trauma (and Spine, Sport medicine) → Mikron / Covision / Ortopro / Tipsan / …
 *               → Plates / Nails / Cannulated Screws / Instrument Sets → Cranial Plates, PFNA… → the list
 *
 * A company that opens on its companies (ENOVIS) shows them as windows; otherwise the companies
 * inside it are shown with it ("Covision / Ortopro / Tipsan"). A company's groups: those it sells
 * (Catalog → Brands) and those it has items in. "All items" keeps the full table.
 */
class ItemsBrowserPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.pages.items-browser';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 80;

    #[Url]
    public string $specialty = '';

    #[Url]
    public ?int $company = null;

    /** A top-level group: Hip, Plates… */
    #[Url]
    public ?int $area = null;

    /** A subgroup (Trauma): Cranial Plates, PFNA… */
    #[Url]
    public ?int $group = null;

    /** implants | instruments */
    #[Url]
    public string $kind = '';

    /** @var array<int, ?Specialty>|null */
    private ?array $specialtyMap = null;

    private ?Brand $companyModel = null;

    public static function getSlug(?Panel $panel = null): string
    {
        return 'items';
    }

    public static function getNavigationGroup(): ?string
    {
        return __('Stock');
    }

    public static function getNavigationLabel(): string
    {
        return __('Items list');
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->can('products.view_any');
    }

    public function mount(): void
    {
        abort_if($this->specialty !== '' && Specialty::tryFrom($this->specialty) === null, 404);
        abort_if($this->company !== null && $this->companyModel() === null, 404);
        abort_if($this->area !== null && $this->areaModel() === null, 404);
        abort_if($this->group !== null && $this->groupModel() === null, 404);
        abort_unless(in_array($this->kind, ['', 'implants', 'instruments'], true), 404);
    }

    public function getTitle(): string
    {
        return match (true) {
            $this->kind === 'implants' => __('Implants'),
            $this->kind === 'instruments' => $this->area === null ? __('Instrument Sets') : __('Instruments'),
            $this->group !== null => (string) $this->groupModel()?->name,
            $this->area !== null => (string) $this->areaModel()?->name,
            $this->company !== null => $this->companyLabel($this->companyModel()),
            $this->specialty !== '' => Specialty::from($this->specialty)->getLabel(),
            default => __('Items list'),
        };
    }

    /**
     * Items list › Trauma › Covision / Ortopro / Tipsan › Nails › PFNA
     *
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        $crumbs = [static::getUrl() => __('Items list')];

        if ($this->specialty === '') {
            return $crumbs;
        }

        $crumbs[$this->url([])] = Specialty::from($this->specialty)->getLabel();
        $company = $this->companyModel();

        if ($company?->parent !== null && $company->parent->shows_companies) {
            $crumbs[$this->url(['company' => $company->parent->id])] = (string) $company->parent->name;
        }

        if ($company !== null) {
            $crumbs[$this->url(['company' => $company->id])] = $this->companyLabel($company);
        }

        if ($this->area !== null) {
            $crumbs[$this->url(['company' => $this->company, 'area' => $this->area])] = (string) $this->areaModel()?->name;
        }

        if ($this->group !== null) {
            $crumbs[$this->url(['company' => $this->company, 'area' => $this->area, 'group' => $this->group])] = (string) $this->groupModel()?->name;
        }

        if ($this->kind !== '') {
            $crumbs[$this->url(['company' => $this->company, 'area' => $this->area, 'kind' => $this->kind])] = $this->getTitle();
        }

        return $crumbs;
    }

    /**
     * The windows of this step (none on a list).
     *
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    public function windows(): array
    {
        $company = $this->companyModel();

        return match (true) {
            $this->showsList() => [],
            $this->area !== null => $this->byArea() ? $this->kinds() : $this->subgroups(),
            $company !== null => $company->shows_companies && $this->companiesInside($company)->isNotEmpty()
                ? $this->companies($this->companiesInside($company))
                : $this->areas(),
            $this->specialty !== '' => $this->companies($this->topCompanies()),
            default => $this->specialties(),
        };
    }

    public function showsList(): bool
    {
        return $this->kind !== '' || $this->group !== null;
    }

    public function emptyMessage(): string
    {
        return $this->company !== null
            ? __('No items for this company yet. Import its workbook in Stock → Excel imports (Supplier catalog), or choose the groups it sells in Catalog → Brands.')
            : __('No company in this specialty yet. Add one in Catalog → Brands and choose where it works.');
    }

    public function table(Table $table): Table
    {
        return $this->kind === 'instruments' ? $this->setsTable($table) : $this->implantsTable($table);
    }

    private function implantsTable(Table $table): Table
    {
        return $table
            ->query(fn () => Product::query()
                ->whereIn('brand_id', $this->companyIds())
                ->whereIn('category_id', $this->descendants($this->group ?? (int) $this->area))
                ->with('category'))
            // Section by section (stems, then heads, then cups…) in the supplier workbook's
            // order inside each — the doctor: components of one kind are never mixed.
            ->groups([
                Group::make('category_id')
                    ->label(__('Section'))
                    ->getTitleFromRecordUsing(fn (Product $record) => (string) ($record->category?->name ?? __('No category')))
                    ->orderQueryUsing(fn (Builder $query, string $direction) => $query->orderByRaw(Category::treeOrderSql('products.category_id').' '.($direction === 'desc' ? 'desc' : 'asc')))
                    ->collapsible(),
            ])
            ->defaultGroup('category_id')
            ->defaultSort(fn (Builder $query): Builder => Product::applyCatalogOrder($query))
            ->columns([
                TextColumn::make('sku')->label(__('SKU'))->fontFamily('mono')->searchable()->sortable()
                    ->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('name')->label(__('Name'))->searchable()->wrap(),
                TextColumn::make('category.name')->label(__('Section')),
                TextColumn::make('size')->label(__('Size'))->placeholder('—')->toggleable(),
                TextColumn::make('usage_level')->label(__('Usage'))->badge()->placeholder('—')->toggleable(),
                TextColumn::make('selling_price')->label(__('Selling price'))->alignEnd()->placeholder('—')->toggleable()
                    ->formatStateUsing(fn ($state, Product $r) => Display::money($state, $r->selling_currency)),
            ])
            ->filters([
                SelectFilter::make('category_id')->label(__('Section'))
                    ->options(fn () => Category::query()->whereIn('id', $this->descendants($this->group ?? (int) $this->area))->orderBy('sort')->get()->mapWithKeys(fn (Category $c) => [$c->id => (string) $c->name])->all()),
            ])
            ->recordUrl(fn (Product $record) => ProductResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading(__('No implants here yet'));
    }

    private function setsTable(Table $table): Table
    {
        return $table
            ->query(fn () => $this->setsQuery()
                ->withCount(['templateItems as instruments_count' => fn (Builder $q) => $q->where('item_kind', KitItemKind::Instrument)]))
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono')->searchable()->sortable()->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('name')->label(__('Instrument set'))->searchable()->wrap(),
                TextColumn::make('category.name')->label(__('Group'))->placeholder('—')->visible($this->area === null),
                TextColumn::make('instruments_count')->label(__('Instruments'))->alignEnd()->formatStateUsing(fn ($state) => Display::number($state)),
                TextColumn::make('usage_level')->label(__('Usage'))->badge()->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('usage_level')->label(__('Usage'))->options(UsageLevel::options()),
            ])
            ->recordUrl(fn (KitType $record) => KitTypeResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading(__('No instrument sets here yet'));
    }

    /**
     * The company's sets: of the area (Hip), or of the whole specialty (Trauma → Instrument Sets).
     *
     * @return Builder<KitType>
     */
    private function setsQuery(): Builder
    {
        return KitType::query()->with('category')
            ->whereIn('brand_id', $this->companyIds())
            ->whereIn('category_id', $this->area !== null ? [$this->area] : $this->categoriesOf(Specialty::from($this->specialty)));
    }

    /**
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function specialties(): array
    {
        $windows = [];

        foreach (Specialty::cases() as $specialty) {
            $windows[] = [
                'label' => $specialty->getLabel(),
                'url' => static::getUrl(['specialty' => $specialty->value]),
                'icon' => $specialty->icon(),
                'count' => Product::query()->whereIn('category_id', $this->categoriesOf($specialty))->count(),
                'note' => null,
            ];
        }

        $windows[] = [
            'label' => __('All items'),
            'url' => ProductResource::getUrl('index'),
            'icon' => 'heroicon-o-rectangle-stack',
            'count' => Product::query()->count(),
            'note' => null,
        ];

        return $windows;
    }

    /**
     * @param  Collection<int, Brand>  $companies
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function companies(Collection $companies): array
    {
        $categories = $this->categoriesOf(Specialty::from($this->specialty));

        return $companies->map(fn (Brand $brand) => [
            'label' => $this->companyLabel($brand),
            'url' => $this->url(['company' => $brand->id]),
            'icon' => 'heroicon-o-building-office-2',
            'count' => Product::query()->whereIn('brand_id', $brand->withChildrenIds())->whereIn('category_id', $categories)->count(),
            'note' => $brand->shows_companies ? $this->companiesInside($brand)->pluck('name')->implode(' · ') : null,
        ])->values()->all();
    }

    /**
     * The company's top-level groups in this specialty: Hip / Knee / Shoulder, or Plates / Nails /
     * Cannulated Screws (+ Instrument Sets). Those it sells, has items in or has sets in.
     *
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function areas(): array
    {
        $ids = $this->companyIds();
        $sold = $this->soldCategoryIds();

        $windows = Category::query()->whereNull('parent_id')->where('specialty', $this->specialty)->where('is_active', true)->orderBy('sort')->get()
            ->map(function (Category $area) use ($ids, $sold) {
                $tree = $this->descendants($area->id);
                $implants = Product::query()->whereIn('brand_id', $ids)->whereIn('category_id', $tree)->count();
                $sets = KitType::query()->whereIn('brand_id', $ids)->where('category_id', $area->id)->count();

                if ($implants + $sets === 0 && array_intersect($tree, $sold) === []) {
                    return null;
                }

                $hasSubgroups = Category::query()->where('parent_id', $area->id)->exists();

                return [
                    'label' => (string) $area->name,
                    'url' => $this->url(['company' => $this->company, 'area' => $area->id] + ($this->byArea() || $hasSubgroups ? [] : ['kind' => 'implants'])),
                    'icon' => $this->areaIcon($area),
                    'count' => $implants,
                    'note' => $this->byArea() ? trans_choice(':count instrument set|:count instrument sets', $sets, ['count' => Display::number($sets)]) : null,
                ];
            })->filter()->values()->all();

        if (! $this->byArea()) {
            $sets = $this->setsQuery()->count();

            if ($sets > 0 || $windows !== []) {
                $windows[] = [
                    'label' => __('Instrument Sets'),
                    'url' => $this->url(['company' => $this->company, 'kind' => 'instruments']),
                    'icon' => 'heroicon-o-wrench-screwdriver',
                    'count' => null,
                    'note' => trans_choice(':count instrument set|:count instrument sets', $sets, ['count' => Display::number($sets)]),
                ];
            }
        }

        return $windows;
    }

    /**
     * Trauma → Plates: Cranial Plates, Mini Plates… (those it sells or has items in).
     *
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function subgroups(): array
    {
        $ids = $this->companyIds();
        $sold = $this->soldCategoryIds();

        return Category::query()->where('parent_id', $this->area)->where('is_active', true)->orderBy('sort')->get()
            ->map(function (Category $group) use ($ids, $sold) {
                $tree = $this->descendants($group->id);
                $count = Product::query()->whereIn('brand_id', $ids)->whereIn('category_id', $tree)->count();

                return $count === 0 && array_intersect($tree, $sold) === [] ? null : [
                    'label' => (string) $group->name,
                    'url' => $this->url(['company' => $this->company, 'area' => $this->area, 'group' => $group->id]),
                    'icon' => $this->areaIcon($this->areaModel()),
                    'count' => $count,
                    'note' => null,
                ];
            })->filter()->values()->all();
    }

    /**
     * Arthroplasty → Hip: Implants / Instruments.
     *
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function kinds(): array
    {
        $sets = $this->setsQuery()->count();

        return [
            [
                'label' => __('Implants'),
                'url' => $this->url(['company' => $this->company, 'area' => $this->area, 'kind' => 'implants']),
                'icon' => $this->areaIcon($this->areaModel()),
                'count' => Product::query()->whereIn('brand_id', $this->companyIds())->whereIn('category_id', $this->descendants((int) $this->area))->count(),
                'note' => null,
            ],
            [
                'label' => __('Instruments'),
                'url' => $this->url(['company' => $this->company, 'area' => $this->area, 'kind' => 'instruments']),
                'icon' => 'heroicon-o-wrench-screwdriver',
                'count' => null,
                'note' => trans_choice(':count instrument set|:count instrument sets', $sets, ['count' => Display::number($sets)]),
            ],
        ];
    }

    /**
     * Arthroplasty goes Hip → Implants / Instruments; the others go Plates → Cranial Plates, with
     * the instrument sets as a window of their own.
     */
    private function byArea(): bool
    {
        return $this->specialty === Specialty::Arthroplasty->value;
    }

    /**
     * The companies of the specialty, in the doctor's order: those working in it, then any other
     * with items in it.
     *
     * @return Collection<int, Brand>
     */
    private function topCompanies(): Collection
    {
        $specialty = Specialty::from($this->specialty);
        $withItems = Product::query()->whereIn('category_id', $this->categoriesOf($specialty))->whereNotNull('brand_id')->distinct()->pluck('brand_id')->all();

        return Brand::query()->active()->whereNull('parent_id')->with(['specialties', 'children.specialties'])
            ->where(fn (Builder $q) => $q->whereHas('specialties', fn (Builder $s) => $s->where('specialty', $specialty->value))
                ->orWhereIn('id', $withItems)
                ->orWhereHas('children', fn (Builder $c) => $c->whereIn('id', $withItems)))
            ->get()
            ->sortBy(fn (Brand $b) => sprintf('%05d %s', $b->placeIn($specialty) ?? 99999, mb_strtolower($b->name)))
            ->values();
    }

    /**
     * The companies inside one, in this specialty (ENOVIS → LimaCorporate, Mathys…).
     *
     * @return Collection<int, Brand>
     */
    private function companiesInside(Brand $brand): Collection
    {
        $specialty = Specialty::from($this->specialty);
        $categories = $this->categoriesOf($specialty);

        return $brand->children()->active()->with('specialties')->get()
            ->filter(fn (Brand $child) => $child->worksIn($specialty) || Product::query()->where('brand_id', $child->id)->whereIn('category_id', $categories)->exists())
            ->sortBy(fn (Brand $b) => sprintf('%05d %s', $b->placeIn($specialty) ?? 99999, mb_strtolower($b->name)))
            ->values();
    }

    /**
     * "Covision / Ortopro / Tipsan": a company shown together with the companies inside it.
     */
    private function companyLabel(?Brand $brand): string
    {
        if ($brand === null) {
            return '';
        }

        if ($brand->shows_companies || $this->specialty === '') {
            return (string) $brand->name;
        }

        return collect([$brand->name])->merge($this->companiesInside($brand)->pluck('name'))->implode(' / ');
    }

    private function companyModel(): ?Brand
    {
        if ($this->company !== null && $this->companyModel?->id !== $this->company) {
            $this->companyModel = Brand::query()->with(['parent', 'specialties'])->find($this->company);
        }

        return $this->company === null ? null : $this->companyModel;
    }

    private function areaModel(): ?Category
    {
        return $this->area === null ? null : Category::query()->whereNull('parent_id')->find($this->area);
    }

    private function groupModel(): ?Category
    {
        return $this->group === null ? null : Category::query()->where('parent_id', $this->area)->find($this->group);
    }

    /**
     * The company and the companies inside it.
     *
     * @return list<int>
     */
    private function companyIds(): array
    {
        return $this->companyModel()?->withChildrenIds() ?? [];
    }

    /**
     * The groups the company (and those inside it) sells.
     *
     * @return list<int>
     */
    private function soldCategoryIds(): array
    {
        return array_values(array_map('intval', Category::query()
            ->whereIn('id', fn ($q) => $q->select('category_id')->from('brand_category')->whereIn('brand_id', $this->companyIds()))
            ->pluck('id')->all()));
    }

    /**
     * A category and every category under it.
     *
     * @return list<int>
     */
    private function descendants(int $id): array
    {
        $all = Category::query()->get(['id', 'parent_id'])->groupBy('parent_id');
        $ids = [$id];

        for ($i = 0; $i < count($ids) && $i < 1000; $i++) {
            foreach ($all->get($ids[$i], collect()) as $child) {
                $ids[] = $child->id;
            }
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function categoriesOf(Specialty $specialty): array
    {
        $this->specialtyMap ??= Category::specialtyMap();

        return array_keys(array_filter($this->specialtyMap, fn (?Specialty $s) => $s === $specialty));
    }

    private function areaIcon(?Category $area): string
    {
        return match (strtoupper((string) $area?->code)) {
            'HIP' => 'ot-hip-prosthesis',
            'KNEE' => 'ot-knee',
            'SHOULDER' => 'heroicon-o-user',
            'NAILS', 'PLATES', 'CANNULATED-SCREWS' => 'ot-trauma',
            default => Specialty::tryFrom($this->specialty)?->icon() ?? 'heroicon-o-cube',
        };
    }

    /**
     * @param  array<string, mixed>  $levels
     */
    private function url(array $levels): string
    {
        return static::getUrl(['specialty' => $this->specialty] + array_filter($levels, fn ($v) => $v !== null && $v !== ''));
    }
}
