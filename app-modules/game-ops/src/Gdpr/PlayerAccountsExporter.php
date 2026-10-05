<?php

declare(strict_types=1);

namespace Konventix\GameOps\Gdpr;

use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\GameOps\Models\PlayerGameAccount;

/**
 * GameOps' contribution to GDPR export and deletion (design §4.3). The one
 * piece of personal data this module holds of its own is the provider
 * account id a person linked (a SteamID64 identifies a natural person); it
 * is exported and deleted outright in both modes, because it is a
 * projection of Identity's data that nothing in GameOps needs to survive
 * the person.
 *
 * Match sessions hold rosters as user ULIDs inside the session snapshot;
 * the session tasks extend this handler when that table exists. Each data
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
        ];
    }

    public function delete(SubjectRef $subject, DeletionMode $mode): void
    {
        if (! $subject->isAccountBacked()) {
            return;
        }

        $this->deletePlayerAccounts((string) $subject->userId);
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
}
