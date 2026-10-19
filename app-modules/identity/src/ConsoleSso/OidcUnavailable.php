<?php

declare(strict_types=1);

namespace Konventix\Identity\ConsoleSso;

/**
 * The provider could not be asked, or did not answer like an OIDC provider
 * (#534): unreachable, an error status, no JSON, a discovery document
 * without its endpoints or naming another issuer, an unreadable key set.
 * The login page says "unavailable"; the settings page's connection test
 * says which (`explanation()`).
 */
final class OidcUnavailable extends OidcSignInFailed
{
    public function explanation(): string
    {
        return match ($this->reason) {
            'unreachable' => __('The identity provider could not be reached.'),
            'discovery_issuer_mismatch' => __('The discovery document names a different issuer. Check the issuer URL.'),
            'discovery_invalid' => __('The discovery document is missing a required endpoint.'),
            'jwks_invalid' => __('The key set (JWKS) of the identity provider could not be read.'),
            default => __('The identity provider answered with an error.'),
        };
    }
}
