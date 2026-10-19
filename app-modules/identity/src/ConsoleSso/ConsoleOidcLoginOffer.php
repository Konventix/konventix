<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

use Konventix\Identity\Data\ConsoleSsoLoginData;
use Konventix\Platform\Operators\OperatorContext;

/**
 * What the login page offers for single sign-on (#534): nothing on a brand
 * host or while it is off; otherwise the label, whether "SSO only" applies
 * and whether the provider answers (a failure is remembered for a minute by
 * `OidcDiscovery::reachable()`). Resolved per request from the Fortify view
 * closure, never held.
 */
final class ConsoleOidcLoginOffer
{
    public function __construct(
        private readonly OperatorContext $operators,
        private readonly ConsoleOidcSettings $settings,
        private readonly OidcDiscovery $discovery,
    ) {}

    public function forLoginPage(): ?ConsoleSsoLoginData
    {
        if (! $this->operators->hasOperator() || ! $this->settings->enabled()) {
            return null;
        }

        $issuer = $this->settings->issuer();

        return new ConsoleSsoLoginData(
            buttonLabel: $this->settings->buttonLabel(),
            ssoOnly: $this->settings->ssoOnly(),
            available: $this->settings->configured() && $issuer !== null && $this->discovery->reachable($issuer),
        );
    }
}
