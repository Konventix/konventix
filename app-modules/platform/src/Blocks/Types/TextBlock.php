<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks\Types;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Data\Blocks\TextBlockData;

/**
 * Platform's own baseline block: heading plus markdown body. Also the
 * reference implementation for modules contributing their own types.
 *
 * Viewer-independent (D-PLT-15): its props are the stored payload.
 */
class TextBlock implements BlockType, HasBlockEditor, ViewerIndependent
{
    public function key(): string
    {
        return 'text';
    }

    public function module(): string
    {
        return 'platform';
    }

    public function component(): string
    {
        return 'platform/blocks/TextBlock';
    }

    public function dataClass(): string
    {
        return TextBlockData::class;
    }

    public function label(): string
    {
        return 'Text';
    }

    public function editorComponent(): string
    {
        return 'platform/blocks/editors/TextEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['heading' => null, 'body' => ''];
    }
}
