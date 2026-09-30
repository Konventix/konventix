<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Spatie\LaravelData\Attributes\Validation\BooleanType;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Nullable;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\StringType;
use Spatie\LaravelData\Attributes\Validation\Ulid;
use Spatie\LaravelData\Attributes\Validation\Url;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The sponsor form, create and edit alike (event sponsors design D-SPO-01).
 * The link is `http`/`https` only — a sponsor link is opened by every
 * visitor, and `javascript:` is not a website. That the logos are this
 * brand's landscape images is the Actions' check (`GuardsSponsorLogos`),
 * because it needs the stored file.
 */
#[TypeScript]
final class SponsorInput extends Data
{
    public function __construct(
        #[Required, StringType, Max(120)]
        public readonly string $name,
        #[Required, StringType, Max(2048), Url('http', 'https')]
        public readonly string $url,
        #[Required, Ulid]
        public readonly string $logoMediaId,
        #[Nullable, Ulid]
        public readonly ?string $logoDarkMediaId = null,
        #[Nullable, StringType, Max(5000)]
        public readonly ?string $description = null,
        #[BooleanType]
        public readonly bool $active = true,
    ) {}
}
