<?php

namespace App\Models;

use App\Enums\TrackingType;
use App\Enums\UsageLevel;
use App\Models\Concerns\HasCleanTranslations;
use App\Models\Concerns\TracksAuthor;
use App\Support\Database\Pg;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * One master catalog shared by all branches (Module 3).
 *
 * @property int $id
 * @property string $sku
 * @property ?string $gtin
 * @property string $name
 * @property ?string $description
 * @property ?int $category_id
 * @property ?int $catalog_position the supplier workbook's order inside the category (heads with heads, stems with stems)
 * @property ?int $brand_id
 * @property int $uom_id
 * @property ?string $size
 * @property TrackingType $tracking_type
 * @property bool $is_implant
 * @property ?UsageLevel $usage_level how often the doctor uses it (supplier workbook colours)
 * @property bool $requires_expiry
 * @property ?string $purchase_price
 * @property ?string $purchase_currency
 * @property ?string $selling_price
 * @property ?string $selling_currency
 * @property int $min_stock_default
 * @property ?string $photo_path
 * @property bool $is_active
 */
class Product extends Model
{
    use HasCleanTranslations;

    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    use LogsActivity;
    use TracksAuthor;

    /** @var list<string> */
    public array $translatable = ['name', 'description'];

    protected $fillable = [
        'sku',
        'gtin',
        'name',
        'description',
        'category_id',
        'catalog_position',
        'brand_id',
        'uom_id',
        'size',
        'tracking_type',
        'is_implant',
        'usage_level',
        'requires_expiry',
        'purchase_price',
        'purchase_currency',
        'selling_price',
        'selling_currency',
        'min_stock_default',
        'photo_path',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'tracking_type' => TrackingType::class,
            'is_implant' => 'boolean',
            'usage_level' => UsageLevel::class,
            'requires_expiry' => 'boolean',
            'purchase_price' => 'decimal:4',
            'selling_price' => 'decimal:4',
            'min_stock_default' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            // Codes are stored exactly as printed, minus surrounding spaces.
            $product->sku = trim($product->sku);
            $product->gtin = filled($product->gtin) ? trim($product->gtin) : null;
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('catalog')->logFillable()->logExcept(['catalog_position'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function activityReferenceCode(): string
    {
        return $this->sku;
    }

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return HasMany<ProductBarcode, $this> */
    public function barcodes(): HasMany
    {
        return $this->hasMany(ProductBarcode::class);
    }

    /** @return HasMany<BranchProductSetting, $this> */
    public function branchSettings(): HasMany
    {
        return $this->hasMany(BranchProductSetting::class);
    }

    /** @return HasMany<StockUnit, $this> */
    public function stockUnits(): HasMany
    {
        return $this->hasMany(StockUnit::class);
    }

    /** @return HasMany<StockBatch, $this> */
    public function stockBatches(): HasMany
    {
        return $this->hasMany(StockBatch::class);
    }

    /** @return HasMany<StockOnHand, $this> */
    public function onHand(): HasMany
    {
        return $this->hasMany(StockOnHand::class);
    }

    /** @param Builder<Product> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * SKU, GTIN, any extra barcode, or the name in any language.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);

        if ($term === '') {
            return;
        }

        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        $query->where(function (Builder $query) use ($term, $like) {
            $query->where('sku', Pg::isPostgres() ? 'ilike' : 'like', $like)
                ->orWhere('gtin', $term)
                ->orWhereRaw(Pg::jsonContainsSql('name'), [$like])
                ->orWhereHas('barcodes', fn (Builder $q) => $q->where('barcode', $term));
        });
    }

    /**
     * Most-used items first, items without a level after "rarely", "not used" last.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeOrderByUsage(Builder $query): void
    {
        $query->orderByRaw(UsageLevel::orderSql($query->qualifyColumn('usage_level')));
    }

    /**
     * The doctor's catalogue order: categories as in the tree (Hip › Femoral Stems, Hip ›
     * Modular Femoral Heads, Hip › Acetabular Cups…), inside each one the supplier
     * workbook's order, then SKU. Products without a category or position come last.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeInCatalogOrder(Builder $query): void
    {
        static::applyCatalogOrder($query);
    }

    /**
     * The same order on any products query (e.g. a table's default sort).
     *
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    public static function applyCatalogOrder(Builder $query): Builder
    {
        return $query->orderByRaw(Category::treeOrderSql($query->qualifyColumn('category_id')))
            ->orderByRaw($query->qualifyColumn('catalog_position').' IS NULL')
            ->orderBy($query->qualifyColumn('catalog_position'))
            ->orderBy($query->qualifyColumn('sku'));
    }

    public function isSerialTracked(): bool
    {
        return $this->tracking_type === TrackingType::Serial;
    }

    /**
     * "KN-TIB-5 — Tibial tray (Size 5)"
     */
    public function label(): string
    {
        $size = filled($this->size) ? " ({$this->size})" : '';

        return "{$this->sku} — {$this->name}{$size}";
    }

    public function minStockFor(Branch|int $branch): int
    {
        $branchId = $branch instanceof Branch ? $branch->id : $branch;

        $setting = $this->relationLoaded('branchSettings')
            ? $this->branchSettings->firstWhere('branch_id', $branchId)
            : $this->branchSettings()->where('branch_id', $branchId)->first();

        return $setting->min_stock ?? $this->min_stock_default;
    }
}
