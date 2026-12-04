<?php

namespace App\Models;

use App\Enums\Specialty;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A specialty a company works in, and its place there (Trauma: 1 Mikron, 2 Covision…).
 *
 * @property int $id
 * @property int $brand_id
 * @property Specialty $specialty
 * @property int $sort
 */
class BrandSpecialty extends Model
{
    protected $fillable = ['brand_id', 'specialty', 'sort'];

    protected function casts(): array
    {
        return ['specialty' => Specialty::class, 'sort' => 'integer'];
    }

    /** @return BelongsTo<Brand, $this> */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }
}
