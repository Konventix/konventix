<?php

declare(strict_types=1);

namespace Konventix\Platform\Fulfillment;

use Spatie\LaravelData\Data;

/**
 * Who hands goods over through {@see PickupHandover} (ADR-0087 point 6): not
 * a signed-in person but a device the calling module vouches for, and the
 * name tag of whoever stands at it — the door's own attribution (ADR-0033 has
 * no user session at the door).
 *
 * - `type` is what kind of device (`ENTRANCE_DEVICE` today), `id` its ULID.
 * - `systemActor` is the named system actor the device's requests run as in
 *   the calling module (`admission:entrance-device`) — what an audit row
 *   names when no person is on the name tag.
 * - `operatorUserId` is a person the name tag names, kept only when the
 *   calling module checked them (Admission: crew of this event); then they
 *   are the audit row's actor, as on an undone check-in.
 * - `operatorLabel` is a free-text name tag ("Kai, Infopoint"), cut to sixty
 *   characters by the caller; context, never an actor.
 *
 * Scalars only (ADR-0004); not a TypeScript type, it never leaves the server.
 */
final class HandoverActor extends Data
{
    public const string ENTRANCE_DEVICE = 'entrance_device';

    public function __construct(
        public readonly string $type,
        public readonly string $id,
        public readonly string $systemActor,
        public readonly ?string $operatorUserId = null,
        public readonly ?string $operatorLabel = null,
    ) {}

    public static function entranceDevice(string $deviceId, string $systemActor, ?string $operatorUserId, ?string $operatorLabel): self
    {
        return new self(self::ENTRANCE_DEVICE, $deviceId, $systemActor, $operatorUserId, $operatorLabel);
    }
}
