<?php

declare(strict_types=1);

namespace Konventix\Registration\Data;

use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Data\EndPriceData;
use Konventix\Platform\Models\Scopes\BrandScope;
use Konventix\Platform\Seating\RowSeating;
use Konventix\Registration\Models\EntryCondition;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Offers\PublicOffers;
use Konventix\Registration\Offers\RegistrationFormCache;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * Inertia props for the public registration form (`GET
 * /events/{event}/register/{type}`, ADR-0009). The single source for what
 * the page is allowed to know about the offer it renders — never an inline
 * `->map(fn ...)` array in the controller.
 *
 * `price` is the declaration and `endPrice` what it actually costs (#234,
 * D-COM-20) — the same pair `PublicOfferData` carries, computed by the same
 * Commerce arithmetic behind Platform's `Pricing\EndPriceCalculator`. This
 * is the page where a consumer concludes the contract, so PAngV (#3) wants
 * the end price here most of all; until #234 it printed "… € net" in hard
 * markup whatever the type declared.
 */
#[TypeScript]
final class RegistrationFormData extends Data
{
    public function __construct(
        public readonly string $registrationTypeId,
        public readonly string $eventId,
        public readonly string $name,
        public readonly string $settlement,
        public readonly string $confirmationGate,
        public readonly ?PriceDeclarationData $price,
        public readonly ?EndPriceData $endPrice,
        public readonly int $termsDays,

        /**
         * The largest quantity this form may offer (bugfix round
         * 2026-09-21, Task 19): the type's own ceiling, lowered to what the
         * quotas it draws on still have left. One means "no choice" and the
         * page shows no number input at all.
         */
        public readonly int $maxQuantity,

        /**
         * The declarations this type demands, in the operator's order
         * (ADR-0066, spec §6.2) — one required checkbox each, the
         * `assertionText` verbatim in a real `<label>`.
         *
         * @var list<PublicEntryConditionData>
         */
        #[DataCollectionOf(PublicEntryConditionData::class)]
        public readonly array $entryConditions = [],

        /**
         * The type to offer instead when somebody will not tick one of those
         * boxes (D-REG-21): id and name, so the refusal can carry a "buy the
         * regular ticket instead" link rather than being a dead end. Null
         * where the operator named none.
         */
        public readonly ?string $alternativeRegistrationTypeId = null,

        public readonly ?string $alternativeRegistrationTypeName = null,

        /**
         * A row ticket with no completely empty fitting row left (#612,
         * ADR-0090, D-REG-28): the form says it is sold out instead of
         * offering a submission `SubmitRegistration` would refuse. Always
         * false for every other type. Recomputed per request like
         * `maxQuantity`.
         */
        public readonly bool $rowSoldOut = false,

        /**
         * The door phase (#823): in it `price` and `endPrice` above include
         * the fee; `pageProps()` keeps the cached entry only until it starts.
         */
        public readonly ?DoorPhaseData $door = null,
    ) {}

    public static function fromModel(RegistrationType $registrationType): self
    {
        $alternative = $registrationType->alternative_registration_type_id === null
            ? null
            : RegistrationType::withoutBrandScope()
                ->whereKey($registrationType->alternative_registration_type_id)
                ->first();

        $declaration = $registrationType->price_declaration;
        $endPrices = PublicOffers::endPricesWithDoorFeeFor([$registrationType]);

        return new self(
            registrationTypeId: $registrationType->id,
            eventId: $registrationType->event_id,
            name: $registrationType->name,
            settlement: $registrationType->settlement->value,
            confirmationGate: $registrationType->confirmation_gate->value,
            // The declared price is an intention, not a guarantee (ADR-0017):
            // the invoice's actual treatment is resolved by Commerce. In the
            // door phase (#823) it is what a booking costs now, fee included.
            price: $declaration === null ? null : new PriceDeclarationData(
                $registrationType->unitAmountNetAt($declaration->unitAmountNet),
                $declaration->taxClass,
                $declaration->display,
            ),
            // Through the same helper the landing page and `/shop` use, so
            // the three surfaces cannot print three different amounts for
            // one type — a batch of one. It resolves the calculator at call
            // time (`app()->bound()`), never holding it: this factory is
            // already the page's own read of the type (see
            // `maxQuantityFor()` below), and a constructor-injected
            // calculator would pin Commerce into every caller.
            endPrice: $endPrices['current'][0],
            termsDays: $registrationType->terms_days,
            maxQuantity: self::maxQuantityFor($registrationType),
            // Ordered by the pivot's `position` (the relation orders
            // itself); archived conditions are not filtered out here,
            // because a type still pointing at one still demands it — the
            // *editor*'s picker is what hides an archived condition.
            entryConditions: array_values($registrationType->entryConditions()
                ->withoutGlobalScope(BrandScope::class)
                ->get()
                ->map(fn (EntryCondition $condition): PublicEntryConditionData => PublicEntryConditionData::fromModel($condition))
                ->all()),
            alternativeRegistrationTypeId: $alternative?->getKey(),
            alternativeRegistrationTypeName: $alternative?->name,
            rowSoldOut: self::rowSoldOutFor($registrationType),
            door: DoorPhaseData::ofType($registrationType, $endPrices['doorFee'][0]),
        );
    }

    /**
     * The form's Inertia props: everything static from `fromModel()`, cached
     * per type in the event's scope; `maxQuantity` is recomputed on every
     * call because it follows the quotas.
     *
     * @return array<string, mixed>
     */
    public static function pageProps(RegistrationType $registrationType): array
    {
        /** @var array<string, mixed> $props */
        $props = app(BrandCache::class)->rememberIn(
            (string) $registrationType->brand_id,
            RegistrationFormCache::scopeFor((string) $registrationType->event_id),
            'form:'.$registrationType->getKey().':'.app()->getLocale(),
            fn (): array => self::fromModel($registrationType)->toArray(),
            // The entry holds a price: it must not outlive the door phase's
            // start (#823). Nothing else on it is time-bound.
            static fn (): int => PublicOffers::ttlFor([$registrationType]),
        );

        $props['maxQuantity'] = self::maxQuantityFor($registrationType);
        $props['rowSoldOut'] = self::rowSoldOutFor($registrationType);

        return $props;
    }

    /**
     * Whether a row ticket has no row to sell (#612): Resources counts the
     * completely empty fitting rows through Platform's `Seating\RowSeating`
     * (none without Resources). A best-effort read — the submission's own
     * hold decides (R6).
     */
    private static function rowSoldOutFor(RegistrationType $registrationType): bool
    {
        $grant = $registrationType->rowGrant();

        if ($grant === null) {
            return false;
        }

        return app(RowSeating::class)->fittingRows(
            (string) $registrationType->brand_id,
            (string) $registrationType->event_id,
            $grant->resourceTypeIds ?? [],
            (int) $grant->rowSeatsMin,
            (int) $grant->rowSeatsMax,
        ) === 0;
    }

    /**
     * `min(type cap, remaining quota)`, never below one.
     *
     * A quantity larger than what remains would only be refused by
     * `SubmitRegistration` a moment later, so the control never offers it.
     * The remaining capacity is the *smallest* of the type's quotas: they
     * are consumed all-or-nothing (D-REG-12), so the tightest one is the
     * ceiling. A type drawing on no quota is bounded by its own cap alone.
     *
     * Read through an explicit query rather than the relation property:
     * `Model::shouldBeStrict()` forbids lazy-loading an unloaded relation,
     * and the type may arrive here straight from route-model binding. The
     * floor of one keeps the form renderable while the sale is sold out —
     * the submission then queues on the waitlist, which is
     * `SubmitRegistration`'s answer, not this page's.
     */
    private static function maxQuantityFor(RegistrationType $registrationType): int
    {
        $cap = $registrationType->maxQuantityPerRegistration();

        if ($cap === 1) {
            return 1;
        }

        $remaining = $registrationType->quotas()
            ->withoutGlobalScope(BrandScope::class)
            ->get()
            ->map(fn (Quota $quota): int => $quota->remaining())
            ->min();

        return $remaining === null ? $cap : max(1, min($cap, $remaining));
    }
}
