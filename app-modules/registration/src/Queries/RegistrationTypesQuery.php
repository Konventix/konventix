<?php

declare(strict_types=1);

namespace Konventix\Registration\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;
use Konventix\Registration\Actions\Imports\ImportRegistrationType;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\RegistrationType;

/**
 * The brand's registration types with the import reference (when one was
 * recorded) as a `reference` column. Optional argument: an event id.
 *
 * @implements Query<RegistrationType>
 */
final class RegistrationTypesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::ViewRegistrations;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $eventId = $arguments[0] ?? null;

        return RegistrationType::query()
            ->select('registration_types.*')
            ->addSelect(['reference' => DB::table('external_references')
                ->select('reference')
                ->whereColumn('entity_id', 'registration_types.id')
                ->where('entity_type', ImportRegistrationType::ENTITY)
                ->orderBy('created_at')
                ->limit(1)])
            ->with('quotas')
            ->when($eventId !== null, fn (Builder $query) => $query->where('event_id', $eventId))
            ->orderBy('name')
            ->orderBy('id');
    }
}
