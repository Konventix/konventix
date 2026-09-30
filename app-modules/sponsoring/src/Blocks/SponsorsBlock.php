<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Blocks;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Sponsoring\Data\Blocks\SponsorsBlockData;
use Konventix\Sponsoring\Data\Blocks\SponsorsBlockResolvedData;
use Konventix\Sponsoring\Enums\SponsorLogoSize;
use Konventix\Sponsoring\Queries\VisibleSponsors;
use Konventix\Sponsoring\Support\BlankText;
use Konventix\Sponsoring\Support\PublicSponsors;

/**
 * The "Sponsors" page block (event sponsors design §5, D-SPO-06): a picked,
 * ordered list of the brand's sponsors. The stored payload is ULIDs only;
 * `resolve()` turns them into logos inside Sponsoring (ADR-0003's block
 * contract), active sponsors only, because a block has no event (D-SPO-04).
 */
final class SponsorsBlock implements BlockType, HasBlockEditor, ResolvesBlockProps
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
        $payload = SponsorsBlockData::from($data);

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
