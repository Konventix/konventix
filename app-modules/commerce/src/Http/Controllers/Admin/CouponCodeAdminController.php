<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\AddSharedCouponCode;
use Konventix\Commerce\Actions\DisableCouponCode;
use Konventix\Commerce\Actions\GenerateCouponCodes;
use Konventix\Commerce\Actions\IssuePersonalCouponCodes;
use Konventix\Commerce\Coupons\CouponRecipients;
use Konventix\Commerce\Data\CommerceEventOptionData;
use Konventix\Commerce\Data\CouponCodeRowData;
use Konventix\Commerce\Data\CouponRecipientHitData;
use Konventix\Commerce\Enums\CouponStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Queries\CouponCodesQuery;
use Konventix\Commerce\Queries\CouponQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A coupon's codes (coupons spec §9, #440): add a shared code, generate
 * single-use ones and export them, issue personal ones, switch one off.
 * Dispatcher-only (ADR-0015); every method finds the coupon through
 * `CouponQuery` first — 403 without `commerce.manage-coupons`, 404 outside
 * the console scope.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class CouponCodeAdminController
{
    private const int SEARCH_MIN_CHARACTERS = 2;

    private const int SEARCH_LIMIT = 10;

    public function index(Request $request, string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory, ConsoleEventSources $events): Response
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $search = mb_strtoupper((string) preg_replace('/\s+/u', '', $request->string('search')->toString()));

        $codes = $dispatcher->query(CouponCodesQuery::class, $model)
            ->when($search !== '', fn ($query) => $query->where('code', 'like', '%'.$search.'%'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString();

        $owners = $directory->namesFor(
            array_values(array_filter(array_map(
                fn (CouponCode $code): ?string => $code->owner_user_id === null ? null : (string) $code->owner_user_id,
                $codes->items(),
            ))),
            [(string) $model->brand_id],
        );

        return Inertia::render('admin/coupons/Codes', [
            'coupon' => $this->couponHeader($model, $scope),
            'codes' => $codes->through(fn (CouponCode $code): array => (new CouponCodeRowData(
                id: (string) $code->getKey(),
                code: $code->code,
                personal: $code->owner_user_id !== null,
                ownerName: $owners[(string) $code->owner_user_id]['name'] ?? null,
                ownerUsername: $owners[(string) $code->owner_user_id]['username'] ?? null,
                ownerEmail: $owners[(string) $code->owner_user_id]['email'] ?? null,
                maxUses: $code->max_uses,
                uses: (int) $code->getAttribute('uses_count'),
                disabled: $code->disabled_at !== null,
            ))->toArray()),
            'events' => CommerceEventOptionData::ofEvents($events->eventsFor((string) $model->brand_id)),
            'filters' => ['search' => $request->filled('search') ? $request->string('search')->toString() : null],
        ]);
    }

    public function store(Request $request, string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'maxUses' => ['nullable', 'integer', 'min:1'],
        ]);

        $dispatcher->dispatch(AddSharedCouponCode::class, $model, (string) $validated['code'], isset($validated['maxUses']) ? (int) $validated['maxUses'] : null);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Code added.')]);

        return to_route('admin.coupons.codes.index', $model->getKey());
    }

    public function generate(Request $request, string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $validated = $request->validate(['count' => ['required', 'integer', 'min:1', 'max:'.GenerateCouponCodes::MAX]]);

        $codes = $dispatcher->dispatch(GenerateCouponCodes::class, $model, (int) $validated['count']);

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{1} Generated :count code.|[2,*] Generated :count codes.', count($codes), ['count' => count($codes)])]);

        return to_route('admin.coupons.codes.index', $model->getKey());
    }

    /**
     * Personal codes from any combination of picked accounts, a pasted
     * address list and events' audiences (coupons spec §9). Addresses
     * without an account are named in the toast, never invited (D-CPN-07).
     */
    public function issue(Request $request, string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope, CouponRecipients $recipients, ConsoleEventSources $events): RedirectResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $brandId = (string) $model->brand_id;

        $validated = $request->validate([
            'userIds' => ['sometimes', 'array', 'max:500'],
            'userIds.*' => ['ulid'],
            'emails' => ['nullable', 'string', 'max:100000'],
            'eventIds' => ['sometimes', 'array', 'max:20'],
            'eventIds.*' => ['ulid'],
            'notify' => ['sometimes', 'boolean'],
        ]);

        $brandEvents = array_column($events->eventsFor($brandId), 'id');
        $eventIds = array_values(array_intersect($validated['eventIds'] ?? [], $brandEvents));
        $fromEmails = $recipients->fromEmails($brandId, CouponRecipients::splitEmails((string) ($validated['emails'] ?? '')));

        $userIds = array_values(array_unique([
            ...array_map(strval(...), $validated['userIds'] ?? []),
            ...$fromEmails['userIds'],
            ...$recipients->fromEvents($eventIds),
        ]));

        if ($userIds === [] && $fromEmails['unmatched'] === []) {
            throw ValidationException::withMessages(['recipients' => __('Pick at least one person, address or event.')]);
        }

        /** @var int $queued */
        $queued = $userIds === [] ? 0 : $dispatcher->dispatch(IssuePersonalCouponCodes::class, $model, $userIds, (bool) ($validated['notify'] ?? false));

        $message = trans_choice('{0} Nobody to issue a code to.|{1} Issuing a code to :count person.|[2,*] Issuing codes to :count people.', $queued, ['count' => $queued]);

        if ($fromEmails['unmatched'] !== []) {
            $shown = array_slice($fromEmails['unmatched'], 0, 10);
            $more = count($fromEmails['unmatched']) - count($shown);

            Inertia::flash('toast', ['type' => 'warning', 'message' => $message.' '.__('No account for: :addresses', [
                'addresses' => implode(', ', $shown).($more > 0 ? ' +'.$more : ''),
            ])]);
        } else {
            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
        }

        return to_route('admin.coupons.codes.index', $model->getKey());
    }

    public function csv(string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope): StreamedResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $query = $dispatcher->query(CouponCodesQuery::class, $model)->orderBy('created_at')->orderBy('id');

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['code', 'owner_user_id', 'max_uses', 'uses', 'disabled']);

            foreach ($query->cursor() as $code) {
                /** @var CouponCode $code */
                fputcsv($out, [
                    $this->csvCell($code->code),
                    $code->owner_user_id,
                    $code->max_uses,
                    (int) $code->getAttribute('uses_count'),
                    $code->disabled_at === null ? 'no' : 'yes',
                ]);
            }

            fclose($out);
        }, 'coupon-'.Str::slug($model->name).'-codes.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function disable(string $coupon, string $code, ActionDispatcher $dispatcher, ConsoleScope $scope): RedirectResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);

        /** @var CouponCode|null $row */
        $row = $dispatcher->query(CouponCodesQuery::class, $model)->find($code);
        abort_if($row === null, 404);

        $dispatcher->dispatch(DisableCouponCode::class, $row);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Code switched off.')]);

        return back();
    }

    /**
     * Accounts of the coupon's brand, for the issue picker. The coupon is the
     * capability check; the brand is the reach — never wider.
     */
    public function users(Request $request, string $coupon, ActionDispatcher $dispatcher, ConsoleScope $scope, UserDirectory $directory): JsonResponse
    {
        $model = $this->findCoupon($dispatcher, $scope, $coupon);
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);
        $term = trim($request->string('q')->toString());

        if (mb_strlen($term) < self::SEARCH_MIN_CHARACTERS) {
            return response()->json(['users' => []]);
        }

        return response()->json(['users' => CouponRecipientHitData::collect($directory->search($term, [(string) $model->brand_id], self::SEARCH_LIMIT))]);
    }

    /** A cell a spreadsheet would read as a formula gets a leading apostrophe (CSV injection). */
    private function csvCell(string $value): string
    {
        return $value !== '' && str_contains('=+-@', $value[0]) ? "'".$value : $value;
    }

    private function findCoupon(ActionDispatcher $dispatcher, ConsoleScope $scope, string $coupon): Coupon
    {
        /** @var Coupon|null $model */
        $model = $dispatcher->query(CouponQuery::class, $scope->brandIds())->find($coupon);

        abort_if($model === null, 404);

        return $model;
    }

    /**
     * @return array{id: string, name: string, brandName: string, status: string}
     */
    private function couponHeader(Coupon $coupon, ConsoleScope $scope): array
    {
        return [
            'id' => (string) $coupon->getKey(),
            'name' => $coupon->name,
            'brandName' => $scope->brandNames()[$coupon->brand_id] ?? '—',
            'status' => CouponStatus::of($coupon, now())->value,
        ];
    }
}
