<?php

declare(strict_types=1);

namespace Konventix\Competition\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * A person on a tournament page's roster or "looking for a team" list: the
 * handle and nothing else (ADR-0065 point 4) — never the display name, the
 * e-mail or the account's ULID, whether or not a template would print them.
 *
 * `username` is null for somebody whose profile never arrived or was erased
 * (#336), and the page then prints a neutral placeholder. `profileUrl` is the
 * brand-relative `/u/{username}`, set only while Community is active for the
 * brand and only when the viewer may open that profile — null means "print it
 * plain" (ADR-0065 point 2, `Support\ParticipantHandles`).
 */
#[TypeScript]
final class RosterMemberData extends Data
{
    public function __construct(
        public readonly ?string $username,
        public readonly ?string $profileUrl,
    ) {}
}
