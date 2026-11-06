<?php

declare(strict_types=1);

namespace Konventix\Registration\Actions;

use BackedEnum;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Registration\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Registration\Enums\Permission;
use Konventix\Registration\Models\Registration;
use Throwable;

/**
 * Approves a selection of submitted registrations, each one through
 * `ApproveRegistration` (TODO.md "bulk approval"). The console's bulk button
 * and the token API's `registrations:approve` share this loop (#738); it used
 * to sit in the console controller.
 *
 * `ApproveRegistration` owns the guards, so a mixed selection approves what it
 * legally can and reports the rest as skipped. A row the Action no longer
 * finds, or one in the wrong state, is skipped like any other refusal and the
 * selection runs on. Authorization is not a refusal to skip: every row must be
 * in the caller's console scope (the row half, addendum §2.2) or the whole
 * call is a 403, and a caller without `approve-registrations` never gets here.
 *
 * Approving mails the buyer (`MailOnRegistrationApproved`) and may confirm the
 * registration, which reaches Commerce and Admission: it cannot be undone from
 * here, and it is not `DryRunSafe`.
 */
final class BulkApproveRegistrations implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly ApproveRegistration $approve) {}

    public static function capability(): BackedEnum
    {
        return Permission::ApproveRegistrations;
    }

    /**
     * The selection is the first argument (`handle()`'s `$registrations`).
     */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $registrations = $arguments['registrations'] ?? $arguments[0] ?? null;

        return is_array($registrations) && $registrations !== [] && $this->mayActOnRows($actor, ...$registrations);
    }

    /**
     * @param  list<Registration>  $registrations  found through `RegistrationsQuery`
     * @param  string|null  $approvedByUserId  the person; null for an API token, which the audit entry names
     * @return array{approved: list<string>, skipped: list<string>} ids by outcome
     */
    public function handle(array $registrations, ?string $approvedByUserId): array
    {
        $approved = [];
        $skipped = [];

        foreach ($registrations as $registration) {
            try {
                $this->approve->handle($registration, $approvedByUserId);
                $approved[] = (string) $registration->getKey();
            } catch (Throwable) {
                $skipped[] = (string) $registration->getKey();
            }
        }

        return ['approved' => $approved, 'skipped' => $skipped];
    }
}
