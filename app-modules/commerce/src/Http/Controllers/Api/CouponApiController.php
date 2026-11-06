<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Konventix\Commerce\Actions\AddSharedCouponCode;
use Konventix\Commerce\Actions\ArchiveCoupon;
use Konventix\Commerce\Actions\DisableCoupon;
use Konventix\Commerce\Actions\DisableCouponCode;
use Konventix\Commerce\Actions\EnableCoupon;
use Konventix\Commerce\Actions\GenerateCouponCodes;
use Konventix\Commerce\Actions\GiveCouponUseBack;
use Konventix\Commerce\Actions\IssuePersonalCouponCodes;
use Konventix\Commerce\Actions\SaveCoupon;
use Konventix\Commerce\Data\CommerceCouponCodeData;
use Konventix\Commerce\Data\CommerceCouponData;
use Konventix\Commerce\Data\CommerceCouponRedemptionData;
use Konventix\Commerce\Data\SaveCouponData;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponRedemption;
use Konventix\Commerce\Queries\CouponCodesQuery;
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
    #[Endpoint(summary: 'List the coupons of the brand', errors: ['validation_failed'], query: ['status' => 'string', 'event' => 'string'])]
    #[Returns(list: true, data: CommerceCouponData::class)]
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

        return ListEnvelope::from($page, fn (Coupon $coupon): array => CommerceCouponData::ofModel($coupon)->toArray());
    }

    #[Endpoint(summary: 'Create a coupon with its targets and audience', errors: ['validation_failed'], request: SaveCouponData::class)]
    #[Returns(data: CommerceCouponData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $coupon = $dispatcher->dispatch(SaveCoupon::class, $this->brand($request), null, SaveCouponData::validateAndCreate($request->all()));

        return response()->json(['data' => CommerceCouponData::ofModel($this->find($request, $dispatcher, (string) $coupon->getKey()))->toArray()], 201);
    }

    #[Endpoint(summary: 'Change a coupon, its targets and its audience', errors: ['validation_failed', 'not_found'], request: SaveCouponData::class)]
    #[Returns(data: CommerceCouponData::class)]
    public function update(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);
        $dispatcher->dispatch(SaveCoupon::class, $this->brand($request), $model, SaveCouponData::validateAndCreate($request->all()));

        return response()->json(['data' => CommerceCouponData::ofModel($this->find($request, $dispatcher, $coupon))->toArray()]);
    }

    #[Endpoint(summary: 'Switch a coupon off', errors: ['not_found'])]
    #[Returns(data: CommerceCouponData::class)]
    public function disable(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->dispatch(DisableCoupon::class, $this->find($request, $dispatcher, $coupon));

        return response()->json(['data' => CommerceCouponData::ofModel($this->find($request, $dispatcher, $coupon))->toArray()]);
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
            'code' => ['required_if:mode,shared', 'string', 'min:4', 'max:32'],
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
    #[Returns(list: true, data: CommerceCouponRedemptionData::class)]
    public function redemptions(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);
        $state = $request->validate(['state' => ['nullable', 'in:reserved,spent,released']])['state'] ?? null;

        $page = $dispatcher->query(CouponRedemptionsQuery::class, $model)
            ->when($state !== null, static fn (Builder $query): Builder => $query->where('state', $state))
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, static fn (CouponRedemption $redemption): array => CommerceCouponRedemptionData::ofModel($redemption)->toArray());
    }

    #[Endpoint(summary: 'One coupon with its targets and audience')]
    #[Returns(data: CommerceCouponData::class)]
    public function show(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        return response()->json(['data' => CommerceCouponData::ofModel($this->find($request, $dispatcher, $coupon))->toArray()]);
    }

    /** `:enable` (D-V1-01): switches a coupon back on; an archived one stays archived and off. */
    #[Endpoint(summary: 'Switch a coupon back on', errors: ['not_found'])]
    #[Returns(data: CommerceCouponData::class)]
    public function enable(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->dispatch(EnableCoupon::class, $this->find($request, $dispatcher, $coupon));

        return response()->json(['data' => CommerceCouponData::ofModel($this->find($request, $dispatcher, $coupon))->toArray()]);
    }

    /** `:archive`: takes the coupon out of the index and switches it off; its codes and uses stay for the books. */
    #[Endpoint(summary: 'Archive a coupon', errors: ['not_found'])]
    #[Returns(data: CommerceCouponData::class)]
    public function archive(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $dispatcher->dispatch(ArchiveCoupon::class, $this->find($request, $dispatcher, $coupon));

        return response()->json(['data' => CommerceCouponData::ofModel($this->find($request, $dispatcher, $coupon))->toArray()]);
    }

    /** Personal codes name whose they are: a personal-data read. */
    #[Endpoint(summary: 'List the codes of a coupon with their uses', errors: ['not_found'], query: ['limit' => 'int', 'cursor' => 'string'])]
    #[Returns(list: true, data: CommerceCouponCodeData::class)]
    public function codeIndex(Request $request, string $coupon, ActionDispatcher $dispatcher): JsonResponse
    {
        $page = $dispatcher->query(CouponCodesQuery::class, $this->find($request, $dispatcher, $coupon))
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, static fn (CouponCode $code): array => CommerceCouponCodeData::ofModel($code)->toArray());
    }

    /** `:disable` on a code (the released coupon route keeps its slash): the coupon and its other codes stay usable. */
    #[Endpoint(summary: 'Switch one code of a coupon off', errors: ['not_found'])]
    #[Returns(data: CommerceCouponCodeData::class)]
    public function disableCode(Request $request, string $coupon, string $code, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);
        abort_unless(Str::isUlid($code), 404);

        /** @var CouponCode $row */
        $row = $dispatcher->query(CouponCodesQuery::class, $model)->whereKey($code)->firstOrFail();
        $dispatcher->dispatch(DisableCouponCode::class, $row);

        return response()->json(['data' => CommerceCouponCodeData::ofModel($dispatcher->query(CouponCodesQuery::class, $model)->whereKey($code)->firstOrFail())->toArray()]);
    }

    /**
     * Returns a spent use, or a reserved use no order holds, so the person may
     * use the code again; the row stays, released with the reason. Audited by
     * the Action. No dry run and no MCP tool: it changes what a buyer may claim.
     */
    #[Endpoint(summary: 'Give a spent coupon use back, with a reason', errors: ['validation_failed', 'not_found'], requestShape: ['reason' => 'string'])]
    #[Returns(data: CommerceCouponRedemptionData::class)]
    public function giveBack(Request $request, string $coupon, string $redemption, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->find($request, $dispatcher, $coupon);
        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        abort_unless(Str::isUlid($redemption), 404);

        /** @var CouponRedemption $row */
        $row = $dispatcher->query(CouponRedemptionsQuery::class, $model)->whereKey($redemption)->firstOrFail();

        /** @var CouponRedemption $released */
        $released = $dispatcher->dispatch(GiveCouponUseBack::class, $row, (string) $validated['reason']);

        return response()->json(['data' => CommerceCouponRedemptionData::ofModel($released)->toArray()]);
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
}
