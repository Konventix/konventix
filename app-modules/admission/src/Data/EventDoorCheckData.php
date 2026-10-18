<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Konventix\Admission\Models\EntranceEventProfile;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One event-wide door check (D-ENT-05): asked of everyone, unlike an
 * ADR-0066 check, which a registration type declares. `scope` says when it
 * is owed — `first_entry` (wristband, deposit) only until the admission has
 * a standing entry, `every_entry` at every entry. The key is a ULID minted
 * when the check was created and never changes, so an answer stored under it
 * stays attributable after a rename.
 *
 * The same shape goes to the delta feed, the console page and the console
 * check-in dialog; `Support\OwedEventChecks` decides who owes which.
 */
#[TypeScript]
final class EventDoorCheckData extends Data
{
    /** @var list<string> */
    public const array SCOPES = ['first_entry', 'every_entry'];

    public const int LABEL_MAX = 60;

    /** The most event-wide checks one event may carry (spec §4.4), for the page's limits. */
    public const int MAX_CHECKS = EntranceEventProfile::MAX_DOOR_CHECKS;

    public function __construct(
        public readonly string $key,
        public readonly string $label,
        #[LiteralTypeScriptType("'first_entry' | 'every_entry'")]
        public readonly string $scope,
    ) {}

    /**
     * Named `of*`, not `from*`: laravel-data treats every public static
     * `from*` as a magic creator (.ai/rules/data.md).
     *
     * @return list<self>
     */
    public static function ofProfile(?EntranceEventProfile $profile): array
    {
        return array_map(
            static fn (array $check): self => new self($check['key'], $check['label'], $check['scope']),
            $profile?->eventDoorChecks() ?? [],
        );
    }
}
