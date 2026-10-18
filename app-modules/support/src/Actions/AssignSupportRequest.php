<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Support\Actions\Concerns\ChecksSupportScope;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Lookups\TriageHolders;
use Konventix\Support\Models\SupportRequest;

/**
 * Who owns a report (design §9.2).
 *
 * Deliberately the smallest Action in the module, and deliberately still an
 * Action: the write is a transaction and the controller translates HTTP,
 * nothing more (CLAUDE_extra). Assignment changes no state, sends no mail
 * and emits **no domain event** — there is nothing another module could
 * usefully do with "Anna took this one", and §10.4 fixes Support's public
 * contract at four events. The audit trail still gets an entry, through
 * `AuditRecorder`, recorded here: that is the explicit half of the hybrid
 * trail (Round 6, D-BATCH), recorded after the transaction so an audit
 * write can never take part in a rollback.
 *
 * Null is a first-class argument, not an absent one: handing a report back
 * to the pile is the same act as taking it.
 *
 * The assignee is a plain ULID with no foreign key (ADR-0014): the account
 * lives in Identity and this module may not read it. Whether the id belongs
 * to somebody who may triage is answered by `PermissionHolders` before we
 * get here — and a person later stripped of the capability keeps the row
 * they are named on, because the row is a record of what happened.
 */
final class AssignSupportRequest implements AuthorizesRows, AuthorizingAction
{
    use ChecksSupportScope;

    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly TriageHolders $triageHolders,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::TriageRequests;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(SupportRequest $request, ?string $assigneeUserId): SupportRequest
    {
        // The picker offers triage holders, and this checks the same list
        // rather than trusting the id that arrives: a report assigned to
        // somebody who cannot open it is a report nobody is working on.
        if ($assigneeUserId !== null && ! in_array($assigneeUserId, $this->triageHolders->forBrand($request->filed_on_brand_id), true)) {
            throw ValidationException::withMessages([
                'assignedToUserId' => __('That account cannot triage reports here.'),
            ]);
        }

        $previous = $request->assigned_to_user_id;

        if ($previous !== $assigneeUserId) {
            DB::transaction(function () use ($request, $assigneeUserId): void {
                $request->assigned_to_user_id = $assigneeUserId;
                // An assignment is a reaction (D-ESC-05).
                $request->save();

                // A targeted update: a stale model that believes the clock is
                // already clear would skip it in save().
                $request->newQuery()->whereKey($request->getKey())->update(['next_escalation_at' => null]);
                $request->next_escalation_at = null;
                $request->syncOriginalAttribute('next_escalation_at');
            });
        }

        // After the transaction, where an audit write can never take part in
        // a rollback (Round 6, D-BATCH); recorded for an unchanged assignee
        // too, as the controller always did.
        $this->audit->record(
            action: 'support.request.assigned',
            subjectId: (string) $request->getKey(),
            brandId: $request->filed_on_brand_id,
            context: ['from' => $previous, 'to' => $assigneeUserId],
        );

        return $request;
    }
}
