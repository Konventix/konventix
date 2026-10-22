<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Blocks;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Sponsoring\Data\Blocks\SponsorsBlockData;
use Konventix\Sponsoring\Data\Blocks\SponsorsBlockResolvedData;
use Konventix\Sponsoring\Enums\SponsorLogoSize;
use Konventix\Sponsoring\Support\BlankText;
use Konventix\Sponsoring\Support\PublicSponsors;
use Konventix\Sponsoring\Support\VisibleSponsors;

/**
 * The "Sponsors" page block (event sponsors design §5, D-SPO-06): a picked,
 * ordered list of the brand's sponsors. The stored payload is ULIDs only;
 * `resolve()` turns them into logos inside Sponsoring (ADR-0003's block
 * contract), active sponsors only, because a block has no event (D-SPO-04).
 *
 * Viewer-independent (D-PLT-15): active sponsors are public, the same for
 * everyone.
 */
final class SponsorsBlock implements BlockType, HasBlockEditor, ResolvesBlockProps, ViewerIndependent
{
    public const string KEY = 'sponsors';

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
        return 'sponsoring/blocks/SponsorsBlock';
    }

    public function dataClass(): string
    {
        return SponsorsBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        // Stored JSON is validated on save, but a hand-edited or imported row
        // must never take the whole public page down: odd shapes are
        // normalised here instead of thrown on.
        $ids = is_array($data['sponsorIds'] ?? null) ? array_values(array_filter($data['sponsorIds'], is_string(...))) : [];
        $size = is_string($data['logoSize'] ?? null) ? SponsorLogoSize::tryFrom($data['logoSize']) ?? SponsorLogoSize::Small : SponsorLogoSize::Small;
        $heading = is_string($data['heading'] ?? null) ? $data['heading'] : null;
        $payload = new SponsorsBlockData(sponsorIds: $ids, heading: $heading, logoSize: $size);

        return (new SponsorsBlockResolvedData(
            heading: BlankText::nullIfBlank($payload->heading),
            logoSize: $payload->logoSize,
            sponsors: app(PublicSponsors::class)->of(app(VisibleSponsors::class)->activeAmong($payload->sponsorIds)),
        ))->toArray();
    }

    public function label(): string
    {
        return __('Sponsors');
    }

    public function editorComponent(): string
    {
        return 'sponsoring/blocks/editors/SponsorsEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['sponsorIds' => [], 'heading' => null, 'logoSize' => SponsorLogoSize::Small->value];
    }
}
