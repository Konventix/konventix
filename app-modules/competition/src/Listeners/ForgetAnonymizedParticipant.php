<?php

declare(strict_types=1);

namespace Konventix\Competition\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Competition\Actions\ForgetPerson;
use Konventix\Competition\Jobs\DeletePersonsProofsJob;
use Konventix\Identity\Events\UserAnonymized;

/**
 * The second way this module learns a person was erased (#336) — the first
 * is its own GDPR handler, `Gdpr\CompetitionGdprHandler::delete()`, which
 * runs in the same fan-out that emits this event (`IdentityGdprHandler::delete()`).
 * Both call `Actions\ForgetPerson::forever()`, so having two triggers costs
 * nothing extra to keep in step and buys back exactly what a single trigger
 * cannot: `registration:announce-standing` and `admission:announce-ownership`
 * are backfills, run at any time, long after an erasure, and each restates a
 * registrant or a holder by ULID for a person this module may never have
 * projected a name for. Without this listener, tombstoning ran only once, at
 * the moment of erasure, and the next backfill run recreated exactly the row
 * it was supposed to have forgotten — which is the bug #336 reports.
 *
 * Identity's own docblock on `UserAnonymized` says a module with a
 * display-name read model "discharge[s] its own part through [its] `Gdpr/`
 * handler rather than by listening here". Competition does both on purpose:
 * the handler forgets the person **when they ask**, this listener makes sure
 * that forgetting **survives every later replay** the handler never runs
 * again for. `ForgetPerson::forever()` is idempotent either way — a second
 * call for the same id updates the same tombstone and matches no row on the
 * two nulling statements.
 *
 * It also deletes the person's proof images (`Jobs\DeletePersonsProofsJob`, queued: tries 3 with a backoff, #322),
 * the same action the handler calls synchronously; a second run finds nothing left.
 *
 * **Not gated** on the module flag, unlike the door-presence projection and
 * for the identical reason the eligibility and name projections are not
 * (`Providers\CompetitionServiceProvider::registerListeners()`): a
 * tombstone is a fact about the person, not about whether a brand happens to
 * run tournaments, and a brand that switches `competition` on after this
 * event already fired must never be able to bring the person back by
 * running a backfill against a table that was never told they were erased.
 *
 * Registered explicitly in `CompetitionServiceProvider::registerListeners()`;
 * modular's event discovery is off and must stay off (.ai/rules/listeners.md).
 */
final class ForgetAnonymizedParticipant
{
    public function handle(UserAnonymized $event): void
    {
        ForgetPerson::forever($event->userId, CarbonImmutable::parse($event->anonymizedAt)->utc());

        // The proof images they filed and their loose uploads go on this path
        // too (#322): the handler is not the only way an erasure arrives, and
        // a screenshot with names in it is exactly what must not outlive it.
        // Queued, so a storage failure retries on its own and never breaks
        // Identity's anonymization fan-out.
        DeletePersonsProofsJob::dispatch($event->userId);
    }
}
