<?php

declare(strict_types=1);

namespace Konventix\GameOps\Data;

use Spatie\LaravelData\Data;

/**
 * Which of the desk's six buttons the caller may press on a session right now:
 * the state allows it and the caller holds the capability for this row
 * (`DeskActions::available`, the console's own answer). A false is a 409 or
 * a 403 waiting to happen, so a client reads this before it acts (#751).
 */
final class SessionActionsData extends Data
{
    public function __construct(
        public readonly bool $start,
        public readonly bool $retry,
        public readonly bool $manualServer,
        public readonly bool $configureAnyway,
        public readonly bool $release,
        public readonly bool $abandon,
    ) {}

    /**
     * @param  array{start: bool, retry: bool, manualServer: bool, configureAnyway: bool, release: bool, abandon: bool}  $can
     */
    public static function of(array $can): self
    {
        return new self($can['start'], $can['retry'], $can['manualServer'], $can['configureAnyway'], $can['release'], $can['abandon']);
    }
}
