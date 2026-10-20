<?php

declare(strict_types=1);

namespace Konventix\Identity\Actions;

use BackedEnum;
use Konventix\Identity\Actions\Concerns\ActsOnOwnAccount;
use Konventix\Identity\Models\User;
use Konventix\Identity\Profile\MembershipImages;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Takes the member's avatar or banner off (step-5 R56); the media item stays
 * in the brand's library, only the usage is released.
 */
final class RemoveMembershipImage implements AuthorizesRows, AuthorizingAction
{
    use ActsOnOwnAccount;

    public function __construct(private readonly MembershipImages $images) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isOwnAccount($actor, $arguments);
    }

    public function handle(User $user, string $kind): void
    {
        $this->images->clear($user, $kind);
    }
}
