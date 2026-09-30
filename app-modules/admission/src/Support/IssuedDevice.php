<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Konventix\Admission\Models\EntranceDevice;

/**
 * A freshly created device together with its plaintext token — the only
 * moment the token exists outside the device (entrance PWA design §4.2). The
 * caller shows it once and drops it; only its hash is stored.
 */
final readonly class IssuedDevice
{
    public function __construct(
        public EntranceDevice $device,
        public string $token,
    ) {}
}
