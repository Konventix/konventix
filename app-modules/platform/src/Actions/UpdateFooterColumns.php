<?php

declare(strict_types=1);

namespace Konventix\Platform\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Actions\Concerns\ChecksConsoleScope;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Blocks\BlockRegistry;
use Konventix\Platform\Blocks\Types\InstanceVersionBlock;
use Konventix\Platform\Blocks\ValidatesBlockComposition;
use Konventix\Platform\Caching\InvalidateBrandCache;
use Konventix\Platform\Data\Blocks\BlockData;
use Konventix\Platform\Data\FooterColumnsData;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\Operator;

/**
 * Replaces one of the operator's footer column sets — operator-wide, or one
 * brand's own — with the submitted columns, in the submitted order. The
 * same replace-all shape as {@see UpdateFooterLinks}, and each column's
 * block list is validated through the same block composition pipeline a
 * static page uses, restricted to the block types that make sense in a
 * footer.
 */
final class UpdateFooterColumns implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;
    use ValidatesBlockComposition;

    public static function capability(): BackedEnum
    {
        return Permission::ManageFooterLinks;
    }

    /** Step 5 (R64): a brand's footer in scope; the operator's own (null) for operator users only. */
    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $data = $arguments[1] ?? null;

        return is_object($data) && property_exists($data, 'brandId') && $this->mayWriteScopeRow($actor, $data->brandId);
    }

    /**
     * The one list of block types a footer column may hold: the write below
     * validates against it and the footer editor offers exactly these
     * (`FooterLinksAdminController`). `instance-version` is D-PLT-18's.
     *
     * @var list<string>
     */
    public const array FOOTER_BLOCKS = ['text', 'social-links', InstanceVersionBlock::KEY];

    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly InvalidateBrandCache $invalidation,
    ) {}

    /** @return list<FooterColumn> */
    public function handle(Operator $operator, FooterColumnsData $data): array
    {
        $this->guardBrand($operator, $data->brandId);
        $brand = $data->brandId === null ? null : Brand::query()->find($data->brandId);

        $columns = $this->withinBrand($brand, function () use ($data): array {
            $validated = [];

            foreach (array_values($data->columns) as $index => $column) {
                $validated[] = [
                    'heading' => $column->heading,
                    'blocks' => $this->validateBlocks(
                        $this->registry,
                        array_values(array_map(fn (BlockData $block): array => $block->toArray(), $column->blocks)),
                        self::FOOTER_BLOCKS,
                        "columns.{$index}.blocks",
                    ),
                ];
            }

            return $validated;
        });

        return DB::transaction(function () use ($operator, $data, $columns): array {
            FooterColumn::query()
                ->where('operator_id', $operator->getKey())
                ->when($data->brandId === null, fn ($q) => $q->whereNull('brand_id'))
                ->when($data->brandId !== null, fn ($q) => $q->where('brand_id', $data->brandId))
                ->delete();

            // The delete above fires no model event; an emptied list must
            // still invalidate the cached footer (0.24.0 §4a).
            $this->invalidation->footerReplaced((string) $operator->getKey(), $data->brandId);

            $saved = [];

            foreach ($columns as $position => $column) {
                $row = new FooterColumn(['heading' => $column['heading'], 'blocks' => $column['blocks'], 'position' => $position]);
                $row->operator_id = $operator->getKey();
                $row->brand_id = $data->brandId;
                $row->save();
                $saved[] = $row;
            }

            AfterCommit::dispatch(new PlatformActionRecorded('platform.footer-columns-saved', $data->brandId ?? (string) $operator->getKey(), $data->brandId, ['columns' => count($saved)]));

            return $saved;
        });
    }

    /**
     * A brand's columns may only be edited under the operator that runs it.
     */
    private function guardBrand(Operator $operator, ?string $brandId): void
    {
        if ($brandId === null) {
            return;
        }

        $owned = Brand::query()->whereKey($brandId)->where('operator_id', $operator->getKey())->exists();

        if (! $owned) {
            throw ValidationException::withMessages(['brandId' => __('That brand is not this operator\'s.')]);
        }
    }
}
