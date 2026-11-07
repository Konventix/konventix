<?php

declare(strict_types=1);

namespace Konventix\Compliance\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Models\Scopes\BrandScope;

/**
 * Compliance's contribution about its own rows — the module that orchestrates
 * the fan-out taking part in it like everyone else.
 *
 * Export matters here: what a person agreed to, when, and which requests they
 * filed is exactly the record Art. 15 entitles them to see, and it is the
 * record this module is otherwise asking every other module to produce.
 *
 * **Deletion deliberately leaves both rows alone.** A consent record is the evidence
 * that consent was given (Art. 7(1) requires the controller to be able to
 * demonstrate it) and a subject request is the evidence that the request was
 * handled within its deadline. Deleting either to satisfy a deletion request
 * would destroy the proof that the deletion request was honoured — the one
 * self-defeating outcome in the whole fan-out. Neither row carries a name or
 * an address when the subject has an account: it is a ULID pointing at
 * Identity's tombstone. A request about a bare address (an email-only
 * subject, ADR-0050 §3) does keep that address in `subject_email`, on
 * purpose: it is the only identifier such a request has, and
 * `compliance:reapply-deletions` needs it to erase that address again after a
 * backup restore (#700, #701). What the request keeps is the proof it was
 * honoured, which outlives the data it erased.
 *
 * The audit trail is different: it is evidence of *what was done*, not of the
 * erasure, so the one thing in it that is the person's own data — the old and
 * new address of an operator's address change — is scrubbed (#701). The entry
 * itself (who, when, whether marked verified) stays.
 */
final class ComplianceGdprHandler implements GdprHandler
{
    public function module(): string
    {
        return 'compliance';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        $subjectId = $subject->userId;

        return [
            'consents' => Consent::withoutBrandScope()
                ->where('subject_id', $subjectId)
                // Escapes BrandScope on both hops: an operator-wide policy
                // and its version carry no `brand_id` (#76), and a fan-out
                // runs operator-wide anyway (ADR-0050).
                ->with([
                    'policyVersion' => fn ($query) => $query->withoutGlobalScope(BrandScope::class)
                        ->with(['policy' => fn ($inner) => $inner->withoutGlobalScope(BrandScope::class)]),
                ])
                ->orderBy('granted_at')
                ->get()
                ->map(fn (Consent $consent): array => [
                    'policy' => $consent->policyVersion->policy->slug,
                    'version' => $consent->policyVersion->version,
                    'granted_at' => $consent->granted_at->toIso8601String(),
                    'withdrawn_at' => $consent->withdrawn_at?->toIso8601String(),
                    'capture_context' => $consent->capture_context,
                    // The purchase a checkout consent was given for (#192), null for every other capture.
                    'order_id' => is_string($consent->binding_context['order_id'] ?? null) ? $consent->binding_context['order_id'] : null,
                ])
                ->all(),
            'subject_requests' => DataSubjectRequest::query()
                ->where('subject_id', $subjectId)
                ->orderBy('created_at')
                ->get()
                ->map(fn (DataSubjectRequest $request): array => [
                    'type' => $request->type->value,
                    'state' => $request->state->value,
                    'opened_at' => $request->created_at?->toIso8601String(),
                    'deadline_at' => $request->deadline_at->toIso8601String(),
                    'closed_at' => $request->closed_at?->toIso8601String(),
                    'reason_code' => $request->reason_code,
                ])
                ->all(),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        // Consents and requests stay — see the class docblock. The one thing
        // erased is a token entry's pointer at the person who issued it
        // (ADR-0073): the entry itself remains, naming the token.
        if ($subject->userId !== null) {
            AuditLogEntry::query()
                ->where('on_behalf_of_user_id', $subject->userId)
                ->update(['on_behalf_of_user_id' => null]);

            $this->scrubAddressChanges($subject->userId);
        }
    }

    /**
     * `identity.email.changed-by-operator` carries both addresses in clear
     * text (Identity SPEC, decision U10). Spec U10 kept them beyond an
     * erasure on the audit trail's own 36-month clock; they are the erased
     * person's addresses, though, and the account itself is scrubbed, so they
     * go with it. Null rather than a marker: the console renders a missing
     * key as absent, and a replay finds nothing to rewrite.
     */
    private function scrubAddressChanges(string $userId): void
    {
        AuditLogEntry::query()
            ->where('action', 'identity.email.changed-by-operator')
            ->where('subject_id', $userId)
            ->each(function (AuditLogEntry $entry): void {
                $context = $entry->context ?? [];

                if (($context['old_email'] ?? null) === null && ($context['new_email'] ?? null) === null) {
                    return;
                }

                $context['old_email'] = null;
                $context['new_email'] = null;

                $entry->forceFill(['context' => $context])->save();
            });
    }
}
