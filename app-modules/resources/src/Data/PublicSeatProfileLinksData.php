<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The profile addresses one signed-in viewer may open, for the handles on a
 * public seat plan's card (D-RES-18, ADR-0093): handle => brand-relative
 * `/u/{username}`, or null where this viewer may not open that profile
 * (ADR-0052: public, brand members only, or sharing an event; a profile hidden
 * by moderation never).
 *
 * Only handles that the plan's cached occupancy already names are in it, so the
 * answer reveals no one the public payload does not. A handle the plan does not
 * name is absent rather than null: "not on this plan" and "not openable" must
 * not be told apart. Private to the viewer — never cached, never shared.
 */
#[TypeScript]
final class PublicSeatProfileLinksData extends Data
{
    /**
     * @param  array<string, string|null>  $links
     */
    public function __construct(
        /** @var array<string, string|null> */
        public readonly array $links,
    ) {}
}
