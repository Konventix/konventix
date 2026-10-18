<?php

declare(strict_types=1);

namespace Konventix\Admission\Listeners;

use Konventix\Admission\Actions\IssueAdmissionsForRegistration;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Registration\Events\RegistrationAmended;

/**
 * The delta counterpart to `IssueAdmissionsOnRegistrationConfirmed`
 * (ADR-0036): grants were added to an already-confirmed registration, so
 * issue exactly those and nothing else. Registered in
 * `Konventix\Admission\Providers\AdmissionServiceProvider::registerListeners()`.
 *
 * The payload's `grants` are only the *added* grants, and `amendmentId`
 * scopes the idempotency check — so this can safely fire against a
 * registration that already has admissions from its original confirmation,
 * and a replay of the same amendment still issues nothing new.
 *
 * Like its sibling, it imports exactly one foreign class, from the
 * `Registration\Events\` sub-namespace that is the sanctioned public
 * contract (ADR-0004); `tests/RegistrationCommerceImportBoundaryTest.php`
 * enforces that boundary. Everything past this line sees scalars only.
 */
final class IssueAdmissionsOnRegistrationAmended
{
    /**
     * Dispatched as `admission:issue-for-registration` (ADR-0015 step 2, §3.4); the
     * dispatcher is resolved here, not injected
     * (`.ai/rules/listeners.md`).
     */
    public function handle(RegistrationAmended $event): void
    {
        app(ActionDispatcher::class)->as(Actor::system('admission:issue-for-registration'))->dispatch(
            IssueAdmissionsForRegistration::class,
            registrationId: $event->registrationId,
            eventId: $event->eventId,
            brandId: $event->brandId,
            registrantUserId: $event->registrantUserId,
            grants: $event->grants,
            amendmentId: $event->amendmentId,
        );
    }
}
