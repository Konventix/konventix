<?php

declare(strict_types=1);

namespace Konventix\Support\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Support\Actions\Concerns\ChecksSupportScope;
use Konventix\Support\Enums\Permission;
use Konventix\Support\Models\SupportRequest;

/**
 * The free-text pointer at whatever tracker the operator really works in
 * (design §9.2).
 *
 * The module's SPEC fixes the scope ceiling here and this Action keeps it:
 * `external_reference` is a string, not an integration. No URL rule, no
 * issue-number pattern, no lookup — a deployment that tracks bugs in GitLab
 * writes `#306`, one that tracks them in a spreadsheet writes a row number,
 * and neither has to wait for a release.
 *
 * Blank clears it, so the field behaves the way its input does. No domain
 * event: nothing outside this module could act on it, and §10.4 fixes the
 * public contract at four events. The audit entry is written here, after
 * the transaction (Round 6, D-BATCH).
 */
final class SetExternalReference implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksSupportScope;

    public function __construct(private readonly AuditRecorder $audit) {}

    public static function capability(): BackedEnum
    {
        return Permission::TriageRequests;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    public function handle(SupportRequest $request, ?string $reference): SupportRequest
    {
        $reference = $reference === null || trim($reference) === '' ? null : trim($reference);
        $previous = $request->external_reference;

        if ($previous !== $reference) {
            DB::transaction(function () use ($request, $reference): void {
                $request->external_reference = $reference;
                $request->save();
            });
        }

        // The explicit half of the hybrid trail, written here after the
        // transaction (Round 6, D-BATCH) and — like the controller before —
        // also for a save that changed nothing.
        $this->audit->record(
            action: 'support.request.external-reference-set',
            subjectId: (string) $request->getKey(),
            brandId: $request->filed_on_brand_id,
            context: ['from' => $previous, 'to' => $request->external_reference],
        );

        return $request;
    }
}
