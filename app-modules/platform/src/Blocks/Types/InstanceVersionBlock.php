<?php

declare(strict_types=1);

namespace Konventix\Platform\Blocks\Types;

use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Platform\Data\Blocks\InstanceVersionBlockData;
use Konventix\Platform\Data\Blocks\InstanceVersionResolvedData;
use Konventix\Platform\Environment\InstanceVersion;

/**
 * Which version this instance runs, as a line in a footer column (D-PLT-18):
 * what the hard-coded line in `AppFooter.vue` used to print, now a block the
 * operator places, moves and words like any other. The default footer column
 * carries it (`Footer\DefaultFooterVersion`), so nothing disappeared when the
 * line did.
 *
 * Shows `InstanceVersion::public()` and nothing more (D-PLT-16): Major.Minor
 * of a SemVer, `dev` for anything else. The exact version, the commit and the
 * build date are the console's, and no payload of this block can ask for them.
 *
 * Viewer-independent (D-PLT-15): the answer is the build's, the same for
 * every viewer, so one rendering serves the whole brand. The cache entry is
 * keyed by the full version (`BrandCache`), so a deploy renders it afresh.
 *
 * Built for a footer column but a block like any other, as `social-links` is:
 * the block registry offers a type on every composer, and it leaks nothing on
 * a page.
 */
final class InstanceVersionBlock implements BlockType, HasBlockEditor, ResolvesBlockProps, ViewerIndependent
{
    public const string KEY = 'instance-version';

    public function __construct(private readonly InstanceVersion $version) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'platform';
    }

    public function component(): string
    {
        return 'platform/blocks/InstanceVersionBlock';
    }

    public function dataClass(): string
    {
        return InstanceVersionBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $prefix = trim(InstanceVersionBlockData::from($data)->prefix ?? '');

        return new InstanceVersionResolvedData(
            prefix: $prefix !== '' ? $prefix : __('Version'),
            version: $this->version->public(),
        )->toArray();
    }

    public function label(): string
    {
        return 'Instance version';
    }

    public function editorComponent(): string
    {
        return 'platform/blocks/editors/InstanceVersionEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return ['prefix' => null];
    }
}
