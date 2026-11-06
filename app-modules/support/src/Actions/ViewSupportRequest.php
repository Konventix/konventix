<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Support\Actions\Concerns\ChecksSupportScope;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportRequest;

/**
 * Opening one report, for the console's detail page and the token API alike
 * (#683). Two things happen when somebody opens it, and both used to sit in
 * the console controller, where an endpoint calling only the Query would have
 * skipped them:
 *
 * - the first staff open moves `received → seen` ({@see MarkSupportRequestSeen}),
 *   with the audit, the metric and the stopped escalation that move carries;
 * - the reporter's unmasked contact is handed over only to an actor holding
 *   `support.view-reporter-contact`, and the disclosure is recorded every
 *   single time (§10.8), in the same breath as fetching it.
 *
 * Returns the contact (the address of a guest, else the account id), or null
 * when the actor may not see it or the report has none. Without the capability
 * nothing is recorded, because nothing was disclosed.
 */
final class ViewSupportRequest implements AuthorizesRows, AuthorizingAction
{
    use ChecksSupportScope;

    public function __construct(
        private readonly MarkSupportRequestSeen $markSeen,
        private readonly AuditRecorder $audit,
        private readonly ActorContext $actors,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ViewRequests;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(SupportRequest $request, ?string $actorUserId = null): ?string
    {
        $this->markSeen->handle($request, $actorUserId);

        if (! ($this->actors->current()?->can(Permission::ViewReporterContact) ?? false)) {
            return null;
        }

        $contact = $request->email ?? $request->user_id;

        if ($contact === null) {
            return null;
        }

        $this->audit->record(
            action: 'support.reporter-contact.viewed',
            subjectId: (string) $request->getKey(),
            brandId: $request->filed_on_brand_id,
            context: ['kind' => $request->email !== null ? 'email' : 'account'],
        );

        return $contact;
    }
}
