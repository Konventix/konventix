<?php

declare(strict_types=1);

namespace Konventix\Platform\Caching;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\BrandMenuItem;
use Konventix\Platform\Models\BrandStorageSetting;
use Konventix\Platform\Models\FooterColumn;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Models\ThemeFont;
use Konventix\Platform\Operators\ConsoleShellCache;
use Laravel\Pennant\Events\AllFeaturesPurged;
use Laravel\Pennant\Events\FeatureDeleted;
use Laravel\Pennant\Events\FeaturesPurged;
use Laravel\Pennant\Events\FeatureUpdated;
use Laravel\Pennant\Events\FeatureUpdatedForAllScopes;
use WeakMap;

/**
 * Which writes move `BrandCache`'s versions (0.24.0 §4a), in one place.
 *
 * An observer on every model a cached reader reads, rather than a bump in
 * each Action: the same rows are also written by the token API, the install
 * command, seeders and the brand's own model hooks, and an observer sees
 * every Eloquent write whichever path made it. The few query-builder
 * deletes that bypass model events (UpdateBrandMenu, UpdateFooterLinks,
 * UpdateFooterColumns replace their rows wholesale) bump explicitly in the
 * Action. Pennant writes arrive as Pennant's own events.
 *
 * Every bump waits for the outermost commit (`DB::afterCommit`, which runs
 * at once outside a transaction and is dropped on rollback): bumping before
 * the commit would let a concurrent reader cache the old rows under the new
 * version.
 *
 * | Source                         | Bumps                                         |
 * |--------------------------------|-----------------------------------------------|
 * | Brand                          | the brand, and the global host map            |
 * | BrandDomain                    | the global host map                           |
 * | Operator (any column)          | the global version: host map, operator row, api hosts |
 * | Operator (locale, date/time format) | every brand of the operator              |
 * | Operator (small_business_scheme)    | every brand of the operator (shop and registration end prices) |
 * | Commerce's Product (publish state) | the product's brand (shop nav visibility; Commerce's own observer) |
 * | BrandMenuItem, StaticPage      | the item's brand (menu)                       |
 * | FooterLink, FooterColumn       | the row's brand, or every brand of its operator for an operator-wide row |
 * | Theme                          | the brand theme's brand; every brand for a catalogue theme |
 * | ThemeFont                      | every brand (heading font samples)            |
 * | BrandStorageSetting            | the brand (identity media URLs, CSP origins)  |
 * | MediaItem                      | every brand wearing it as a logo or favicon — captured while `deleting`, because the logo FKs null on delete |
 * | Brand, Operator, BrandStorageSetting | also the operator's console shell lists (ConsoleShellCache) |
 * | Pennant feature write          | the scoped brand; every brand for a global one |
 */
final class InvalidateBrandCache
{
    /**
     * The brands wearing a media item, read while it is `deleting`: by
     * `deleted` the logo and favicon FKs are already nulled (`nullOnDelete`),
     * so a lookup then finds no wearer to bump. Static because the
     * dispatcher builds a fresh observer for every event; weak so an item
     * whose delete never finished takes its entry with it.
     *
     * @var WeakMap<MediaItem, list<string>>|null
     */
    private static ?WeakMap $wearersBeingDeleted = null;

    public function saved(Model $model): void
    {
        $this->invalidate($model);
    }

    public function deleting(Model $model): void
    {
        if ($model instanceof MediaItem) {
            self::$wearersBeingDeleted ??= new WeakMap;
            self::$wearersBeingDeleted[$model] = $this->brandsWearing((string) $model->getKey());
        }
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof MediaItem) {
            $wearers = self::$wearersBeingDeleted[$model] ?? [];
            unset(self::$wearersBeingDeleted[$model]);

            $this->bumpAfterCommit($wearers);

            return;
        }

        $this->invalidate($model);
    }

    public function featureUpdated(FeatureUpdated|FeatureDeleted $event): void
    {
        if ($event->scope instanceof Brand) {
            $this->bumpAfterCommit([(string) $event->scope->getKey()]);
        }
    }

    public function featuresChangedForEveryone(FeatureUpdatedForAllScopes|FeaturesPurged|AllFeaturesPurged $event): void
    {
        $this->bumpAfterCommit($this->allBrandIds());
    }

    private function invalidate(Model $model): void
    {
        $shell = app(ConsoleShellCache::class);

        match (true) {
            $model instanceof Brand => $shell->bumpOperators([$model->operator_id, $model->getOriginal('operator_id')]),
            $model instanceof Operator => $shell->bumpOperators([(string) $model->getKey()]),
            $model instanceof BrandStorageSetting => $shell->bumpForBrand((string) $model->brand_id),
            default => null,
        };

        match (true) {
            $model instanceof Brand => $this->bumpAfterCommit([(string) $model->getKey()], global: true),
            $model instanceof BrandDomain => $this->bumpAfterCommit([], global: true),
            $model instanceof Operator => $this->operatorChanged($model),
            $model instanceof BrandMenuItem,
            $model instanceof StaticPage,
            $model instanceof BrandStorageSetting => $this->bumpAfterCommit($this->ownBrandIds($model)),
            $model instanceof FooterLink,
            $model instanceof FooterColumn => $this->footerChanged($model),
            $model instanceof Theme => $this->bumpAfterCommit($model->isCatalogue() ? $this->allBrandIds() : $this->ownBrandIds($model)),
            $model instanceof ThemeFont => $this->bumpAfterCommit($this->allBrandIds()),
            $model instanceof MediaItem => $this->bumpAfterCommit($this->brandsWearing((string) $model->getKey())),
            default => null,
        };
    }

    /**
     * The admin host is in the global host map and the whole row is cached
     * (`CachedRows`) under the global version; the language and the date and
     * time conventions are also in each of the operator's brands
     * (`BrandOperatorPreferences`).
     */
    private function operatorChanged(Operator $operator): void
    {
        $isNewOrGone = ! $operator->exists || $operator->wasRecentlyCreated;

        // The global version carries the host map, the cached operator row
        // (`CachedRows`) and the API host list: any column change moves it.
        if ($isNewOrGone || $operator->wasChanged()) {
            $this->bumpAfterCommit([], global: true);
        }

        if ($isNewOrGone || $operator->wasChanged(['locale', 'date_format', 'time_format', 'small_business_scheme'])) {
            $this->bumpAfterCommit($this->operatorBrandIds((string) $operator->getKey()));
        }
    }

    private function footerChanged(FooterLink|FooterColumn $row): void
    {
        $brandIds = $this->ownBrandIds($row);

        $original = $row->getRawOriginal();

        // An operator-wide row — now or before this write — shows on every
        // brand of the operator.
        if ($row->brand_id === null || ($original !== [] && ($original['brand_id'] ?? null) === null)) {
            $brandIds = [...$brandIds, ...$this->operatorBrandIds((string) $row->operator_id)];
        }

        $this->bumpAfterCommit($brandIds);
    }

    /**
     * The row's brand, and the brand it belonged to before this write.
     *
     * @return list<string>
     */
    private function ownBrandIds(Model $model): array
    {
        return array_values(array_filter(
            [$model->getAttribute('brand_id'), $model->getOriginal('brand_id')],
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        ));
    }

    /**
     * @return list<string>
     */
    private function brandsWearing(string $mediaId): array
    {
        return $this->brandIds(Brand::query()->withoutGlobalScopes()->where(fn ($query) => $query
            ->where('logo_media_id', $mediaId)
            ->orWhere('logo_dark_media_id', $mediaId)
            ->orWhere('favicon_media_id', $mediaId)));
    }

    /**
     * @return list<string>
     */
    private function operatorBrandIds(string $operatorId): array
    {
        return $this->brandIds(Brand::query()->withoutGlobalScopes()->where('operator_id', $operatorId));
    }

    /**
     * @return list<string>
     */
    private function allBrandIds(): array
    {
        return $this->brandIds(Brand::query()->withoutGlobalScopes());
    }

    /**
     * @param  Builder<Brand>  $query
     * @return list<string>
     */
    private function brandIds(Builder $query): array
    {
        return array_values($query->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
    }

    /**
     * For an Action that replaced a brand's rows with a query-builder delete,
     * which fires no model event (UpdateBrandMenu).
     */
    public function brandChanged(string $brandId): void
    {
        $this->bumpAfterCommit([$brandId]);
    }

    /**
     * For an Action that deleted brand domains with a query-builder delete
     * (UpdateBrand): the host map is global.
     */
    public function hostsChanged(): void
    {
        $this->bumpAfterCommit([], global: true);
    }

    /**
     * For an Action that replaced a footer list wholesale (UpdateFooterLinks,
     * UpdateFooterColumns): the brand's own list, or every brand of the
     * operator for the operator-wide one.
     */
    public function footerReplaced(string $operatorId, ?string $brandId): void
    {
        $this->bumpAfterCommit($brandId === null ? $this->operatorBrandIds($operatorId) : [$brandId]);
    }

    /**
     * @param  list<string>  $brandIds
     */
    private function bumpAfterCommit(array $brandIds, bool $global = false): void
    {
        $brandIds = array_values(array_unique($brandIds));

        if ($brandIds === [] && ! $global) {
            return;
        }

        // Resolved inside the callback: it may run after this request's
        // scoped instances are gone (a queued job's commit).
        DB::afterCommit(static function () use ($brandIds, $global): void {
            $cache = app(BrandCache::class);

            foreach ($brandIds as $brandId) {
                $cache->bump($brandId);
            }

            if ($global) {
                $cache->bumpGlobal();
            }
        });
    }
}
