<?php

declare(strict_types=1);

namespace Konventix\GameOps\Listeners;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Events\SocialIdentityAnnounced;
use Konventix\Identity\Events\SocialIdentityLinked;
use Konventix\Identity\Events\SocialIdentityUnlinked;

/**
 * Keeps `game_ops_player_accounts` current (design §4.3): which provider
 * account a person has linked, by its id, so a match handler can force each
 * roster member into their team without reading Identity's tables
 * (ADR-0004). The `Konventix\Identity\Events\` imports are the sanctioned
 * exception: events are the public contract.
 *
 * **Deliberately not gated on the GameOps feature.** ADR-0003's listener
 * gate asks about the event's brand, and these events carry none — the link
 * belongs to the person. A brand switching GameOps on must find the accounts
 * already there, Competition's `ProjectLinkedIdentity`'s reason.
 *
 * Every write is an upsert keyed on `(user_id, provider)`, so hearing an
 * event twice — a retry, a replayed backfill, two workers at once — leaves
 * one row. A provider account that shows up under a second person (a merge
 * this projection missed) moves to the newer statement: Identity holds
 * `(provider, provider_user_id)` unique, so there can be only one owner.
 *
 * Only the providers a match handler uses are projected (`PROVIDERS`, spec
 * §4.3): today Steam. Another provider's link is no business of GameOps, so
 * it is not stored — cheap to skip, since the live listener runs inside
 * Identity's transaction.
 *
 * The provider account id is personal data: it is never logged here.
 *
 * Registered explicitly in `GameOpsServiceProvider::registerListeners()`
 * (.ai/rules/listeners.md).
 */
final class ProjectPlayerAccount
{
    /** The providers a match handler needs an account of (spec §4.3). */
    public const array PROVIDERS = ['steam'];

    public function handleLinked(SocialIdentityLinked $event): void
    {
        $this->upsert($event->userId, $event->provider, $event->providerUserId, null);
    }

    /**
     * The backfill (`identity:announce-social-identities`). An announcement
     * without the id — one built before the event was widened — says nothing
     * this projection could store.
     */
    public function handleAnnounced(SocialIdentityAnnounced $event): void
    {
        if ($event->providerUserId === null) {
            return;
        }

        $this->upsert($event->userId, $event->provider, $event->providerUserId, CarbonImmutable::parse($event->linkedAt)->utc());
    }

    public function handleUnlinked(SocialIdentityUnlinked $event): void
    {
        PlayerGameAccount::query()
            ->where('user_id', $event->userId)
            ->where('provider', $event->provider)
            ->delete();
    }

    /**
     * Identity's merge moves the closed account's identities to the survivor
     * with a plain update and emits no `SocialIdentityLinked`. A provider the
     * survivor already has here wins; the closed account's row goes.
     */
    public function handleAccountsMerged(AccountsMerged $event): void
    {
        DB::transaction(function () use ($event): void {
            $survivorProviders = PlayerGameAccount::query()
                ->where('user_id', $event->survivingUserId)
                ->pluck('provider')
                ->all();

            PlayerGameAccount::query()
                ->where('user_id', $event->mergedUserId)
                ->whereIn('provider', $survivorProviders)
                ->delete();

            PlayerGameAccount::query()
                ->where('user_id', $event->mergedUserId)
                ->update(['user_id' => $event->survivingUserId]);
        });
    }

    /**
     * `$linkedAt` null — the live link, whose event carries no time — keeps
     * an existing row's first link time and stamps "now" on a new one; a
     * backfill passes Identity's stored time, which is the truth.
     */
    private function upsert(string $userId, string $provider, string $providerUserId, ?CarbonImmutable $linkedAt): void
    {
        if (! in_array($provider, self::PROVIDERS, true)) {
            return;
        }

        DB::transaction(function () use ($userId, $provider, $providerUserId, $linkedAt): void {
            PlayerGameAccount::query()
                ->where('provider', $provider)
                ->where('provider_user_id', $providerUserId)
                ->where('user_id', '!=', $userId)
                ->delete();

            PlayerGameAccount::query()->upsert(
                [[
                    'id' => (string) Str::ulid(),
                    'user_id' => $userId,
                    'provider' => $provider,
                    'provider_user_id' => $providerUserId,
                    'linked_at' => $linkedAt ?? now()->utc(),
                ]],
                ['user_id', 'provider'],
                $linkedAt === null ? ['provider_user_id'] : ['provider_user_id', 'linked_at'],
            );
        });
    }
}
