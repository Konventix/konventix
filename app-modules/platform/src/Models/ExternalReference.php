<?php

declare(strict_types=1);

namespace Konventix\Platform\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Which entity an external system's identifier became. Not BelongsToBrand:
 * the registry answers explicitly by brand id (null for operator-wide).
 *
 * @property string $id
 * @property string|null $brand_id
 * @property string $source
 * @property string $entity_type
 * @property string $reference
 * @property string $entity_id
 */
class ExternalReference extends Model
{
    use HasUlids;

    public $timestamps = false;

    protected $table = 'external_references';

    protected $fillable = ['brand_id', 'source', 'entity_type', 'reference', 'entity_id'];
}
