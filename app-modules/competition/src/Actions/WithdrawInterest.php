<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Konventix\Competition\Actions\Concerns\ChecksParticipant;
use Konventix\Competition\Actions\Concerns\ReadsArguments;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\CompetitionInterest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;

/**
 * Takes somebody back off the public interested list (design §5.3).
 *
 * A hard delete, not a flag: the row exists to say "ask me", and a person who
 * has changed their mind should stop appearing on a page their friends can
 * read. Nothing downstream keeps a reference to it.
 *
 * Silent when there is nothing to remove — a double-clicked "remove me" is
 * not an error worth showing anybody.
 *
 * ADR-0015 step 4 (R23): `platform.authenticated`; `authorize()` holds §11's
 * rule. Business refusals stay in `handle()` with their German sentences.
 */
final class WithdrawInterest implements AuthorizesRows, AuthorizingAction
{
    use ChecksParticipant;
    use ReadsArguments;

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    /** R23: a person puts only themselves on, or takes only themselves off, the interest list (§5.3). */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        if ($actor->type === ActorType::System) {
            return true;
        }

        $competition = $this->argument($arguments, 0, 'competition');

        return $competition instanceof Competition
            && $this->onRequestBrand($competition->brand_id)
            && $this->actsAsThemselves($actor, $this->argument($arguments, 1, 'userId'));
    }

    public function handle(Competition $competition, string $userId): void
    {
        CompetitionInterest::withoutBrandScope()
            ->where('brand_id', $competition->brand_id)
            ->where('competition_id', $competition->getKey())
            ->where('user_id', $userId)
            ->delete();
    }
}
