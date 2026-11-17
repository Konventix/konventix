<?php

declare(strict_types=1);

namespace Konventix\GameOps\Servers;

/**
 * A lease read answered "not found", but not in the provider's own words
 * (C2, RUN-02): an ingress default backend or a proxy answered 404 while the
 * provider itself may still hold the lease. One observation, never proof.
 *
 * A `ProviderUnavailable`, so every caller that does not know it treats it
 * as "could not ask" and changes nothing. Only the reconcile tick counts it
 * (`RecordLeaseMiss`): two in a row, a tick apart, and the lease is gone.
 */
final class LeaseUnconfirmed extends ProviderUnavailable {}
