<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

/**
 * The command's `--showcase` options, as the orchestrator reads them.
 */
final readonly class ShowcaseOptions
{
    public const string DEFAULT_HOST = 'demo.localhost';

    public function __construct(
        /** The demo brand's primary host (`--host`). */
        public string $host = self::DEFAULT_HOST,
        /** The operator's ULID (`--operator`); null takes the sole operator. */
        public ?string $operatorId = null,
        /** Re-hash all seven personas with a new password (`--reset-persona-password`). */
        public bool $resetPersonaPassword = false,
    ) {}
}
