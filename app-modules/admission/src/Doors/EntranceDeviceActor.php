<?php

declare(strict_types=1);

namespace Konventix\Admission\Doors;

/**
 * The name of the system actor every entrance-device request, and the audit
 * rows it leaves, run as (addendum R6). Neutral so events and Queries need
 * not import the HTTP middleware.
 */
final class EntranceDeviceActor
{
    public const string NAME = 'admission:entrance-device';
}
