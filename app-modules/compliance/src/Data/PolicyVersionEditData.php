<?php

declare(strict_types=1);

namespace Konventix\Compliance\Data;

use Konventix\Compliance\Enums\PolicyVersionState;
use Konventix\Compliance\Models\PolicyVersion;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The version the policy editor has open: the fields the form edits
 * (`PolicyVersionData`) with its id, state, the rendered preview and whether
 * it can still be changed.
 */
#[TypeScript]
final class PolicyVersionEditData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly PolicyVersionState $state,
        public readonly bool $editable,
        public readonly string $preview,
        public readonly string $version,
        public readonly string $content,
        public readonly bool $requiresConsent,
        public readonly string $lawfulBasis,
        public readonly ?string $effectiveAt,
    ) {}

    public static function ofVersion(PolicyVersion $version, bool $inherited, string $preview): self
    {
        $fields = PolicyVersionData::fromModel($version);

        return new self(
            (string) $version->getKey(),
            $version->state,
            ! $inherited && $version->state === PolicyVersionState::Draft,
            $preview,
            $fields->version,
            $fields->content,
            $fields->requiresConsent,
            $fields->lawfulBasis,
            $fields->effectiveAt,
        );
    }
}
