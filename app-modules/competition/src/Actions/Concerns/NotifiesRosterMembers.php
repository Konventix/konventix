<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Konventix\Competition\Actions\DeclineIncompleteEntrant;
use Konventix\Competition\Actions\FillIncompleteEntrant;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\EventSummary;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Spatie\LaravelData\Data;
use Throwable;

/**
 * Tells people what just happened to their entry (design §5.4).
 *
 * Messaging is asked through its published send API and nothing else
 * (ADR-0004); `brandId` is stated explicitly because both callers run from
 * the operator console, where no brand is in context (ADR-0029).
 *
 * **A failed send never fails the Action.** Filling a roster or declining one
 * is a decision the organizer made about the tournament; a bounced address
 * must not roll it back and leave the console showing a team that is still
 * incomplete. It is logged instead, which is the same trade Support makes for
 * its triage notices.
 *
 * **Each send in a savepoint of its own** (final review, part 2, M2).
 * `SendMessage` writes its log row in the database, and on Postgres a failed
 * statement aborts the transaction around it. The notices run after the
 * commit (`notifyRosterAfterCommit()`), which is usually outside any
 * transaction, but not always: an Action nested in a caller's transaction,
 * or a test's wrapping one, defers to the outermost commit and may still be
 * inside it. The nested `DB::transaction()` rolls back to its savepoint
 * before the catch runs, so one failed send leaves the connection usable for
 * the next recipient and for whatever the caller does next.
 *
 * `SendMessage` is resolved inside the `try`, per recipient, rather than
 * injected or resolved once above the loop. Two reasons, and both have bitten
 * this codebase: an Action holding a service resolved from the boot-time
 * container reads the wrong scoped bindings under Octane
 * (`.ai/rules/listeners.md`), and a resolution that throws — a brand with
 * Messaging switched off, a missing binding — must be caught by the same
 * handler that catches a bounced send, not escape past it and roll back the
 * organizer's decision.
 *
 * @see FillIncompleteEntrant
 * @see DeclineIncompleteEntrant
 */
trait NotifiesRosterMembers
{
    /**
     * Which topic governs each notice (#433). Without one a send is mail
     * only and ungated, so a match call never reached push or the bell. The
     * match notices are what a person is waiting on right now
     * (`competition.matches`: push on by default); the entry notices are
     * bookkeeping about a signup (`competition.entries`: push opt-in). Both
     * topics are declared in `CompetitionServiceProvider`.
     */
    private const TOPIC_BY_TEMPLATE = [
        'competition.call-to-play' => 'competition.matches',
        'competition.result-reported' => 'competition.matches',
        'competition.match-disputed' => 'competition.matches',
        'competition.checked-in' => 'competition.entries',
        'competition.roster-filled' => 'competition.entries',
        'competition.entry-declined' => 'competition.entries',
        // D-CMP-43: the pre-signup mails, all bookkeeping about a signup…
        'competition.entry-confirmed' => 'competition.entries',
        'competition.signup-closing-team' => 'competition.entries',
        'competition.signup-closing-interest' => 'competition.entries',
        // …but the system's withdrawal, which D-CMP-43 calls transactional:
        // its own topic, which no preference can switch off (D-CMP-39).
        'competition.entry-withdrawn-by-system' => 'competition.ticket-lost',
    ];

    /**
     * Notices that must leave at once: a call to play or a dispute at 2 AM
     * of a LAN is the whole point. `HoldPolicy` only holds digestable topics
     * (neither of ours is), but a non-urgent mail still waits when the
     * brand's hourly/daily mail quota is spent (`SendMessage`, `MailQuota`),
     * and `urgent` is what bypasses that (#433).
     */
    private const URGENT_TEMPLATES = [
        'competition.call-to-play',
        'competition.match-disputed',
        // D-CMP-43 calls it transactional: a person who left the field
        // because their ticket went must hear it at once, not after a
        // quota hold (`RemoveLostTicketHolder`, D-CMP-39).
        'competition.entry-withdrawn-by-system',
    ];

    /**
     * Absolute brand-host URL of a tournament's page, or null when the
     * event's slug is not projected yet. Absolute because the bell link and
     * the push click target are followed from outside a request on the brand
     * host, and `brandId` is explicit because the desk runs with no brand in
     * context (#433).
     */
    protected function competitionUrl(string $brandId, Competition $competition): ?string
    {
        $slug = $this->eventSlug($brandId, $competition);
        $base = $this->brandBase($brandId);

        return $slug === null || $base === null
            ? null
            : $base.route('competition.page', ['slug' => $slug, 'competition' => $competition->slug], false);
    }

    /** Absolute brand-host URL of the participant match page (#433). */
    protected function matchUrl(string $brandId, Competition $competition, string $matchId): ?string
    {
        $slug = $this->eventSlug($brandId, $competition);
        $base = $this->brandBase($brandId);

        return $slug === null || $base === null
            ? null
            : $base.route('competition.match.page', ['slug' => $slug, 'competition' => $competition->slug, 'match' => $matchId], false);
    }

    private function eventSlug(string $brandId, Competition $competition): ?string
    {
        $slug = EventSummary::withoutBrandScope()
            ->forBrand($brandId)
            ->where('event_id', $competition->event_id)
            ->value('slug');

        return is_string($slug) ? $slug : null;
    }

    private function brandBase(string $brandId): ?string
    {
        $brand = Brand::query()->withoutGlobalScopes()->find($brandId);

        return $brand === null ? null : app(BrandUrl::class)->baseFor($brand);
    }

    /**
     * The send every roster notice goes through: deferred to the commit and
     * skipped for a brand that has `competition` switched off (ADR-0003). The
     * two §12 notices (a dispute, a check-in) used it first; the fill-up, the
     * decline and the reported result followed in the final review's fix
     * wave. A refusal later in the caller's transaction then sends nothing,
     * and the brand is stated because the desk runs where no brand is in
     * context.
     *
     * @param  list<string>  $userIds
     */
    protected function notifyRosterAfterCommit(
        array $userIds,
        string $brandId,
        string $templateKey,
        Data $payload,
    ): void {
        DB::afterCommit(function () use ($userIds, $brandId, $templateKey, $payload): void {
            if (! app(ModuleGate::class)->isActiveForBrand('competition', $brandId)) {
                return;
            }

            $this->notifyRoster($userIds, $brandId, $templateKey, $payload);
        });
    }

    /**
     * @param  list<string>  $userIds
     */
    protected function notifyRoster(
        array $userIds,
        string $brandId,
        string $templateKey,
        Data $payload,
    ): void {
        if ($userIds === []) {
            return;
        }

        foreach (array_unique($userIds) as $userId) {
            try {
                DB::transaction(function () use ($userId, $templateKey, $payload, $brandId): void {
                    app(SendMessage::class)->handle(new SendMessageRequest(
                        recipientId: $userId,
                        templateKey: $templateKey,
                        payload: $payload,
                        brandId: $brandId,
                        topicKey: self::TOPIC_BY_TEMPLATE[$templateKey] ?? null,
                        urgent: in_array($templateKey, self::URGENT_TEMPLATES, true),
                    ));
                });
            } catch (Throwable $exception) {
                Log::warning('A competition roster notice could not be sent.', [
                    'template' => $templateKey,
                    'user_id' => $userId,
                    'brand_id' => $brandId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }
    }
}
