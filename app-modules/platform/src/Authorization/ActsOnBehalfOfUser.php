<?php

declare(strict_types=1);

namespace Konventix\Platform\Authorization;

/**
 * A principal that is not a person but acts for one (ADR-0073: an API token
 * and its issuer). Implemented by Extensibility's ApiToken so Platform can
 * name the actor type without importing another module's model.
 */
interface ActsOnBehalfOfUser
{
    public function actorType(): ActorType;

    public function onBehalfOfUserId(): ?string;
}
