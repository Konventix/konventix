<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\CheckpointLaneFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One lane ("Spur") of a door checkpoint (#655, D-BDG-13): the place a
 * scanner and a label printer are paired, so a visitor's label comes out
 * where they were scanned. Like a checkpoint it carries no policy; it only
 * says which devices and stations belong together. Deleting a lane releases
 * them back to the checkpoint (`nullOnDelete`); deleting the checkpoint takes
 * its lanes with it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $checkpoint_id
 * @property string $name
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class CheckpointLane extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CheckpointLaneFactory> */
    use HasFactory, HasUlids;

    protected $table = 'admission_checkpoint_lanes';

    protected $fillable = [
        'checkpoint_id',
        'name',
        'sort_order',
    ];

    /**
     * @return BelongsTo<Checkpoint, $this>
     */
    public function checkpoint(): BelongsTo
    {
        return $this->belongsTo(Checkpoint::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    protected static function newFactory(): CheckpointLaneFactory
    {
        return CheckpointLaneFactory::new();
    }
}
