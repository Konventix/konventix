<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Labels\LabelStationActor;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\LabelStation;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The jobs of ONE label station (argument `[0]`: the `LabelStation` its token
 * named), for the station's own actor only. A job of another station never
 * resolves, so the API answers 404 and confirms nothing (#655).
 *
 * @implements Query<LabelJob>
 */
final class LabelStationJobsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var LabelStation $station */
        $station = $arguments[0];

        if ($actor->type !== ActorType::System || $actor->id !== LabelStationActor::NAME) {
            return LabelJob::withoutBrandScope()->whereRaw('1 = 0');
        }

        return LabelJob::withoutBrandScope()
            ->where('brand_id', $station->brand_id)
            ->where('label_station_id', $station->id);
    }
}
