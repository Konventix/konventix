<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Blocks;

use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\Blocks\TextBlockData;
use RuntimeException;
use Spatie\LaravelData\Data;

/**
 * A block type with editor options of its own (the editor-context hook,
 * D-PLT-15): it answers with the target it was handed and the brand it found
 * in context, or throws when told to.
 */
final class ProbeEditorBlock implements BlockType, HasBlockEditor, ProvidesEditorContext
{
    public function __construct(
        private readonly string $probeKey = 'probe-editor',
        private readonly bool $throws = false,
        private readonly bool $offersNothing = false,
    ) {}

    public function key(): string
    {
        return $this->probeKey;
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
        return 'Probe';
    }

    public function editorComponent(): string
    {
        return 'platform/blocks/editors/TextEditor';
    }

    public function defaultData(): array
    {
        return ['heading' => null, 'body' => ''];
    }

    public function editorContext(BlockEditorTarget $target): ?Data
    {
        if ($this->throws) {
            throw new RuntimeException('editor options failed');
        }

        if ($this->offersNothing) {
            return null;
        }

        $brand = app(BrandContext::class)->current();

        return new ProbeEditorOptionsData(
            targetBrandId: $target->brandId,
            surface: $target->surface->value,
            brandInContext: $brand === null ? null : (string) $brand->getKey(),
        );
    }
}
