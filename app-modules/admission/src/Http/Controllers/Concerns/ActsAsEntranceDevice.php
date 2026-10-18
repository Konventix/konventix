<?php

declare(strict_types=1);

namespace Konventix\Admission\Http\Controllers\Concerns;

use Illuminate\Http\Request;
use Konventix\Admission\Doors\EntranceDeviceActor;
use Konventix\Admission\Http\Middleware\EnsureEntranceDevice;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;

/**
 * The entrance API's two givens (ADR-0033, addendum R6): the device the
 * bearer token named, which `EnsureEntranceDevice` put on the request, and
 * the actor everything the device asks for runs as. A device is neither a
 * user nor an API token, so it is the named system actor
 * `admission:entrance-device`; the device row is passed to every Query and
 * Action as an argument, which is what scopes them.
 */
trait ActsAsEntranceDevice
{
    private function device(Request $request): EntranceDevice
    {
        /** @var EntranceDevice $device */
        $device = $request->attributes->get(EnsureEntranceDevice::ATTRIBUTE);

        return $device;
    }

    private function asDevice(ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $dispatcher->as(Actor::system(EntranceDeviceActor::NAME));
    }
}
