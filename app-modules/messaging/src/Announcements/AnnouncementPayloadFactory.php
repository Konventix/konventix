<?php

declare(strict_types=1);

namespace Konventix\Messaging\Announcements;

use Illuminate\Support\Facades\Route;
use Konventix\Messaging\Data\AnnouncementData;
use Konventix\Platform\Brands\BrandUrl;
use Konventix\Platform\Models\Brand;

/**
 * Builds the `messaging.announcement` payload (#354) — one place, so the
 * wave and the test send carry the same mail.
 *
 * The link points at the entry's own page (`content.show`, `/news/{slug}`),
 * absolute against the brand's own host where `BrandUrl` knows one, because
 * a queued listener has no request to derive it from; a brand with no domain
 * yet falls back to the application's root. The stored inbox URL is always
 * absolute (SPEC.md, "In-app notification inbox").
 *
 * The body arrives as the plain text `/news/{slug}` shows and leaves as
 * paragraphs of lines — strings, never HTML; the template escapes them.
 * Stateless.
 */
final class AnnouncementPayloadFactory
{
    public function __construct(
        private readonly BrandUrl $brandUrl,
    ) {}

    public function make(string $brandId, string $slug, string $title, ?string $body): AnnouncementData
    {
        return new AnnouncementData(
            title: $title,
            url: $this->entryUrl($brandId, $slug),
            paragraphs: $this->paragraphsOf($body),
        );
    }

    /**
     * Paragraphs split on blank lines (a line of only spaces or tabs counts
     * as blank), each trimmed and dropped when empty, then split into lines
     * with trailing whitespace removed.
     *
     * @return list<list<string>>
     */
    public function paragraphsOf(?string $body): array
    {
        if ($body === null) {
            return [];
        }

        $paragraphs = [];

        foreach (preg_split('/\n[ \t]*\n/', str_replace("\r\n", "\n", $body)) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);

            if ($paragraph === '') {
                continue;
            }

            $paragraphs[] = array_map(rtrim(...), explode("\n", $paragraph));
        }

        return $paragraphs;
    }

    private function entryUrl(string $brandId, string $slug): ?string
    {
        if (! Route::has('content.show')) {
            return null;
        }

        $brand = Brand::query()->find($brandId);
        $base = $brand === null ? null : $this->brandUrl->baseFor($brand);

        return $base === null
            ? route('content.show', ['slug' => $slug], absolute: true)
            : rtrim($base, '/').route('content.show', ['slug' => $slug], absolute: false);
    }
}
