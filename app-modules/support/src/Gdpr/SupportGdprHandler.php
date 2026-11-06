<?php

declare(strict_types=1);

namespace Konventix\Support\Gdpr;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Support\Escalation\LegacyEscalationIds;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Models\SupportRequestMessage;

/**
 * Support's contribution to a subject request (design §10.5, D-SUP-08).
 *
 * **It answers for an e-mail-only subject, which most handlers cannot.**
 * A guest report is personal data held about somebody we never gave an
 * account, and the address is the only handle there is — so an
 * address-backed `SubjectRef` finds reports here where it finds nothing in
 * most other modules (ADR-0050 §3). An account-backed subject is matched on
 * `user_id` alone: the address that would also match lives in Identity, and
 * this module may not read another module's model (ADR-0004). Compliance
 * dispatches the fan-out per subject, so a person who wants both halves is
 * one whose account and address are both known to Compliance.
 *
 * **No `withoutBrandScope()` anywhere, on purpose.** The rule for handlers
 * is "query with `withoutBrandScope()` and no brand filter" because a
 * subject is a person, not a person-at-a-brand — and Support's tables are
 * already unscoped: `filed_on_brand_id` is provenance, not a scope
 * ({@see SupportRequest}). A subject's reports therefore come back across
 * every brand and the console, with no escape hatch needed.
 *
 * **Deletion keeps the row.** Both modes behave identically and neither
 * deletes: the report is the operator's record that something was broken on
 * a given release at a given URL, and that record is not about the person.
 * What is about the person goes — the account id, the address, what they
 * typed here and in their own messages, the user agent, the viewport, the
 * visit buffer and the captured client error. What survives is an incident
 * with a correlation id and no reporter. Retention takes the rest of it
 * after the window (`support:purge-requests`).
 *
 * **The escalation's rollback copy (#649 AP4).** Staff accounts are named in
 * the escalation tables of 0.36 — stage and group members, and the notified
 * and skipped lists of the reached stages. The data migration of 0.37.0
 * copied them to Messaging's chains, whose GDPR handler erases and exports
 * them there; the copy that stays here until #654 (for a rollback) would
 * otherwise keep naming an erased account. So an account-backed subject is
 * taken out of it the same way — membership rows deleted, the id stripped
 * from every list — and the export lists what the copy still holds about
 * them. An address-backed subject is never in it: only accounts are paged.
 *
 * Both methods are idempotent: a second run finds the fields already null
 * and the bodies already replaced, and changes nothing.
 */
final class SupportGdprHandler implements GdprHandler
{
    /**
     * What a scrubbed text says. A fixed sentence rather than an empty
     * string, so a console reading the row later can tell "erased on
     * request" from "somebody sent an empty report".
     */
    public const string REMOVED = '[removed on request]';

    public function module(): string
    {
        return 'support';
    }

    public function exportFor(SubjectRef $subject): array
    {
        $requests = $this->requestsFor($subject);
        $legacy = $subject->isAccountBacked() ? $this->legacyEscalationExport((string) $subject->userId) : [];

        if ($requests === []) {
            return $legacy;
        }

        return [
            ...$legacy,
            'support_requests' => array_map(
                fn (SupportRequest $request): array => [
                    'reference' => $request->reference(),
                    'filed_on_brand_id' => $request->filed_on_brand_id,
                    'categories' => $request->categories,
                    'message' => $request->message,
                    'state' => $request->state->value,
                    'contact_consent' => $request->contact_consent,
                    'external_reference' => $request->external_reference,
                    // Minus the user agent: a browser fingerprint answers a
                    // question nobody asked (design §10.5).
                    'context' => $request->context->toExportArray(),
                    'created_at' => $request->created_at?->toIso8601String(),
                    'seen_at' => $request->seen_at?->toIso8601String(),
                    'closed_at' => $request->closed_at?->toIso8601String(),
                    // The person's own messages only. A staff note is the
                    // operator's internal handling, never the reporter's
                    // data, and an external reply is ours to have written.
                    'my_messages' => $this->ownMessagesOf($request, $subject),
                ],
                $requests,
            ),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if ($subject->isAccountBacked()) {
            $this->eraseFromLegacyEscalation((string) $subject->userId);
        }

        $requests = $this->requestsFor($subject);

        if ($requests === []) {
            return;
        }

        DB::transaction(function () use ($requests, $subject): void {
            foreach ($requests as $request) {
                // The author id is what identifies the person's own
                // messages, so they are scrubbed before it is nulled.
                $this->messageQueryFor($request, $subject)->update(['body' => self::REMOVED]);

                $request->forceFill([
                    'user_id' => null,
                    'email' => null,
                    'message' => self::REMOVED,
                    'context' => $request->context->withoutPersonalData(),
                ])->save();
            }
        });
    }

    /**
     * What the escalation's rollback copy holds about an account (class
     * docblock): the stages and groups it is a member of, and the reached
     * stages that notified or skipped it. Empty keys are left out, so a
     * person who was never paged sees nothing about it.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function legacyEscalationExport(string $userId): array
    {
        $stages = array_values(DB::table('support_escalation_stage_members')
            ->join('support_escalation_stages', 'support_escalation_stages.id', '=', 'support_escalation_stage_members.stage_id')
            ->where('support_escalation_stage_members.user_id', $userId)
            ->orderBy('support_escalation_stages.position')
            ->pluck('support_escalation_stages.position')
            ->map(fn (mixed $position): array => ['stage' => (int) $position])
            ->all());

        $groups = array_values(DB::table('support_escalation_group_members')
            ->join('support_escalation_groups', 'support_escalation_groups.id', '=', 'support_escalation_group_members.group_id')
            ->where('support_escalation_group_members.user_id', $userId)
            ->orderBy('support_escalation_groups.name')
            ->pluck('support_escalation_groups.name')
            ->map(fn (mixed $name): array => ['name' => (string) $name])
            ->all());

        $reached = array_values($this->legacyRunsNaming($userId)
            ->orderBy('escalated_at')
            ->get(['support_request_id', 'stage_position', 'notified_user_ids', 'escalated_at'])
            ->map(fn (object $row): array => [
                'reference' => Str::upper(Str::substr((string) $row->support_request_id, -8)),
                'stage' => (int) $row->stage_position,
                'escalated_at' => CarbonImmutable::parse((string) $row->escalated_at)->toIso8601String(),
                'notified' => in_array($userId, LegacyEscalationIds::fromJson($row->notified_user_ids), true),
            ])
            ->all());

        return array_filter([
            'escalation_stage_memberships' => $stages,
            'escalation_group_memberships' => $groups,
            'escalation_notices' => $reached,
        ], fn (array $rows): bool => $rows !== []);
    }

    /**
     * Takes an account out of the escalation's rollback copy (class
     * docblock). The rows stay; only the person leaves them.
     */
    private function eraseFromLegacyEscalation(string $userId): void
    {
        DB::transaction(function () use ($userId): void {
            DB::table('support_escalation_stage_members')->where('user_id', $userId)->delete();
            DB::table('support_escalation_group_members')->where('user_id', $userId)->delete();

            $without = static fn (mixed $json): string => json_encode(array_values(array_filter(
                LegacyEscalationIds::fromJson($json),
                static fn (string $id): bool => $id !== $userId,
            )), JSON_THROW_ON_ERROR);

            foreach ($this->legacyRunsNaming($userId)->get(['id', 'notified_user_ids', 'skipped_user_ids']) as $row) {
                DB::table('support_request_escalations')->where('id', $row->id)->update([
                    'notified_user_ids' => $without($row->notified_user_ids),
                    'skipped_user_ids' => $without($row->skipped_user_ids),
                ]);
            }
        });
    }

    private function legacyRunsNaming(string $userId): QueryBuilder
    {
        return DB::table('support_request_escalations')->where(fn (QueryBuilder $query) => $query
            ->whereJsonContains('notified_user_ids', $userId)
            ->orWhereJsonContains('skipped_user_ids', $userId));
    }

    /**
     * Every report this subject filed, by whichever handle they have.
     *
     * @return list<SupportRequest>
     */
    private function requestsFor(SubjectRef $subject): array
    {
        $query = SupportRequest::query()->orderBy('created_at');

        if ($subject->isAccountBacked()) {
            $query->where('user_id', $subject->userId);
        } else {
            // Stored lower-cased; SubjectRef normalizes the same way.
            $query->where('email', $subject->email);
        }

        return array_values($query->get()->all());
    }

    /**
     * The messages in this thread the subject wrote themselves.
     *
     * A guest reporter has no author id — they are identified by the signed
     * link and nothing else (design §4.2) — so for an address-backed
     * subject "their messages" are the thread's author-less external ones.
     * That is exact as long as the request itself is theirs, which
     * {@see requestsFor()} has already established.
     *
     * @return Builder<SupportRequestMessage>
     */
    private function messageQueryFor(SupportRequest $request, SubjectRef $subject): Builder
    {
        $query = SupportRequestMessage::query()->where('support_request_id', $request->getKey());

        return $subject->isAccountBacked()
            ? $query->where('author_user_id', $subject->userId)
            : $query->whereNull('author_user_id')->whereNull('author_api_token_id')->visibleToReporter();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function ownMessagesOf(SupportRequest $request, SubjectRef $subject): array
    {
        return array_values($this->messageQueryFor($request, $subject)
            ->orderBy('created_at')
            ->get()
            ->map(fn (SupportRequestMessage $message): array => [
                'body' => $message->body,
                'created_at' => $message->created_at?->toIso8601String(),
            ])
            ->all());
    }
}
