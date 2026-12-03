<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One row of the cell-to-city cache (D359): the geohash-5 cell `geohash`
 * resolves to the canonical city `city_id`.
 *
 * Written only by CityRegistryService::resolveForCell(), the first time a
 * cell is resolved, and never edited afterwards; CityMergeService
 * re-points the rows of a merged hub to the surviving one. A resolution
 * reads this table first, so a cell costs exactly one upstream request —
 * ever. The rows follow their city on delete (FK cascade), so a mapping
 * cannot outlive the hub it points at.
 *
 * The cell is the primary key: a cell identifies its row, so there is no
 * platform uuid (the same shape as CityHubSetting's `key`). A mapping is
 * written once, so there is no updated_at.
 *
 * @property string $geohash
 * @property string $city_id
 * @property Carbon|null $created_at
 */
class CityCell extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $primaryKey = 'geohash';

    protected $guarded = [];

    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'city_id' => 'string',
            'created_at' => 'datetime',
        ];
    }

    /**
     * The canonical city this cell resolves to.
     *
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }
}
