<?php

declare(strict_types=1);

namespace Konventix\Resources\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What a public seat plan says of the person on one place (ADR-0089): the
 * handle — `username`, without the `@` — and a profile address where a guest
 * may open the profile. Never the display name, the e-mail or any id
 * (ADR-0065 §4: a name in the JSON of a public page is the name on the page).
 *
 * `profileUrl` is brand-relative (`/u/{username}`, ADR-0051 §7), present only
 * while Community is active for the brand and the profile is one a visitor with
 * no account may open (`Platform\Users\OpenableProfiles` asked for a guest):
 * the answer is the same for everybody and is cached as such, so it is the
 * guest's.
 */
#[TypeScript]
final class PublicSeatNameData extends Data
{
    public function __construct(
        public readonly string $username,
        public readonly ?string $profileUrl,
    ) {}
}
