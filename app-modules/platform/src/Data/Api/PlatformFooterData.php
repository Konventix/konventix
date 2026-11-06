<?php

declare(strict_types=1);

namespace Konventix\Platform\Data\Api;

use Konventix\Platform\Data\FooterColumnData;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Spatie\LaravelData\Data;

/**
 * A brand's own footer (#741): its link list and its columns. The
 * operator-wide footer stays a console matter.
 */
final class PlatformFooterData extends Data
{
    /**
     * @param  array<int, FooterLinkData>  $links
     * @param  array<int, FooterColumnData>  $columns
     */
    public function __construct(
        public readonly array $links,
        public readonly array $columns,
    ) {}

    /**
     * @param  iterable<FooterLink>  $links
     * @param  iterable<FooterColumn>  $columns
     */
    public static function ofModels(iterable $links, iterable $columns): self
    {
        $l = [];
        $c = [];

        foreach ($links as $link) {
            $l[] = FooterLinkData::ofModel($link);
        }

        foreach ($columns as $column) {
            $c[] = new FooterColumnData($column->heading, $column->blocks?->items() ?? []);
        }

        return new self($l, $c);
    }
}
