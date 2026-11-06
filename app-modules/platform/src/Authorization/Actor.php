<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

use BackedEnum;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use InvalidArgumentException;

/**
 * The one who performs an Action (ADR-0015 "Actors"). There is no nullable
 * actor: privileged execution is an explicit, named system actor, so the
 * audit trail says "the system did this", never "nobody checked".
 */
final readonly class Actor
{
    private function __construct(
        public ActorType $type,
        public string $id,
        public string $label,
        public ?Authenticatable $principal,
    ) {}

    public static function fromPrincipal(Authenticatable $principal): self
    {
        $type = $principal instanceof ActsOnBehalfOfUser ? $principal->actorType() : ActorType::User;
        $label = method_exists($principal, 'actorLabel') ? (string) $principal->actorLabel() : (string) $principal->getAuthIdentifier();

        return new self($type, (string) $principal->getAuthIdentifier(), $label, $principal);
    }

    public static function system(string $name): self
    {
        $name = trim($name);

        if ($name === '') {
            throw new InvalidArgumentException('A system actor needs a name.');
        }

        return new self(ActorType::System, $name, $name, null);
    }

    public function can(BackedEnum|string $capability): bool
    {
        if ($this->type === ActorType::System) {
            return true;
        }

        $name = $capability instanceof BackedEnum ? (string) $capability->value : $capability;

        // Spec D2: every signed-in person is a participant. An API token is
        // not, until an ADR says so.
        if ($name === Capability::Authenticated->value) {
            return $this->type === ActorType::User;
        }

        if ($name === Capability::AuthenticatedOrToken->value) {
            // Every non-system actor is a user or a token.
            return true;
        }

        return $this->principal instanceof Authorizable && $this->principal->can($name);
    }

    public function onBehalfOfUserId(): ?string
    {
        return $this->principal instanceof ActsOnBehalfOfUser ? $this->principal->onBehalfOfUserId() : null;
    }
}
