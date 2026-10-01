<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Platform\Enums\Permission;
use Konventix\Registration\Actions\Imports\ImportRegistration;
use Konventix\Registration\Models\Registration;

/**
 * The registrations one source imported into one brand, with the reference
 * they came in under.
 *
 * @implements Query<Registration>
 */
final class ImportedRegistrationsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        [$source, $brandId] = $arguments;

        return Registration::query()
            ->join('external_references as r', 'r.entity_id', '=', 'registrations.id')
            ->where('r.entity_type', ImportRegistration::ENTITY)
            ->where('r.source', $source)
            ->where('r.brand_id', $brandId)
            ->select('registrations.*', 'r.reference')
            ->orderBy('registrations.id');
    }
}
