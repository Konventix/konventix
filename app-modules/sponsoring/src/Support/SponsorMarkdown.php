<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Support;

use Illuminate\Support\Str;

/**
 * A sponsor's Markdown as HTML (event sponsors design D-SPO-01, D-SPO-07):
 * the console preview and the Sponsor Hero block. Raw HTML is stripped and
 * unsafe links dropped — Competition's settings for its public texts —
 * because the text is rendered with `v-html`.
 */
final class SponsorMarkdown
{
    public static function toHtml(?string $source): ?string
    {
        if ($source === null || trim($source) === '') {
            return null;
        }

        return Str::markdown($source, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }
}
