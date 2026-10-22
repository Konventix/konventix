<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the operator console shows about the build it is running (D-PLT-16,
 * D-PLT-18), as the shell receives it on `admin.instance`. The exact version,
 * the commit and the build date never leave the console: a brand-facing page
 * gets `InstanceVersion::public()` and nothing else.
 */
#[TypeScript]
final class InstanceVersionData extends Data
{
    public function __construct(
        /** The version as deployed — the SemVer the chart sets, or `dev`. */
        public string $version,
        /** The full commit the image was built from; null when the build did not say. */
        public ?string $commit,
        /** The first characters of the commit, for display. */
        public ?string $shortCommit,
        /** When the image was built, ISO 8601 in UTC; null when the build did not say. */
        public ?string $builtAt,
    ) {}
}
