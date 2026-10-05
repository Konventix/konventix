<?php

declare(strict_types=1);

namespace Konventix\GameOps\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\GameOps\Actions\ForgetSessionMember;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Models\PlayerGameAccount;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * GameOps' contribution to GDPR export and deletion (design §4.3). The one
 * piece of personal data this module holds of its own is the provider
 * account id a person linked (a SteamID64 identifies a natural person); it
 * is exported and deleted outright in both modes, because it is a
 * projection of Identity's data that nothing in GameOps needs to survive
 * the person.
 *
 * Match sessions hold rosters as user ULIDs inside the session snapshot:
 * the export lists the sessions the person was on (match, time, state, no
 * names, no secrets) and deletion removes the id from every roster. Each data
 * set is one method returning its export key's payload (`exportFor` merges
 * them) and one deletion step (`delete` calls them), so a new data set is
 * one method and one line in each.
 */
final class PlayerAccountsExporter implements GdprHandler
{
    public function module(): string
    {
        return 'game-ops';
    }

    public function exportFor(SubjectRef $subject): array
    {
        if (! $subject->isAccountBacked()) {
            return [];
        }

        return [
            'player_accounts' => $this->playerAccounts((string) $subject->userId),
            'match_sessions' => $this->matchSessions((string) $subject->userId),
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        $this->deletePlayerAccounts((string) $subject->userId);
        $this->deleteSessionMemberships((string) $subject->userId);
    }

    /**
     * @return list<array{provider: string, provider_user_id: string, linked_at: string|null}>
     */
    private function playerAccounts(string $userId): array
    {
        return array_values(PlayerGameAccount::query()
            ->where('user_id', $userId)
            ->orderBy('provider')
            ->get()
            ->map(static fn (PlayerGameAccount $account): array => [
                'provider' => $account->provider,
                'provider_user_id' => $account->provider_user_id,
                'linked_at' => $account->linked_at?->toIso8601String(),
            ])
            ->all());
    }

    private function deletePlayerAccounts(string $userId): void
    {
        PlayerGameAccount::query()->where('user_id', $userId)->delete();
    }

    /**
     * @return list<array{competition_match_id: string, scheduled_at: string, state: string}>
     */
    private function matchSessions(string $userId): array
    {
        return array_values(MatchSession::withoutBrandScope()
            ->havingMember($userId)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->get()
            ->map(static fn (MatchSession $session): array => [
                'competition_match_id' => $session->competition_match_id,
                'scheduled_at' => $session->scheduled_at->toIso8601String(),
                'state' => $session->state->value,
            ])
            ->all());
    }

    private function deleteSessionMemberships(string $userId): void
    {
        app(ActionDispatcher::class)->as(Actor::system('game-ops:gdpr'))->dispatch(ForgetSessionMember::class, $userId);
    }
}
