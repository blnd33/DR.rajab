<?php

namespace App\Models;

use App\Enums\Specialty;
use App\Models\Concerns\TracksAuthor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Brand / manufacturer (names are proper nouns — not translated).
 *
 * @property int $id
 * @property string $name
 * @property ?string $country
 * @property ?int $parent_id The company it belongs to (LimaCorporate → ENOVIS)
 * @property bool $shows_companies The Items list opens it on the companies inside it (ENOVIS); off, they are shown with it (Covision / Ortopro / Tipsan)
 * @property bool $is_active
 */
class Brand extends Model
{
    use LogsActivity;
    use TracksAuthor;

    protected $fillable = ['parent_id', 'name', 'country', 'shows_companies', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'shows_companies' => 'boolean'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('catalog')->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @return BelongsTo<Brand, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'parent_id');
    }

    /** @return HasMany<Brand, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Brand::class, 'parent_id')->orderBy('name');
    }

    /**
     * Where it works, with its place there.
     *
     * @return HasMany<BrandSpecialty, $this>
     */
    public function specialties(): HasMany
    {
        return $this->hasMany(BrandSpecialty::class)->orderBy('sort');
    }

    /**
     * The groups it sells (Plates → Cranial Plates, Hip…): shown in the Items list even before
     * its items are in the system.
     *
     * @return BelongsToMany<Category, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'brand_category');
    }

    /** @return HasMany<KitType, $this> */
    public function kitTypes(): HasMany
    {
        return $this->hasMany(KitType::class);
    }

    public function worksIn(Specialty $specialty): bool
    {
        return $this->placeIn($specialty) !== null;
    }

    /**
     * Its place in a specialty (1 = first), null when it does not work there.
     */
    public function placeIn(Specialty $specialty): ?int
    {
        return $this->specialties->first(fn (BrandSpecialty $s) => $s->specialty === $specialty)?->sort;
    }

    /**
     * This company and the companies inside it (ENOVIS → LimaCorporate, Mathys…).
     *
     * @return list<int>
     */
    public function withChildrenIds(): array
    {
        $ids = [$this->id];

        // Two levels at most in practice; a guard against a loop all the same.
        for ($i = 0; $i < count($ids) && $i < 100; $i++) {
            foreach (Brand::query()->where('parent_id', $ids[$i])->pluck('id') as $child) {
                if (! in_array($child, $ids, true)) {
                    $ids[] = $child;
                }
            }
        }

        return $ids;
    }

    /** @param Builder<Brand> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
