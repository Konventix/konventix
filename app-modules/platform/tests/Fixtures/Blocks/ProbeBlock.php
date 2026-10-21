<?php

declare(strict_types=1);

namespace Konventix\Platform\Tests\Fixtures\Blocks;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Data\Blocks\TextBlockData;

/**
 * A block type for the renderer and cache tests (D-PLT-15): counts how often
 * it was resolved, and is told by the test which other contracts it carries
 * (`blockCacheProbe()` in tests/Helpers.php subclasses it per combination).
 */
abstract class ProbeBlock implements BlockType, ResolvesBlockProps
{
    public string $probeKey = 'probe';

    public ?int $limit = null;

    public int $resolved = 0;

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

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $this->resolved++;

        return ['heading' => null, 'body' => $this->probeKey.' #'.$this->resolved];
    }
}
