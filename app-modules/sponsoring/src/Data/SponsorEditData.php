<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Data;

use Konventix\Sponsoring\Models\Sponsor;
use Konventix\Sponsoring\Support\SponsorMarkdown;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * The sponsor form's starting values plus what the page explains around
 * them: the saved description rendered (the preview), and how many events
 * choose the sponsor and on how many pages a block shows it (why "Delete"
 * may be refused, D-SPO-05).
 */
#[TypeScript]
final class SponsorEditData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $url,
        public readonly string $logoMediaId,
        public readonly ?string $logoDarkMediaId,
        public readonly ?string $description,
        public readonly ?string $descriptionHtml,
        public readonly bool $active,
        public readonly int $eventCount,
        public readonly int $pageCount,
    ) {}

    public static function ofModel(Sponsor $sponsor, int $eventCount, int $pageCount): self
    {
        return new self(
            id: (string) $sponsor->getKey(),
            name: $sponsor->name,
            url: $sponsor->url,
            logoMediaId: $sponsor->logo_media_id,
            logoDarkMediaId: $sponsor->logo_dark_media_id,
            description: $sponsor->description,
            descriptionHtml: SponsorMarkdown::toHtml($sponsor->description),
            active: $sponsor->active,
            eventCount: $eventCount,
            pageCount: $pageCount,
        );
    }
}
