<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\IssuedAdmission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The admission issued for a registration (#360), which the POS page polls
 * after booking a payment. Read under the booking capability. Argument `[0]`
 * is the list of brand ULIDs (the row authorization, ADR-0015), `[1]` the
 * registration ULID. Callers take `->first()`; null means "not issued yet".
 *
 * @implements Query<IssuedAdmission>
 */
final class AdmissionForRegistrationQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Permission::BookPayment;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        /** @var list<string> $brandIds */
        $brandIds = $arguments[0] ?? [];
        $registrationId = (string) ($arguments[1] ?? '');

        return IssuedAdmission::withoutBrandScope()
            ->whereIn('brand_id', $brandIds)
            ->where('registration_id', $registrationId)
            ->orderBy('issued_at');
    }
}
