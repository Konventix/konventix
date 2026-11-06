<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\ArchiveCoupon;
use Konventix\Commerce\Actions\DisableCoupon;
use Konventix\Commerce\Actions\EnableCoupon;
use Konventix\Commerce\Actions\SaveCoupon;
use Konventix\Commerce\Coupons\CouponSummary;
use Konventix\Commerce\Data\CouponEditorData;
use Konventix\Commerce\Data\CouponRowData;
use Konventix\Commerce\Data\SaveCouponData;
use Konventix\Commerce\Enums\CouponAudienceRule;
use Konventix\Commerce\Enums\CouponKind;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Queries\CouponQuery;
use Konventix\Commerce\Queries\CouponsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Data\TargetOptionData;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorSettings;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Targets\TargetDirectory;
use RuntimeException;

/**
 * Operator console: a brand's coupons (coupons spec §9, #440). Route
 * middleware already requires the admin host, auth and
 * `platform.access-admin`.
 *
 * Dispatcher-only (ADR-0015): reads through `CouponsQuery`/`CouponQuery`,
 * writes through `SaveCoupon`, `DisableCoupon`, `EnableCoupon` and
 * `ArchiveCoupon`, all under `commerce.manage-coupons`. The Query runs
 * first in the method body, so a person without the permission is told 403
 * before any 404 (`store()`/`update()` validate their Data object before the
 * body, so invalid input is answered 422 first); a coupon outside the
 * console scope is 404.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class CouponAdminController
{
    use HasDataTableQuery;

    public function index(Request $request, ActionDispatcher $dispatcher, ConsoleScope $scope, ConsoleEventSources $events, TargetDirectory $targets, OperatorSettings $settings): Response
    {
        // The capability check, before anything about the request is read.
        $dispatcher->query(CouponsQuery::class, []);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['name', 'starts_at', 'ends_at', 'updated_at'], default: 'name');
        $brandId = $this->resolveBrandFilter($request);
        $filters = $this->resolveFilters($request, ['status' => CouponStatus::values(), 'event' => null]);
        $brandNames = $scope->brandNames();
        $now = now();
        $currencies = [];

        $coupons = $dispatcher->query(CouponsQuery::class, $scope->brandIds(), $filters['status'], $filters['event'])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'ilike', '%'.$request->string('search')->trim().'%');
            })
            ->when($brandId !== null, fn ($query) => $query->forBrand($brandId))
            ->orderBy($sort['column'], $sort['direction'])
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();

        return Inertia::render('admin/coupons/Index', [
            'coupons' => $coupons->through(function (Coupon $coupon) use ($brandNames, $now, $targets, $settings, &$currencies): array {
                $currency = $currencies[$coupon->brand_id] ??= $this->currencyFor($settings, (string) $coupon->brand_id);

                return (new CouponRowData(
                    id: (string) $coupon->getKey(),
                    name: $coupon->name,
                    brandName: $brandNames[$coupon->brand_id] ?? '—',
                    summary: CouponSummary::of($coupon, $currency),
                    targets: $this->targetsSummary($coupon, $targets),
                    audience: $this->audienceSummary($coupon, $targets),
                    startsAt: $coupon->starts_at->toIso8601String(),
                    endsAt: $coupon->ends_at?->toIso8601String(),
                    uses: (int) $coupon->getAttribute('uses_count'),
                    maxUses: $coupon->max_uses,
                    status: CouponStatus::of($coupon, $now)->value,
                    discountGrossSpent: number_format((float) ($coupon->discount_gross_spent ?? 0), 2, '.', ''),
                    currency: $currency,
                ))->toArray();
            }),
            'brands' => $this->brandOptions(),
            'events' => array_map(
                fn (array $event): array => ['id' => $event['id'], 'name' => $event['name']],
                $events->eventsFor($brandId),
            ),
            'filters' => $this->currentFilters($request, $sort, $perPage, ['brand' => $brandId, ...$filters]),
        ]);
    }

    public function create(ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope, TargetDirectory $targets): Response|RedirectResponse
    {
        $dispatcher->query(CouponsQuery::class, []);

        $brand = $selection->brandId() === null ? null : $scope->brand($selection->brandId());

        if ($brand === null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Pick a brand in the console shell first.')]);

            return to_route('admin.coupons.index');
        }

        return Inertia::render('admin/coupons/Edit', $this->editorProps(null, $brand, $targets));
    }

    /**
     * Creation resolves the brand from the console's own selection —
     * `SaveCouponData` carries no `brandId`.
     */
    public function store(SaveCouponData $data, ActionDispatcher $dispatcher, ConsoleSelection $selection, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->query(CouponsQuery::class, []);

        $brand = $selection->brandId() === null ? null : $scope->brand($selection->brandId());

        if ($brand === null) {
            throw ValidationException::withMessages(['brand' => __('Pick a brand in the console shell first.')]);
        }

        /** @var Coupon $coupon */
        $coupon = $dispatcher->dispatch(SaveCoupon::class, $brand, null, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Coupon created.')]);

        return to_route('admin.coupons.edit', $coupon->getKey());
    }

    public function edit(string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope, TargetDirectory $targets): Response
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $brand = $scope->brand((string) $model->brand_id) ?? abort(404);

        return Inertia::render('admin/coupons/Edit', $this->editorProps($model, $brand, $targets));
    }

    public function update(string $coupon, SaveCouponData $data, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $brand = $scope->brand((string) $model->brand_id) ?? abort(404);

        $dispatcher->dispatch(SaveCoupon::class, $brand, $model, $data);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Coupon saved.')]);

        return to_route('admin.coupons.edit', $model->getKey());
    }

    public function disable(string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(DisableCoupon::class, $this->findCoupon($dispatcher, $scope, $coupon));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Coupon switched off.')]);

        return back();
    }

    public function enable(string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(EnableCoupon::class, $this->findCoupon($dispatcher, $scope, $coupon));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Coupon switched on.')]);

        return back();
    }

    public function archive(string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $dispatcher->dispatch(ArchiveCoupon::class, $this->findCoupon($dispatcher, $scope, $coupon));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Coupon archived.')]);

        return to_route('admin.coupons.index');
    }

    /** The coupon inside the console scope, found under `ManageCoupons`; 404 for any other. */
    private function findCoupon(ActionDispatcher $dispatcher, ConsoleScope $scope, string $coupon): Coupon
    {
        /** @var Coupon|null $model */
        $model = $dispatcher->query(CouponQuery::class, $scope->brandIds())->find($coupon);

        abort_if($model === null, 404);

        return $model;
    }

    /**
     * @return array<string, mixed>
     */
    private function editorProps(?Coupon $coupon, Brand $brand, TargetDirectory $targets): array
    {
        $kinds = array_map(fn (CouponTargetKind $kind): string => $kind->value, CouponTargetKind::cases());
        $options = array_values(array_filter(
            $targets->optionsFor((string) $brand->getKey()),
            fn (TargetOptionData $option): bool => in_array($option->kind, $kinds, true),
        ));

        return [
            'coupon' => $coupon === null ? null : CouponEditorData::ofModel($coupon, $brand->name, $targets, now())->toArray(),
            'brandName' => $brand->name,
            'kinds' => array_map(fn (CouponKind $kind): string => $kind->value, CouponKind::cases()),
            'targetKinds' => $kinds,
            'audienceRules' => array_map(fn (CouponAudienceRule $rule): string => $rule->value, CouponAudienceRule::cases()),
            'targetOptions' => array_map(fn (TargetOptionData $option): array => $option->toArray(), $options),
            'events' => array_values(array_map(
                fn (TargetOptionData $option): array => ['id' => $option->id, 'name' => $option->label],
                array_filter($options, fn (TargetOptionData $option): bool => $option->kind === CouponTargetKind::Event->value),
            )),
        ];
    }

    private function targetsSummary(Coupon $coupon, TargetDirectory $targets): string
    {
        if ($coupon->targets->isEmpty()) {
            return __('Everything');
        }

        $labels = $coupon->targets
            ->take(3)
            // map-ok: joins display labels into one summary string; the row itself is CouponRowData.
            ->map(fn (CouponTarget $target): string => $targets->labelFor($target->kind->value, (string) $target->target_id) ?? __('Unknown'))
            ->implode(', ');
        $rest = $coupon->targets->count() - 3;

        return $labels.($rest > 0 ? ' +'.$rest : '');
    }

    private function audienceSummary(Coupon $coupon, TargetDirectory $targets): ?string
    {
        if ($coupon->audiences->isEmpty()) {
            return null;
        }

        $events = $coupon->audiences->pluck('event_id')->unique()->values();
        $labels = $events
            ->take(3)
            // map-ok: joins display labels into one summary string; the row itself is CouponRowData.
            ->map(fn (mixed $eventId): string => $targets->labelFor('event', (string) $eventId) ?? __('Unknown'))
            ->implode(', ');

        return $labels.($events->count() > 3 ? ' +'.($events->count() - 3) : '');
    }

    private function currencyFor(OperatorSettings $settings, string $brandId): string
    {
        try {
            return $settings->currencyForBrand($brandId);
        } catch (RuntimeException) {
            return 'EUR';
        }
    }
}
