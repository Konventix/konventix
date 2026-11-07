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
use Konventix\Platform\Caching\InvalidateBrandCache;
use Konventix\Platform\Data\FooterLinkData;
use Konventix\Platform\Data\FooterLinksData;
use Konventix\Platform\Enums\FooterLinkKind;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\Events\PlatformActionRecorded;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\Operator;

/**
 * Replaces one of the operator's footer lists — operator-wide, or one
 * brand's own — with the submitted entries, in the submitted order. Position
 * is the array index, so reordering in the UI (a drag) is the same operation
 * as editing a label — there is no separate reorder endpoint to fall out of
 * sync with this one.
 */
final class UpdateFooterLinks implements AuthorizesRows, AuthorizingAction, DryRunSafe
{
    use ChecksConsoleScope;

    public function __construct(private readonly InvalidateBrandCache $invalidation) {}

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
     * @return array<int, FooterLink>
     */
    public function handle(Operator $operator, FooterLinksData $data): array
    {
        $this->guardDestinations($data);
        $this->guardBrand($operator, $data->brandId);

        return DB::transaction(function () use ($operator, $data): array {
            FooterLink::query()
                ->where('operator_id', $operator->getKey())
                ->when($data->brandId === null, fn ($query) => $query->whereNull('brand_id'))
                ->when($data->brandId !== null, fn ($query) => $query->where('brand_id', $data->brandId))
                ->delete();

            // The delete above fires no model event; an emptied list must
            // still invalidate the cached footer (0.24.0 §4a).
            $this->invalidation->footerReplaced((string) $operator->getKey(), $data->brandId);

            $saved = [];

            foreach ($data->links as $position => $link) {
                $row = new FooterLink([
                    'label' => $link->label,
                    'kind' => $link->kind,
                    // Only the column its kind uses is written, so a kind
                    // switch can never leave the other one behind as a stale
                    // destination.
                    'url' => $link->kind === FooterLinkKind::Url ? $link->url : null,
                    'dialog_key' => $link->kind === FooterLinkKind::Dialog ? $link->dialogKey : null,
                    'opens_in_new_tab' => $link->kind === FooterLinkKind::Url && $link->opensInNewTab,
                    'position' => $position,
                ]);
                $row->operator_id = $operator->getKey();
                $row->brand_id = $data->brandId;
                $row->save();

                $saved[] = $row;
            }

            AfterCommit::dispatch(new PlatformActionRecorded('platform.footer-links-saved', $data->brandId ?? (string) $operator->getKey(), $data->brandId, ['links' => count($saved)]));

            return $saved;
        });
    }

    /**
     * A brand's list may only be edited under the operator that runs it.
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

    /**
     * Every entry needs the destination its kind implies. A cross-field
     * invariant rather than a field rule, because `required_if` cannot see a
     * sibling inside an array of entries.
     */
    private function guardDestinations(FooterLinksData $data): void
    {
        foreach ($data->links as $index => $link) {
            $missing = match ($link->kind) {
                FooterLinkKind::Url => $link->url === null || trim($link->url) === '',
                FooterLinkKind::Dialog => $link->dialogKey === null || trim($link->dialogKey) === '',
            };

            if ($missing) {
                throw ValidationException::withMessages([
                    $this->fieldFor($link, $index) => __('This entry needs a destination.'),
                ]);
            }
        }
    }

    private function fieldFor(FooterLinkData $link, int $index): string
    {
        return $link->kind === FooterLinkKind::Url
            ? "links.{$index}.url"
            : "links.{$index}.dialogKey";
    }
}
