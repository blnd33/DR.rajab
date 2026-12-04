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
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;

/**
 * Stock → Items list, the way the doctor's workbooks are laid out:
 * specialty (Arthroplasty, Trauma, Spine, Sport medicine) → company (ENOVIS, Ortonom, Covision; the
 * companies inside ENOVIS: LimaCorporate, Mathys, Empowr, DonJoy) → area (Hip, Knee, Shoulder;
 * Trauma) → Implants / Instruments → the list. Windows with counts at each step; "All items" keeps
 * the full table (Items list → All items).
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

    #[Url]
    public ?int $area = null;

    /** implants | instruments */
    #[Url]
    public string $kind = '';

    /** @var array<int, ?Specialty>|null */
    private ?array $specialtyMap = null;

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
        abort_unless(in_array($this->kind, ['', 'implants', 'instruments'], true), 404);
    }

    public function getTitle(): string
    {
        return match (true) {
            $this->kind === 'implants' => __('Implants'),
            $this->kind === 'instruments' => __('Instruments'),
            $this->area !== null => (string) $this->areaModel()?->name,
            $this->company !== null => (string) $this->companyModel()?->name,
            $this->specialty !== '' => Specialty::from($this->specialty)->getLabel(),
            default => __('Items list'),
        };
    }

    /**
     * Items list › Arthroplasty › ENOVIS › LimaCorporate › Hip › Implants
     *
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        $crumbs = [static::getUrl() => __('Items list')];

        if ($this->specialty === '') {
            return $crumbs;
        }

        $crumbs[static::getUrl(['specialty' => $this->specialty])] = Specialty::from($this->specialty)->getLabel();
        $company = $this->companyModel();

        if ($company?->parent !== null) {
            $crumbs[$this->url(['company' => $company->parent->id])] = (string) $company->parent->name;
        }

        if ($company !== null) {
            $crumbs[$this->url(['company' => $company->id])] = (string) $company->name;
        }

        if ($this->area !== null) {
            $crumbs[$this->url(['company' => $this->company, 'area' => $this->area])] = (string) $this->areaModel()?->name;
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
        return match (true) {
            $this->kind !== '' => [],
            $this->area !== null => $this->kinds(),
            $this->company !== null => $this->companyModel()?->children->isNotEmpty() ? $this->companies($this->companyModel()->children) : $this->areas(),
            $this->specialty !== '' => $this->companies($this->topCompanies()),
            default => $this->specialties(),
        };
    }

    public function showsList(): bool
    {
        return $this->kind !== '';
    }

    public function emptyMessage(): string
    {
        return $this->company !== null
            ? __('No items for this company yet. Import its workbook in Stock → Excel imports (Supplier catalog).')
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
                ->whereIn('category_id', $this->areaCategoryIds())
                ->with('category'))
            ->defaultSort('sku')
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
                    ->options(fn () => Category::query()->whereIn('id', $this->areaCategoryIds())->orderBy('sort')->get()->mapWithKeys(fn (Category $c) => [$c->id => (string) $c->name])->all()),
            ])
            ->recordUrl(fn (Product $record) => ProductResource::getUrl('edit', ['record' => $record]))
            ->emptyStateHeading(__('No implants here yet'));
    }

    private function setsTable(Table $table): Table
    {
        return $table
            ->query(fn () => KitType::query()
                ->whereIn('brand_id', $this->companyIds())
                ->where('category_id', $this->area)
                ->withCount(['templateItems as instruments_count' => fn (Builder $q) => $q->where('item_kind', KitItemKind::Instrument)]))
            ->defaultSort('code')
            ->columns([
                TextColumn::make('code')->label(__('Code'))->fontFamily('mono')->searchable()->sortable()->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('name')->label(__('Instrument set'))->searchable()->wrap(),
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
            'label' => (string) $brand->name,
            'url' => $this->url(['company' => $brand->id]),
            'icon' => 'heroicon-o-building-office-2',
            'count' => Product::query()->whereIn('brand_id', $brand->withChildrenIds())->whereIn('category_id', $categories)->count(),
            'note' => $brand->children->isNotEmpty() ? $brand->children->pluck('name')->implode(' · ') : null,
        ])->values()->all();
    }

    /**
     * Hip / Knee / Shoulder (or Trauma): the areas of the specialty where the company has items or
     * instrument sets.
     *
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function areas(): array
    {
        $ids = $this->companyIds();

        return Category::query()->whereNull('parent_id')->where('specialty', $this->specialty)->orderBy('sort')->get()
            ->map(function (Category $area) use ($ids) {
                $implants = Product::query()->whereIn('brand_id', $ids)->whereIn('category_id', $this->descendants($area->id))->count();
                $sets = KitType::query()->whereIn('brand_id', $ids)->where('category_id', $area->id)->count();

                return $implants + $sets === 0 ? null : [
                    'label' => (string) $area->name,
                    'url' => $this->url(['company' => $this->company, 'area' => $area->id]),
                    'icon' => $this->areaIcon($area),
                    'count' => $implants,
                    'note' => trans_choice(':count instrument set|:count instrument sets', $sets, ['count' => Display::number($sets)]),
                ];
            })->filter()->values()->all();
    }

    /**
     * @return list<array{label: string, url: string, icon: string, count: ?int, note: ?string}>
     */
    private function kinds(): array
    {
        $ids = $this->companyIds();

        return [
            [
                'label' => __('Implants'),
                'url' => $this->url(['company' => $this->company, 'area' => $this->area, 'kind' => 'implants']),
                'icon' => $this->areaIcon($this->areaModel()),
                'count' => Product::query()->whereIn('brand_id', $ids)->whereIn('category_id', $this->areaCategoryIds())->count(),
                'note' => null,
            ],
            [
                'label' => __('Instruments'),
                'url' => $this->url(['company' => $this->company, 'area' => $this->area, 'kind' => 'instruments']),
                'icon' => 'heroicon-o-wrench-screwdriver',
                'count' => null,
                'note' => trans_choice(':count instrument set|:count instrument sets', $sets = KitType::query()->whereIn('brand_id', $ids)->where('category_id', $this->area)->count(), ['count' => Display::number($sets)]),
            ],
        ];
    }

    /**
     * The companies of the specialty: those working in it, and any with items in it.
     *
     * @return Collection<int, Brand>
     */
    private function topCompanies(): Collection
    {
        $specialty = Specialty::from($this->specialty);
        $withItems = Product::query()->whereIn('category_id', $this->categoriesOf($specialty))->whereNotNull('brand_id')->distinct()->pluck('brand_id')->all();

        return Brand::query()->active()->whereNull('parent_id')->with('children')
            ->where(fn (Builder $q) => $q->whereJsonContains('specialties', $specialty->value)
                ->orWhereIn('id', $withItems)
                ->orWhereHas('children', fn (Builder $c) => $c->whereIn('id', $withItems)))
            ->orderBy('sort')->orderBy('name')->get();
    }

    private function companyModel(): ?Brand
    {
        return $this->company === null ? null : Brand::query()->with(['parent', 'children'])->find($this->company);
    }

    private function areaModel(): ?Category
    {
        return $this->area === null ? null : Category::query()->whereNull('parent_id')->find($this->area);
    }

    /**
     * @return list<int>
     */
    private function companyIds(): array
    {
        return $this->companyModel()?->withChildrenIds() ?? [];
    }

    /**
     * @return list<int>
     */
    private function areaCategoryIds(): array
    {
        return $this->area === null ? [] : $this->descendants($this->area);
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
