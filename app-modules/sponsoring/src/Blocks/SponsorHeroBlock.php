<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Blocks;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Sponsoring\Data\Blocks\SponsorHeroBlockData;
use Konventix\Sponsoring\Data\Blocks\SponsorHeroResolvedData;
use Konventix\Sponsoring\Support\BlankText;
use Konventix\Sponsoring\Support\PublicSponsors;
use Konventix\Sponsoring\Support\SponsorMarkdown;
use Konventix\Sponsoring\Support\VisibleSponsors;

/**
 * The "Sponsor Hero" page block (event sponsors design D-SPO-07): one
 * sponsor's large logo beside a headline and a text, and a "Visit website"
 * button. An inactive sponsor hides the whole block (D-SPO-04 for blocks).
 *
 * Viewer-independent (D-PLT-15): an active sponsor is public, the same for
 * everyone.
 */
final class SponsorHeroBlock implements BlockType, HasBlockEditor, ResolvesBlockProps, ViewerIndependent
{
    public const string KEY = 'sponsor-hero';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'sponsoring';
    }

    public function component(): string
    {
        return 'sponsoring/blocks/SponsorHeroBlock';
    }

    public function dataClass(): string
    {
        return SponsorHeroBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        // See SponsorsBlock::resolve(): odd stored shapes are normalised, not thrown on.
        $payload = new SponsorHeroBlockData(
            sponsorId: is_string($data['sponsorId'] ?? null) ? $data['sponsorId'] : '',
            headline: is_string($data['headline'] ?? null) ? $data['headline'] : null,
            text: is_string($data['text'] ?? null) ? $data['text'] : null,
        );
        $sponsor = app(VisibleSponsors::class)->activeAmong([$payload->sponsorId])[0] ?? null;
        $public = $sponsor === null ? null : app(PublicSponsors::class)->of([$sponsor])[0] ?? null;

        if ($sponsor === null || $public === null) {
            return SponsorHeroResolvedData::hidden()->toArray();
        }

        return (new SponsorHeroResolvedData(
            found: true,
            headline: BlankText::nullIfBlank($payload->headline),
            textHtml: SponsorMarkdown::toHtml($payload->text) ?? SponsorMarkdown::toHtml($sponsor->description),
            sponsor: $public,
        ))->toArray();
    }

    public function label(): string
    {
        return __('Sponsor hero');
    }

    public function editorComponent(): string
    {
        return 'sponsoring/blocks/editors/SponsorHeroEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['sponsorId' => '', 'headline' => null, 'text' => null];
    }
}
