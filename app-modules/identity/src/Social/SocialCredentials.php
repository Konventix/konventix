<?php

declare(strict_types=1);

namespace Konventix\Identity\Social;

/**
 * A provider's resolved credentials for this request (#533): the operator's
 * console value if set, else the environment's, else null. Internal — it
 * reaches the Socialite driver and nothing else, never a page prop, a log
 * line or an audit context.
 */
final readonly class SocialCredentials
{
    public function __construct(
        public ?string $clientId = null,
        public ?string $clientSecret = null,
        public ?string $apiKey = null,
    ) {}

    public function get(string $field): ?string
    {
        return match ($field) {
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
            'api_key' => $this->apiKey,
            default => null,
        };
    }
}
