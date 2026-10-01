<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * The actor of the Action currently running. Bound `scoped`, so an Octane
 * worker never carries one request's actor into the next; the dispatcher
 * sets it around `handle()`, and Compliance's AuditRecorder reads it when an
 * audit entry names no actor.
 */
final class ActorContext
{
    private ?Actor $current = null;

    public function current(): ?Actor
    {
        return $this->current;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(Actor $actor, callable $callback): mixed
    {
        $previous = $this->current;
        $this->current = $actor;

        try {
            return $callback();
        } finally {
            $this->current = $previous;
        }
    }
}
