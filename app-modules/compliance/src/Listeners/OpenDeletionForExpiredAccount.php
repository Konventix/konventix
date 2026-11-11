<?php

declare(strict_types=1);

namespace Konventix\Compliance\Listeners;

use Konventix\Compliance\Actions\OpenSubjectRequest;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Identity\Events\UnconfirmedAccountExpired;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * Carries out the cleanup of never-confirmed accounts (#771, D-BOT-05) through
 * the one path a deletion has: a subject request, so every module's handler
 * runs. Identity decides who qualifies and says so with an event; this is
 * where the request opens, because a request is Compliance's to open
 * (ADR-0004).
 *
 * `anonymize`, like every deletion a form offers: the account stays as a
 * tombstone so foreign ULIDs keep resolving. The request records the rule
 * that opened it, which also keeps the acknowledgement mail from going to an
 * address nobody confirmed.
 *
 * Registered explicitly in ComplianceServiceProvider (.ai/rules/listeners.md).
 */
final class OpenDeletionForExpiredAccount
{
    public const string ACTOR = 'compliance:expired-account-deletion';

    public function handle(UnconfirmedAccountExpired $event): void
    {
        // Resolved at call time, never injected: the dispatcher is scoped.
        app(ActionDispatcher::class)->as(Actor::system(self::ACTOR))->dispatch(
            OpenSubjectRequest::class,
            SubjectRef::forUser($event->userId),
            DataSubjectRequestType::Deletion,
            DeletionMode::Anonymize,
            null,
            null,
            $event->rule,
        );
    }
}
