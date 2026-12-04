<?php

namespace App\Models;

use App\Enums\Specialty;
use App\Models\Concerns\HasCleanTranslations;
use App\Models\Concerns\TracksAuthor;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Product category (tree: "Implants › Knee").
 *
 * @property int $id
 * @property ?int $parent_id
 * @property ?Specialty $specialty
 * @property string $code
 * @property string $name
 * @property bool $is_active
 */
class Category extends Model
{
    use HasCleanTranslations;
    use LogsActivity;
    use TracksAuthor;

    /** @var list<string> */
    public array $translatable = ['name'];

    protected $fillable = ['parent_id', 'specialty', 'code', 'name', 'is_active', 'sort'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort' => 'integer',
            'specialty' => Specialty::class,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Category $category) {
            $category->code = mb_strtoupper(trim($category->code));
        });
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->useLogName('catalog')->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    /** @return BelongsTo<Category, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /** @return HasMany<Category, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    /** @return HasMany<Product, $this> */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** @param Builder<Category> $query */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * Category id → specialty: the category's own, else the nearest parent's (null when none
     * up the tree has one). The same rule the reports use for a product's specialty.
     *
     * @return array<int, ?Specialty>
     */
    public static function specialtyMap(): array
    {
        $categories = static::query()->get(['id', 'parent_id', 'specialty'])->keyBy('id');
        $map = [];

        foreach ($categories as $id => $category) {
            $seen = [];
            $node = $category;

            // Walk up until a specialty is found (guarding against a loop in bad data).
            while ($node !== null && $node->specialty === null && $node->parent_id !== null && ! isset($seen[$node->id])) {
                $seen[$node->id] = true;
                $node = $categories->get($node->parent_id);
            }

            $map[$id] = $node?->specialty;
        }

        return $map;
    }

    /**
     * "Implants › Knee"
     */
    public function path(): string
    {
        $names = [$this->name];
        $parent = $this->parent;
        $guard = 0;

        while ($parent !== null && $guard++ < 10) {
            array_unshift($names, $parent->name);
            $parent = $parent->parent;
        }

        return implode(' › ', $names);
    }

    /**
     * SQL ranking a category id column in tree order — each parent, then its children by
     * `sort` — e.g. Hip › Femoral Stems, Hip › Modular Femoral Heads, Hip › Acetabular Cups,
     * Knee › … No category sorts last.
     */
    public static function treeOrderSql(string $column): string
    {
        $all = static::query()->orderBy('sort')->orderBy('id')->get(['id', 'parent_id']);
        $children = $all->groupBy(fn (Category $c) => $c->parent_id ?? 0);
        $ranked = [];

        $walk = function (int $parentId, int $depth) use (&$walk, &$ranked, $children): void {
            foreach ($children->get($parentId, []) as $category) {
                if (isset($ranked[$category->id]) || $depth > 10) {
                    continue;
                }

                $ranked[$category->id] = count($ranked) + 1;
                $walk($category->id, $depth + 1);
            }
        };

        $walk(0, 0);

        // A category whose parent chain is broken still gets a place, after the tree.
        foreach ($all as $category) {
            $ranked[$category->id] ??= count($ranked) + 1;
        }

        if ($ranked === []) {
            // Never a bare number: databases read "ORDER BY 0" as a column position.
            return "({$column} IS NULL)";
        }

        $cases = collect($ranked)->map(fn (int $rank, int $id) => 'WHEN '.$id.' THEN '.$rank)->implode(' ');

        return "CASE {$column} {$cases} ELSE ".(count($ranked) + 1).' END';
    }

    /**
     * id => "Implants › Knee", for selects.
     *
     * @return array<int, string>
     */
    public static function options(): array
    {
        return static::query()->active()->with('parent.parent')->orderBy('sort')->get()
            ->mapWithKeys(fn (Category $c) => [$c->id => $c->path()])
            ->sort()
            ->all();
    }
}
