<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

/**
 * Where the handler posts its events, and the headers it must send along
 * (the per-session token, spec §8.2).
 */
final readonly class WebhookTarget
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public string $url,
        public array $headers,
    ) {}
}
