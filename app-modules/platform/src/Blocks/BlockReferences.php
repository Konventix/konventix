<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks;

use Konventix\Platform\Models\StaticPage;

/**
 * Which of a brand's pages hold a given value inside blocks of given types —
 * the question a module asks before it lets go of something its blocks point
 * at. Sponsoring asks it for a sponsor ULID under `sponsors` and
 * `sponsor-hero` before deleting the sponsor (event sponsors design
 * D-SPO-05). Platform answers without learning what the value means: it
 * walks each matching block's `data` for the exact string, at any depth.
 *
 * Static pages only: footer columns accept Platform's own `text`,
 * `social-links` and `instance-version` and nothing else
 * (`UpdateFooterColumns::FOOTER_BLOCKS`), so no module block can live
 * there. The `blocks` column is plain `json`, which has no containment
 * operator, so SQL only narrows the candidates by a text match on the
 * serialised column; the exact, structure-aware check runs in PHP on those
 * few pages.
 *
 * The caller passes the brand that owns the thing it guards, never the
 * request's: `withoutBrandScope()` narrows to the acting console user's
 * brands, so another brand's id would answer "no pages" and read as
 * "unreferenced".
 */
final class BlockReferences
{
    /**
     * @param  list<string>  $blockKeys
     * @return list<array{id: string, title: string, slug: string}>
     */
    public function pagesReferencing(string $brandId, array $blockKeys, string $value): array
    {
        $query = StaticPage::withoutBrandScope()
            ->forBrand($brandId)
            ->orderBy('title');

        // Identifier-like values serialise to themselves in JSON, so a page
        // without the substring cannot hold them. Anything else (quotes,
        // slashes, non-ASCII) is escaped in ways that vary by encoder: no
        // narrowing then, the PHP walk decides alone.
        if (preg_match('/\A[A-Za-z0-9-]+\z/', $value) === 1) {
            $query->whereRaw('blocks::text like ?', ['%'.$value.'%']);
        }

        $found = [];

        foreach ($query->get(['id', 'title', 'slug', 'blocks']) as $page) {
            foreach ($page->blocks?->toArray() ?? [] as $block) {
                if (in_array($block['type'] ?? null, $blockKeys, true) && $this->holds($block['data'] ?? [], $value)) {
                    $found[] = ['id' => (string) $page->getKey(), 'title' => $page->title, 'slug' => $page->slug];

                    break;
                }
            }
        }

        return $found;
    }

    private function holds(mixed $data, string $value): bool
    {
        if (is_string($data)) {
            return $data === $value;
        }

        if (is_array($data)) {
            foreach ($data as $child) {
                if ($this->holds($child, $value)) {
                    return true;
                }
            }
        }

        return false;
    }
}
