<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddSharedCouponCode;
use Konventix\Commerce\Actions\DisableCoupon;
use Konventix\Commerce\Actions\GenerateCouponCodes;
use Konventix\Commerce\Actions\IssuePersonalCouponCodes;
use Konventix\Commerce\Actions\SaveCoupon;
use Konventix\Commerce\Data\SaveCouponData;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponAudience;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Queries\CouponQuery;
use Konventix\Commerce\Queries\CouponRedemptionsQuery;
use Konventix\Commerce\Queries\CouponsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;

/**
 * Coupons through the Token API (#440, coupons spec §6): management only —
 * the API never checks out. Every read is the console's Query, every write
 * the console's Action, through the dispatcher (ADR-0015; the "/v1
 * controllers on the dispatcher" and Commerce controller arch rules). The
 * token's permission is `commerce.manage-coupons` held through its roles
 * (ADR-0073: no per-route abilities).
 *
 * A coupon id is looked up through `CouponQuery` narrowed to the path's
 * brand (the codes and redemptions Queries trust that lookup), so another brand's coupon is simply absent: 404, never 403.
 * Writes are `dryRunSafe`: their Actions are `DryRunSafe`, and personal
 * issuing queues its job after commit, so a dry run's rollback drops it.
 */
final class CouponApiController
{
    public const array COUPON_SHAPE = [
        'id' => 'string',
        'name' => 'string',
        'kind' => 'string',
        'value' => 'string',
        'combinable' => 'bool',
        'startsAt' => '?string',
        'endsAt' => '?string',
        'minOrderGross' => '?string',
        'maxUses' => '?int',
        'maxUsesPerPerson' => '?int',
        'maxUnitsPerOrder' => '?int',
        'status' => 'string',
        'uses' => 'int',
        'targets' => [['kind' => 'string', 'targetId' => 'string']],
        'audiences' => [['rule' => 'string', 'eventId' => 'string']],
    ];

    #[Endpoint(summary: 'List the coupons of the brand', errors: ['validation_failed'], query: ['status' => 'string', 'event' => 'string'])]
    #[Returns(list: true, shape: self::COUPON_SHAPE)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', 'in:active,scheduled,expired,disabled,archived'],
            'event' => ['nullable', 'ulid'],
        ]);

        $status = match ($filters['status'] ?? null) {
            'disabled' => CouponStatus::SwitchedOff->value,
            default => $filters['status'] ?? null,
        };

        $page = $dispatcher->query(CouponsQuery::class, [(string) $this->brand($request)->getKey()], $status, $filters['event'] ?? null)
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (Coupon $coupon): array => self::map($coupon));
    }

    #[Endpoint(summary: 'Create a coupon with its targets and audience', errors: ['validation_failed'], request: SaveCouponData::class)]
    #[Returns(shape: self::COUPON_SHAPE, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $coupon = $dispatcher->dispatch(SaveCoupon::class, $this->brand($request), null, SaveCouponData::validateAndCreate($request->all()));

        return response()->json(['data' => self::map($this->find($request, $dispatcher, (string) $coupon->getKey()))], 201);
    }

    #[Endpoint(summary: 'Change a coupon, its targets and its audience', errors: ['validation_failed', 'not_found'], request: SaveCouponData::class)]
    #[Returns(shape: self::COUPON_SHAPE)]
    public function update(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);
        $dispatcher->dispatch(SaveCoupon::class, $this->brand($request), $model, SaveCouponData::validateAndCreate($request->all()));

        return response()->json(['data' => self::map($this->find($request, $dispatcher, $coupon))]);
    }

    #[Endpoint(summary: 'Switch a coupon off', errors: ['not_found'])]
    #[Returns(shape: self::COUPON_SHAPE)]
    public function disable(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->dispatch(DisableCoupon::class, $this->find($request, $dispatcher, $coupon));

        return response()->json(['data' => self::map($this->find($request, $dispatcher, $coupon))]);
    }

    #[Endpoint(
        summary: 'Add a shared code, generate single-use codes, or issue personal codes to accounts',
        errors: ['validation_failed', 'not_found'],
        requestShape: ['mode' => 'string', 'code' => '?string', 'maxUses' => '?int', 'count' => '?int', 'userIds' => 'string[]', 'notify' => 'bool'],
    )]
    #[Returns(shape: ['mode' => 'string', 'codes' => [['id' => 'string', 'code' => 'string', 'maxUses' => '?int']], 'queued' => 'int'], status: 201)]
    public function codes(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);

        $input = $request->validate([
            'mode' => ['required', 'in:shared,generate,personal'],
            'code' => ['required_if:mode,shared', 'string', 'min:4', 'max:40'],
            'maxUses' => ['nullable', 'integer', 'min:1'],
            'count' => ['required_if:mode,generate', 'integer', 'between:1,1000'],
            'userIds' => ['required_if:mode,personal', 'array', 'min:1', 'max:1000'],
            'userIds.*' => ['ulid', 'distinct'],
            'notify' => ['boolean'],
        ]);

        /** @var list<CouponCode> $codes */
        $codes = match ($input['mode']) {
            'shared' => [$dispatcher->dispatch(AddSharedCouponCode::class, $model, (string) $input['code'], isset($input['maxUses']) ? (int) $input['maxUses'] : null)],
            'generate' => $dispatcher->dispatch(GenerateCouponCodes::class, $model, (int) $input['count']),
            default => [],
        };

        // Personal issuing is queued (Task 11): the codes are written by the
        // job, so the answer is how many accounts were queued, not the codes.
        $queued = $input['mode'] === 'personal'
            ? (int) $dispatcher->dispatch(IssuePersonalCouponCodes::class, $model, array_values($input['userIds']), (bool) ($input['notify'] ?? false))
            : 0;

        return response()->json(['data' => [
            'mode' => $input['mode'],
            'codes' => array_map(static fn (CouponCode $code): array => [
                'id' => (string) $code->getKey(),
                'code' => $code->code,
                'maxUses' => $code->max_uses,
            ], $codes),
            'queued' => $queued,
        ]], 201);
    }

    #[Endpoint(summary: 'List the redemptions of a coupon', errors: ['validation_failed', 'not_found'], query: ['state' => 'string'])]
    #[Returns(list: true, shape: [
        'id' => 'string', 'couponCodeId' => 'string', 'payerUserId' => 'string', 'state' => 'string',
        'orderId' => '?string', 'registrationId' => '?string', 'discountNet' => 'string', 'discountGross' => 'string',
        'currency' => 'string', 'reservedAt' => '?string', 'spentAt' => '?string', 'releasedAt' => '?string', 'releasedReason' => '?string',
    ])]
    public function redemptions(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);
        $state = $request->validate(['state' => ['nullable', 'in:reserved,spent,released']])['state'] ?? null;

        $page = $dispatcher->query(CouponRedemptionsQuery::class, $model)
            ->when($state !== null, static fn (Builder $query): Builder => $query->where('state', $state))
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, static fn (CouponRedemption $redemption): array => [
            'id' => (string) $redemption->getKey(),
            'couponCodeId' => (string) $redemption->coupon_code_id,
            'payerUserId' => (string) $redemption->payer_user_id,
            'state' => $redemption->state->value,
            'orderId' => $redemption->order_id,
            'registrationId' => $redemption->registration_id,
            'discountNet' => (string) $redemption->discount_net,
            'discountGross' => (string) $redemption->discount_gross,
            'currency' => $redemption->currency,
            'reservedAt' => $redemption->created_at?->toIso8601String(),
            'spentAt' => $redemption->spent_at?->toIso8601String(),
            'releasedAt' => $redemption->released_at?->toIso8601String(),
            'releasedReason' => $redemption->released_reason,
        ]);
    }

    private function brand(Request $request): Brand
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        return $brand;
    }

    private function find(Request $request, ActionDispatcher $dispatcher, string $id): Coupon
    {
        abort_unless(Str::isUlid($id), 404);

        $coupon = $dispatcher->query(CouponQuery::class, [(string) $this->brand($request)->getKey()])->find($id);
        abort_if($coupon === null, 404);

        return $coupon;
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(Coupon $coupon): array
    {
        return [
            'id' => (string) $coupon->getKey(),
            'name' => $coupon->name,
            'kind' => $coupon->kind->value,
            'value' => (string) $coupon->value,
            'combinable' => (bool) $coupon->combinable,
            'startsAt' => $coupon->starts_at->toIso8601String(),
            'endsAt' => $coupon->ends_at?->toIso8601String(),
            'minOrderGross' => $coupon->min_order_gross === null ? null : (string) $coupon->min_order_gross,
            'maxUses' => $coupon->max_uses,
            'maxUsesPerPerson' => $coupon->max_uses_per_person,
            'maxUnitsPerOrder' => $coupon->max_units_per_order,
            'status' => match ($status = CouponStatus::of($coupon, now())) {
                CouponStatus::SwitchedOff => 'disabled',
                default => $status->value,
            },
            'uses' => (int) $coupon->getAttribute('uses_count'),
            'targets' => $coupon->targets->map(static fn (CouponTarget $target): array => [
                'kind' => $target->kind->value,
                'targetId' => (string) $target->target_id,
            ])->values()->all(),
            'audiences' => $coupon->audiences->map(static fn (CouponAudience $audience): array => [
                'rule' => $audience->rule->value,
                'eventId' => (string) $audience->event_id,
            ])->values()->all(),
        ];
    }
}
