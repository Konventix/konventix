<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Events\RegistrationActionRecorded;
use Konventix\Registration\Models\InvitationToken;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Deletes an offer nobody has touched. Anything that references the type —
 * registrations (restrict FK), quota links, invitation tokens and waitlist
 * entries (both cascade, so deleting would destroy them) — makes it `in_use`.
 * The API's problem renderer maps that message to `409 in_use`; Registration
 * may not name Extensibility's exception type.
 */
final class DeleteUnusedRegistrationType implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManageRegistrationTypes;
    }

    /** Addendum §2.2: the type's brand must be in the console scope. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function handle(RegistrationType $type): void
    {
        DB::transaction(function () use ($type): void {
            // Locks the row so a concurrent registration cannot slip in
            // between the checks and the delete.
            RegistrationType::withoutGlobalScopes()->whereKey($type->getKey())->lockForUpdate()->first();

            $inUse = Registration::withoutGlobalScopes()->where('registration_type_id', $type->getKey())->exists()
                || DB::table('registration_type_quota')->where('registration_type_id', $type->getKey())->exists()
                || InvitationToken::withoutGlobalScopes()->where('registration_type_id', $type->getKey())->exists()
                || WaitlistEntry::withoutGlobalScopes()->where('registration_type_id', $type->getKey())->exists();

            if ($inUse) {
                throw new ConflictHttpException('in_use');
            }

            $type->delete();

            AfterCommit::dispatch(new RegistrationActionRecorded('registration.type-deleted', (string) $type->getKey(), $type->brand_id, ['name' => $type->name]));
        });
    }
}
