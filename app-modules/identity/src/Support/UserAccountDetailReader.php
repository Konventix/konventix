<?php

declare(strict_types=1);

namespace Konventix\Identity\Support;

use Konventix\Identity\ConsoleSso\OidcIdentity;
use Konventix\Identity\Data\UserAccountDetailData;
use Konventix\Identity\Data\UserLinkedAccountLineData;
use Konventix\Identity\Data\UserPasskeyLineData;
use Konventix\Identity\Data\UserProfileDetailData;
use Konventix\Identity\Data\UserSecurityDetailData;
use Konventix\Identity\Data\UserSessionLineData;
use Konventix\Identity\Data\UserSettingsDetailData;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Identity\Social\SocialProviderRegistry;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Users\AccountFootprints;

/**
 * Assembles what the console's account page shows beside the edit form (#800)
 * from an account the console's finder Query already proved reachable. Sessions
 * and passkeys are the account's own rows; the counts of what the person did
 * come from the other modules' footprint sources through Platform's registry,
 * never from their tables (ADR-0004).
 */
final class UserAccountDetailReader
{
    public function __construct(
        private readonly SessionRepository $sessions,
        private readonly SocialProviderRegistry $providers,
        private readonly AccountFootprints $footprints,
    ) {}

    public function read(User $user, Actor $actor, ConsoleScope $scope): UserAccountDetailData
    {
        $available = $this->sessions->available();

        return new UserAccountDetailData(
            UserProfileDetailData::ofUser($user),
            UserSettingsDetailData::ofUser($user),
            UserSecurityDetailData::ofUser(
                $user,
                UserPasskeyLineData::ofPasskeys($user->passkeys()->orderBy('created_at')->get()),
                $available,
                $available ? UserSessionLineData::ofSummaries($this->sessions->activeFor($user)) : [],
            ),
            $this->linkedAccounts($user),
            $this->footprints->linesFor($actor, (string) $user->getKey(), $scope->brandIds()),
        );
    }

    /** @return list<UserLinkedAccountLineData> */
    private function linkedAccounts(User $user): array
    {
        $rows = [];

        /** @var SocialIdentity $identity */
        foreach ($user->socialIdentities()->where('provider', '!=', OidcIdentity::PROVIDER)->orderBy('linked_at')->get() as $identity) {
            $known = $this->providers->has($identity->provider);

            $rows[] = UserLinkedAccountLineData::ofIdentity(
                $identity,
                $known ? $this->providers->get($identity->provider)->label() : ucfirst($identity->provider),
                $known ? $this->providers->get($identity->provider)->profileUrl($identity->provider_user_id) : null,
            );
        }

        return $rows;
    }
}
