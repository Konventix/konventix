<?php

declare(strict_types=1);

namespace Konventix\Resources\Listeners;

use Carbon\CarbonImmutable;
use Konventix\Identity\Events\UserAnonymized;
use Konventix\Resources\Support\PublicSeatNames;

/**
 * The second way this module learns a person was erased — the first is its
 * own GDPR handler (`Gdpr\ResourcesGdprHandler::delete()`), which runs in the
 * same fan-out that emits this event. Both call `PublicSeatNames::forget()`,
 * which is idempotent, so the two triggers cost nothing extra and buy what one
 * cannot: the handler runs once, at the moment of erasure, while this listener
 * also catches an anonymization that reaches Resources by event alone — and a
 * name on a public page must go the moment the person does (ADR-0089 §4).
 *
 * Not gated on the module flag: a tombstone is a fact about the person, and a
 * brand that switches Resources on later must never find a name here that was
 * erased before.
 */
final class ForgetAnonymizedSeatPerson
{
    public function __construct(private readonly PublicSeatNames $names) {}

    public function handle(UserAnonymized $event): void
    {
        $this->names->forget($event->userId, CarbonImmutable::parse($event->anonymizedAt)->utc());
    }
}
