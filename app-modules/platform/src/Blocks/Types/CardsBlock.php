<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks\Types;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Data\Blocks\CardsBlockData;

/**
 * Platform's key-details-grid block: a list of title/body/icon cards, used
 * for things like "Date & Time" / "Venue" / "Registration" summaries.
 *
 * Viewer-independent (D-PLT-15): its props are the stored payload.
 */
class CardsBlock implements BlockType, HasBlockEditor, ViewerIndependent
{
    public function key(): string
    {
        return 'cards';
    }

    public function module(): string
    {
        return 'platform';
    }

    public function component(): string
    {
        return 'platform/blocks/CardsBlock';
    }

    public function dataClass(): string
    {
        return CardsBlockData::class;
    }

    public function label(): string
    {
        return 'Cards';
    }

    public function editorComponent(): string
    {
        return 'platform/blocks/editors/CardsEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['cards' => [['title' => '', 'body' => '', 'icon' => null]]];
    }
}
