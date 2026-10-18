<?php

declare(strict_types=1);

namespace Konventix\Messaging\Sending;

use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Platform\Brands\BrandTimezones;

/**
 * The IANA timezone a brand's payer-facing instants should render in — the
 * same brand-level setting `Digests\HoldPolicy` already reads to place
 * quiet hours, exposed here (rather than left `private` on that class) so a
 * mail anywhere in the tree can render a deadline in the brand's own zone
 * instead of the application's (`config('app.timezone')`, UTC). Falls back
 * to that application timezone for a brand with no Messaging settings row.
 *
 * This is a `Sending` service, not a model and not an operation performed
 * for an actor (ADR-0015 step 1, R2): cross-module callers may import it
 * under the ArchitectureTest allow-list the same way they already call
 * `SendMessage`, without touching Messaging's tables directly. It is also
 * Messaging's answer to Platform's `BrandTimezones` contract, which the
 * dashboard asks for a brand's zone without importing this module
 * (`MessagingServiceProvider` binds the contract to this class).
 */
final class ResolveBrandTimezone implements BrandTimezones
{
    public function handle(string $brandId): string
    {
        return BrandMailSettings::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->value('timezone')
            ?? (string) config('app.timezone');
    }

    public function for(string $brandId): string
    {
        return $this->handle($brandId);
    }
}
