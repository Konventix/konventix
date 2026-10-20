<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions\Interactions;

use BackedEnum;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Actions\Interactions\Concerns\ActsAsTheParticipant;
use Konventix\Platform\Actions\Interactions\Concerns\WritesReactions;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Enums\InteractionKind;
use Konventix\Platform\Enums\ReactionTarget;
use Konventix\Platform\Events\ReactionChanged;
use Konventix\Platform\Interactions\Counters;
use Konventix\Platform\Interactions\InteractionRefused;
use Konventix\Platform\Interactions\Subject;

/**
 * A like (D-INT-04), on a subject — `React::onSubject()` until step 5 (R58). Reacting twice is one reaction.
 */
final class ReactToSubject implements AuthorizesRows, AuthorizingAction
{
    use ActsAsTheParticipant, WritesReactions;

    public function __construct(private readonly Counters $counters) {}

    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->isTheParticipant($actor, $arguments[1] ?? null);
    }

    public function handle(Subject $subject, Authenticatable $user): int
    {
        if (! $subject->allows(InteractionKind::React) || ! $subject->canInteract($user)) {
            throw InteractionRefused::notAllowed();
        }

        return DB::transaction(function () use ($subject, $user): int {
            $inserted = $this->insertReaction($subject->brandId, $user, ReactionTarget::Subject, $subject->module(), $subject->typeKey(), $subject->id);
            $this->counters->recountSubject($subject->module(), $subject->typeKey(), $subject->id, $subject->brandId);
            $count = (int) DB::table('interaction_subject_counters')->where('module', $subject->module())->where('subject_type', $subject->typeKey())->where('subject_id', $subject->id)->value('reaction_count');

            if ($inserted) {
                AfterCommit::dispatch(new ReactionChanged($subject->brandId, $subject->module(), $subject->typeKey(), $subject->id, true, $count));
            }

            return $count;
        });
    }
}
