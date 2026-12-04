<?php

namespace App\Models;

use App\Enums\Specialty;
use App\Models\Concerns\TracksAuthor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
 * @property ?list<string> $specialties Where it works: arthroplasty, trauma, spine, sport_medicine
 * @property int $sort
 * @property bool $is_active
 */
class Brand extends Model
{
    use LogsActivity;
    use TracksAuthor;

    protected $fillable = ['parent_id', 'name', 'country', 'specialties', 'sort', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'specialties' => 'array', 'sort' => 'integer'];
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
        return $this->hasMany(Brand::class, 'parent_id')->orderBy('sort')->orderBy('name');
    }

    /** @return HasMany<KitType, $this> */
    public function kitTypes(): HasMany
    {
        return $this->hasMany(KitType::class);
    }

    public function worksIn(Specialty $specialty): bool
    {
        return in_array($specialty->value, (array) $this->specialties, true);
    }

    /**
     * This company and the companies inside it (ENOVIS → LimaCorporate, Mathys…).
     *
     * @return list<int>
     */
    public function withChildrenIds(): array
    {
        return [$this->id, ...$this->children()->pluck('id')->all()];
    }

    /** @param Builder<Brand> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }
}
