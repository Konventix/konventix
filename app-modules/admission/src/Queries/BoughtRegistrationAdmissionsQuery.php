<?php

declare(strict_types=1);

namespace Konventix\Admission\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The live admissions one registration granted, for the person who bought
 * them (design §4.1, §7, #292 §4.4): the buyer's combined ticket file and
 * the ticket manager on the registration page. Decided entirely on
 * Admission's own `buyer_user_id` — never a Registration table (ADR-0004) —
 * so a stranger, a registration id this module never heard of and a
 * registration whose every admission was revoked all read nothing (§5 #2).
 *
 * @implements Query<Admission>
 */
final class BoughtRegistrationAdmissionsQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /**
     * @param  mixed  ...$arguments  `string $registrationId`
     */
    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $registrationId = (string) ($arguments[0] ?? $arguments['registrationId'] ?? '');

        if ($actor->type !== ActorType::User || $registrationId === '') {
            return Admission::query()->whereRaw('1 = 0');
        }

        return Admission::query()
            ->where('registration_id', $registrationId)
            ->where('buyer_user_id', $actor->id)
            ->where('state', '!=', AdmissionState::Revoked);
    }
}
