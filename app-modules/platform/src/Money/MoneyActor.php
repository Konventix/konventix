<?php

declare(strict_types=1);

namespace Konventix\Platform\Money;

use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;

/**
 * Who a movement of money is charged to. Usually the actor of the call; a
 * queued listener carries it by value, because the actor of the request that
 * raised the event is gone when the listener runs (#743).
 */
final readonly class MoneyActor
{
    public function __construct(public ActorType $type, public string $id) {}

    public static function of(Actor $actor): self
    {
        return new self($actor->type, $actor->id);
    }

    public static function token(string $tokenId): self
    {
        return new self(ActorType::ApiToken, $tokenId);
    }
}
