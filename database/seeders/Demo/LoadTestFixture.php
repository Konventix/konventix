<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use Konventix\Commerce\Actions\ConnectSettlementAccount;
use Konventix\Commerce\Actions\SaveProduct;
use Konventix\Commerce\Data\SaveProductData;
use Konventix\Commerce\Enums\CartLineKind;
use Konventix\Commerce\Enums\CartStatus;
use Konventix\Commerce\Enums\PriceDisplay as CommercePriceDisplay;
use Konventix\Commerce\Enums\TaxClass as CommerceTaxClass;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductVariant;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Commerce\Models\WaitingRoomSettings;
use Konventix\Commerce\WaitingRoom\WaitingRoomStore;
use Konventix\Compliance\Actions\GrantConsent;
use Konventix\Compliance\Support\OutstandingConsents;
use Konventix\Event\Actions\CreateEvent;
use Konventix\Event\Actions\PublishEvent;
use Konventix\Event\Data\EventData;
use Konventix\Event\Enums\EventVisibility;
use Konventix\Event\Enums\ReentryPolicy;
use Konventix\Event\Models\Event;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Enums\ProfileVisibility;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Actions\UpdateBrandFeatures;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Data\BrandData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Registration\Actions\CreateQuota;
use Konventix\Registration\Actions\CreateRegistrationType;
use Konventix\Registration\Data\GrantData;
use Konventix\Registration\Data\PriceDeclarationData;
use Konventix\Registration\Data\QuotaData;
use Konventix\Registration\Data\RegistrationTypeData;
use Konventix\Registration\Enums\ConfirmationGate;
use Konventix\Registration\Enums\GrantKind;
use Konventix\Registration\Enums\PriceDisplay;
use Konventix\Registration\Enums\RegistrationApproval;
use Konventix\Registration\Enums\RegistrationSettlement;
use Konventix\Registration\Enums\RegistrationStatus;
use Konventix\Registration\Enums\RegistrationVisibility;
use Konventix\Registration\Enums\TaxClass;
use Konventix\Registration\Models\Quota;
use Konventix\Registration\Models\RegistrationType;
use Spatie\Permission\PermissionRegistrar;

/**
 * The fixture behind the 0.24.0 load test on dev (Task 13, spec §8,
 * `tests/Load/README.md`): a brand of its own with one event, one
 * capacity-capped instant-settlement ticket, one stock-capped shop item, a
 * bank-transfer account and N sign-in-ready users — plus the reset that
 * puts all of it back between tiers and the report that says whether a
 * tier sold more than there was.
 *
 * Unlike `DemoRushSeeder` (the local rush, ADR-0047 point 6) this runs
 * inside the production image, where Faker and the factories are not
 * installed (`composer install --no-dev`), so every row is written through
 * the owning module's Action — dispatched as a system actor where the
 * Action authorizes — or, for users, through the model with one password
 * hash computed once: hashing ten thousand times would take the better part
 * of an hour and buy nothing.
 *
 * What it may touch is fenced twice. The brand's slug must start with
 * `loadtest` ({@see assertLoadTestBrand()}), so a typo cannot reset a real
 * brand; and inside that brand the reset only deletes rows that belong to
 * a load-test user (`loadtest+N@example.test`) and only zeroes the counters
 * of the fixture's own quota and variant. The command refuses to run in
 * production at all (`LoadTestCommand`).
 *
 * Why a brand of its own and not the dev brand: the waiting room is a
 * per-brand switch (ADR-0047 point 5), so turning it on for the test would
 * queue everybody working on the dev brand at the same time; a fresh brand
 * also has no brand-owned contract texts, so the run measures the rush, not
 * consent screens. Operator-wide texts still apply and are agreed to for
 * the load-test users in `prepare()`.
 */
final class LoadTestFixture
{
    public const string EMAIL_PATTERN = 'loadtest+%@example.test';

    public const string EVENT_SLUG = 'loadtest-rush';

    public const string TYPE_NAME = 'Load test ticket';

    public const string QUOTA_NAME = 'Load test capacity';

    public const string PRODUCT_SLUG = 'loadtest-shirt';

    public const string ACCOUNT_LABEL = 'Load test bank transfer';

    /** DE89 3704 0044 0532 0130 00 — the IBAN every German bank's documentation uses as its example. */
    public const string TEST_IBAN = 'DE89370400440532013000';

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly BrandContext $brandContext,
        private readonly CreateBrand $createBrand,
        private readonly UpdateBrandFeatures $updateFeatures,
        private readonly CreateEvent $createEvent,
        private readonly PublishEvent $publishEvent,
        private readonly OutstandingConsents $outstandingConsents,
        private readonly GrantConsent $grantConsent,
        private readonly WaitingRoomStore $waitingRoom,
    ) {}

    public static function email(int $number): string
    {
        return "loadtest+{$number}@example.test";
    }

    public static function isLoadTestSlug(string $slug): bool
    {
        return preg_match('/^loadtest(-[a-z0-9]+)*$/', $slug) === 1;
    }

    /**
     * Finds the brand by slug, or creates it on `$host` under the instance's
     * only operator. Refuses a slug that is not a load-test slug.
     */
    public function brand(string $slug, ?string $host): Brand
    {
        $this->assertLoadTestSlug($slug);

        $brand = Brand::query()->where('slug', $slug)->first();

        if ($brand !== null) {
            return $brand;
        }

        if ($host === null || $host === '') {
            throw new InvalidArgumentException("Brand {$slug} does not exist yet; pass --domain to create it.");
        }

        $operators = Operator::query()->get();

        if ($operators->count() !== 1) {
            throw new InvalidArgumentException('Expected exactly one operator to create the load-test brand under, found '.$operators->count().'.');
        }

        return $this->createBrand->handle($operators->sole(), new BrandData(name: 'Load test', slug: $slug, hosts: [$host]));
    }

    /**
     * Creates whatever of the fixture is missing and tops users up to
     * `$users`; never deletes anything. Capacities are set by `reset()`,
     * which a first run should be followed by anyway.
     *
     * @return array{brandId: string, host: string|null, eventId: string, eventSlug: string, typeId: string, quotaId: string, productSlug: string, variantId: string, accountId: string, usersCreated: int, consentsGranted: int}
     */
    public function prepare(Brand $brand, int $users, string $password, int $admitPerInterval, ?callable $progress = null): array
    {
        $this->assertLoadTestBrand($brand);

        return $this->inBrand($brand, function () use ($brand, $users, $password, $admitPerInterval, $progress): array {
            $this->updateFeatures->handle($brand, ['commerce:waiting-room' => true]);

            $settings = WaitingRoomSettings::forBrand($brand->getKey());
            $settings->admit_per_interval = $admitPerInterval;
            $settings->admission_ttl_minutes = 30;
            $settings->save();

            $event = $this->event($brand);
            $quota = $this->quota($brand);
            $type = $this->registrationType($brand, $event, $quota);
            $variant = $this->variant($brand, $event);
            $account = $this->account($brand);
            [$created, $consents] = $this->users($brand, $users, $password, $progress);

            return [
                'brandId' => (string) $brand->getKey(),
                'host' => $this->primaryHost($brand),
                'eventId' => (string) $event->getKey(),
                'eventSlug' => $event->slug,
                'typeId' => (string) $type->getKey(),
                'quotaId' => (string) $quota->getKey(),
                'productSlug' => self::PRODUCT_SLUG,
                'variantId' => (string) $variant->getKey(),
                'accountId' => (string) $account->getKey(),
                'usersCreated' => $created,
                'consentsGranted' => $consents,
            ];
        });
    }

    /**
     * Puts the fixture back to "nobody has bought anything": deletes the
     * load-test users' orders (with their invoices, payments and reversals),
     * carts, registrations and waitlist entries in this brand, sets the
     * quota and the variant to the given capacity with nothing consumed,
     * and forgets the brand's whole waiting room (queue, tickets and both
     * cap counters). One transaction for the database, so a failed reset
     * leaves the previous state rather than half of it.
     *
     * @return array{orders: int, invoices: int, payments: int, carts: int, registrations: int, waitlist: int, waitingRoomKeys: int}
     */
    public function reset(Brand $brand, int $quotaCapacity, int $stockCapacity): array
    {
        $this->assertLoadTestBrand($brand);

        return $this->inBrand($brand, function () use ($brand, $quotaCapacity, $stockCapacity): array {
            $brandId = (string) $brand->getKey();
            $quota = $this->existingQuota($brand);
            $variant = $this->existingVariant($brand);

            $counts = DB::transaction(function () use ($brandId, $quota, $variant, $quotaCapacity, $stockCapacity): array {
                $userIds = User::query()->where('email', 'like', self::EMAIL_PATTERN)->select('id');

                $orderIds = DB::table('orders')->where('brand_id', $brandId)->whereIn('payer_user_id', $userIds)->pluck('id')->all();
                $counts = ['orders' => count($orderIds), 'invoices' => 0, 'payments' => 0];

                foreach (array_chunk($orderIds, 1000) as $chunk) {
                    $counts['invoices'] += DB::table('invoices')->whereIn('order_id', $chunk)->delete();
                    DB::table('payment_reversals')->whereIn('order_id', $chunk)->delete();
                    $counts['payments'] += DB::table('payments')->whereIn('order_id', $chunk)->delete();
                    DB::table('orders')->whereIn('id', $chunk)->delete();
                }

                $counts['carts'] = DB::table('carts')->where('brand_id', $brandId)->whereIn('payer_user_id', $userIds)->delete();
                $counts['registrations'] = DB::table('registrations')->where('brand_id', $brandId)->whereIn('registrant_user_id', $userIds)->delete();
                $counts['waitlist'] = DB::table('waitlist_entries')->where('brand_id', $brandId)->whereIn('registrant_user_id', $userIds)->delete();

                if ($quota !== null) {
                    DB::table('quotas')->where('id', $quota->getKey())->update(['capacity' => $quotaCapacity, 'consumed' => 0, 'updated_at' => now()]);
                }

                if ($variant !== null) {
                    DB::table('product_variants')->where('id', $variant->getKey())->update(['stock_capacity' => $stockCapacity, 'stock_consumed' => 0, 'updated_at' => now()]);
                }

                return $counts;
            });

            return [...$counts, 'waitingRoomKeys' => $this->waitingRoom->forgetBrand($brandId)];
        });
    }

    /**
     * Sold against what there was, read two ways each: the counter the
     * Actions move under lock, and the rows that hold the units. A tier
     * oversold when either reading exceeds the capacity; the two readings
     * disagreeing is drift — a counter that moved without a row, or the
     * other way round — and is reported but not by itself an oversell.
     *
     * @return array{quota: array{capacity: int, consumed: int, held: int, waitlisted: int, oversold: bool, drift: bool}, stock: array{capacity: int, consumed: int, held: int, oversold: bool, drift: bool}, orders: array<string, int>, payments: array<string, int>, oversold: bool}
     */
    public function report(Brand $brand): array
    {
        $this->assertLoadTestBrand($brand);

        return $this->inBrand($brand, function () use ($brand): array {
            $brandId = (string) $brand->getKey();
            $quota = $this->existingQuota($brand);
            $type = $this->existingType($brand);
            $variant = $this->existingVariant($brand);
            $userIds = User::query()->where('email', 'like', self::EMAIL_PATTERN)->select('id');

            $registrationsHeld = $type === null ? 0 : (int) DB::table('registrations')
                ->where('registration_type_id', $type->getKey())
                ->whereNotIn('status', [RegistrationStatus::Cancelled->value, RegistrationStatus::Rejected->value])
                ->sum('quantity');

            $waitlisted = $type === null ? 0 : DB::table('waitlist_entries')
                ->where('registration_type_id', $type->getKey())
                ->count();

            $stockHeld = $variant === null ? 0 : (int) DB::table('cart_lines')
                ->join('carts', 'carts.id', '=', 'cart_lines.cart_id')
                ->where('cart_lines.kind', CartLineKind::Product->value)
                ->where('cart_lines.ref_id', $variant->getKey())
                ->whereNull('cart_lines.removed_at')
                ->whereIn('carts.status', [CartStatus::Open->value, CartStatus::CheckedOut->value])
                ->sum('cart_lines.quantity');

            $quotaCapacity = $quota->capacity ?? 0;
            $quotaConsumed = $quota->consumed ?? 0;
            $stockCapacity = $variant->stock_capacity ?? 0;
            $stockConsumed = $variant->stock_consumed ?? 0;

            $quotaReport = [
                'capacity' => $quotaCapacity,
                'consumed' => $quotaConsumed,
                'held' => $registrationsHeld,
                'waitlisted' => $waitlisted,
                'oversold' => $quotaConsumed > $quotaCapacity || $registrationsHeld > $quotaCapacity,
                'drift' => $quotaConsumed !== $registrationsHeld,
            ];

            $stockReport = [
                'capacity' => $stockCapacity,
                'consumed' => $stockConsumed,
                'held' => $stockHeld,
                'oversold' => $stockConsumed > $stockCapacity || $stockHeld > $stockCapacity,
                'drift' => $stockConsumed !== $stockHeld,
            ];

            /** @var array<string, int> $orders */
            $orders = DB::table('orders')
                ->where('brand_id', $brandId)
                ->whereIn('payer_user_id', $userIds)
                ->groupBy('status')
                ->selectRaw('status, count(*) as total')
                ->pluck('total', 'status')
                ->map(static fn (mixed $total): int => (int) $total)
                ->all();

            /** @var array<string, int> $payments */
            $payments = DB::table('payments')
                ->where('brand_id', $brandId)
                ->groupBy('provider')
                ->selectRaw('provider, count(*) as total')
                ->pluck('total', 'provider')
                ->map(static fn (mixed $total): int => (int) $total)
                ->all();

            return [
                'quota' => $quotaReport,
                'stock' => $stockReport,
                'orders' => $orders,
                'payments' => $payments,
                'oversold' => $quotaReport['oversold'] || $stockReport['oversold'],
            ];
        });
    }

    public function assertLoadTestBrand(Brand $brand): void
    {
        $this->assertLoadTestSlug($brand->slug);
    }

    private function assertLoadTestSlug(string $slug): void
    {
        if (! self::isLoadTestSlug($slug)) {
            throw new InvalidArgumentException("Refusing to touch brand {$slug}: the load test only works on brands whose slug starts with \"loadtest\".");
        }
    }

    /**
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    private function inBrand(Brand $brand, callable $callback): mixed
    {
        $registrar = app(PermissionRegistrar::class);
        $previousTeam = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($brand->getKey());

        try {
            return $this->brandContext->withBrand($brand, $callback);
        } finally {
            $registrar->setPermissionsTeamId($previousTeam);
        }
    }

    private function system(): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system('load-test:fixture'));
    }

    private function primaryHost(Brand $brand): ?string
    {
        $host = $brand->domains()->orderByDesc('is_primary')->value('host');

        return is_string($host) ? $host : null;
    }

    /**
     * Published and a month out, so the sales window is open and nothing
     * about the event's own lifecycle closes the door during a run.
     */
    private function event(Brand $brand): Event
    {
        $existing = Event::query()->where('slug', self::EVENT_SLUG)->first();

        if ($existing !== null) {
            return $existing;
        }

        $startsAt = Carbon::now()->addDays(30)->startOfDay()->setTime(16, 0);

        $event = $this->createEvent->handle((string) $brand->getKey(), new EventData(
            name: 'Load test rush',
            slug: self::EVENT_SLUG,
            description: 'The event the 0.24.0 load test buys tickets for.',
            startsAt: $startsAt->toDateTimeString(),
            endsAt: $startsAt->copy()->addDays(2)->toDateTimeString(),
            timezone: 'Europe/Berlin',
            visibility: EventVisibility::Public,
            reentryPolicy: ReentryPolicy::Unlimited,
        ));

        // Refreshed first: the lifecycle state is the column's default, which
        // the freshly saved model does not carry until it is read back.
        return $this->publishEvent->handle($event->refresh());
    }

    private function existingQuota(Brand $brand): ?Quota
    {
        return Quota::query()->where('name', self::QUOTA_NAME)->first();
    }

    private function existingType(Brand $brand): ?RegistrationType
    {
        return RegistrationType::query()->where('name', self::TYPE_NAME)->first();
    }

    private function existingVariant(Brand $brand): ?ProductVariant
    {
        $product = Product::query()->where('slug', self::PRODUCT_SLUG)->first();

        return $product?->variants()->orderBy('position')->first();
    }

    /**
     * Created at a capacity of one: `reset()` sets the real number, so a
     * capacity is never decided in two places.
     */
    private function quota(Brand $brand): Quota
    {
        return $this->existingQuota($brand)
            ?? $this->system()->dispatch(CreateQuota::class, (string) $brand->getKey(), new QuotaData(name: self::QUOTA_NAME, capacity: 1));
    }

    /**
     * Instant settlement, confirmed on payment — the shape of the real rush
     * ticket (`DemoRushSeeder`): submitting the form consumes the quota and
     * lands the ticket in the cart (ADR-0080), and the bank-transfer
     * checkout leaves it awaiting payment.
     */
    private function registrationType(Brand $brand, Event $event, Quota $quota): RegistrationType
    {
        return $this->existingType($brand)
            ?? $this->system()->dispatch(CreateRegistrationType::class, (string) $brand->getKey(), new RegistrationTypeData(
                eventId: (string) $event->getKey(),
                name: self::TYPE_NAME,
                visibility: RegistrationVisibility::Public,
                approval: RegistrationApproval::None,
                settlement: RegistrationSettlement::Instant,
                confirmationGate: ConfirmationGate::OnPayment,
                termsDays: 14,
                maxQuantityPerRegistration: 1,
                grants: [new GrantData(kind: GrantKind::Admission, role: 'visitor', quantity: 1)],
                priceDeclaration: new PriceDeclarationData(unitAmountNet: '25.00', taxClass: TaxClass::Standard, display: PriceDisplay::Gross),
                quotaIds: [(string) $quota->getKey()],
            ));
    }

    /**
     * One implicit variant, created at a stock of one for the same reason
     * as the quota.
     */
    private function variant(Brand $brand, Event $event): ProductVariant
    {
        $existing = $this->existingVariant($brand);

        if ($existing !== null) {
            return $existing;
        }

        /** @var Product $product */
        $product = $this->system()->dispatch(SaveProduct::class, $brand, null, new SaveProductData(
            name: 'Load test shirt',
            slug: self::PRODUCT_SLUG,
            description: 'The shirt the load test buys.',
            eventId: (string) $event->getKey(),
            imageMediaId: null,
            taxClass: CommerceTaxClass::Standard,
            unitAmountNet: '15.00',
            priceDisplay: CommercePriceDisplay::Gross,
            published: true,
            stockCapacity: 1,
            variants: [],
        ));

        /** @var ProductVariant */
        return $product->variants()->orderBy('position')->firstOrFail();
    }

    /**
     * Bank transfer (ADR-0071): the payer is shown the brand's account and a
     * person would book the money later, so starting the checkout writes the
     * order, a pending payment and the instructions mail — and calls no PSP.
     */
    private function account(Brand $brand): SettlementAccount
    {
        $existing = SettlementAccount::liveAccountsFor((string) $brand->getKey())
            ->firstWhere('provider', SettlementAccount::PROVIDER_BANK_TRANSFER);

        if ($existing !== null) {
            return $existing;
        }

        return $this->system()->dispatch(
            ConnectSettlementAccount::class,
            (string) $brand->getKey(),
            SettlementAccount::PROVIDER_BANK_TRANSFER,
            label: self::ACCOUNT_LABEL,
            details: [
                'account_holder' => 'Konventix load test',
                'iban' => self::TEST_IBAN,
                'bic' => null,
                'bank_name' => 'Load test bank',
                'payment_window_days' => 14,
            ],
        );
    }

    /**
     * Users `loadtest+1` … `loadtest+N`, created where missing with the one
     * shared password, each a member of the brand, announced the way a
     * sign-up is (`UserRegistered`, which the modules' read models project),
     * and agreed to whatever unbound text the brand inherits — the same
     * `OutstandingConsents` question the `require-consent` gate asks. Bound
     * contract texts are the act's own and are accepted on the forms
     * (ADR-0066), as a buyer would.
     *
     * @return array{0: int, 1: int} users created, consents granted
     */
    private function users(Brand $brand, int $count, string $password, ?callable $progress): array
    {
        $hash = Hash::make($password);
        $created = 0;
        $consents = 0;

        $existing = User::query()
            ->where('email', 'like', self::EMAIL_PATTERN)
            ->pluck('id', 'email')
            ->all();

        for ($number = 1; $number <= $count; $number++) {
            $email = self::email($number);
            $userId = $existing[$email] ?? null;

            if ($userId === null) {
                $user = new User;
                $user->forceFill([
                    'name' => "Load Test {$number}",
                    'email' => $email,
                    'email_verified_at' => now(),
                    'password' => $hash,
                    'username' => "loadtest-{$number}",
                    'profile_visibility' => ProfileVisibility::Internal,
                    'listed_in_attendees' => false,
                    'state' => AccountState::Active,
                ])->save();

                $userId = (string) $user->getKey();
                $created++;

                event(new UserRegistered(
                    userId: $userId,
                    brandId: (string) $brand->getKey(),
                    email: $email,
                    displayName: $user->name,
                    username: $user->username,
                    locale: null,
                    registeredAt: now()->toIso8601String(),
                ));
            }

            BrandMembership::query()->firstOrCreate(['user_id' => $userId], ['first_seen_at' => now()]);

            foreach ($this->outstandingConsents->forSubject((string) $userId) as $version) {
                ($this->grantConsent)((string) $userId, $version, 'registration_form');
                $consents++;
            }

            if ($progress !== null) {
                $progress();
            }
        }

        return [$created, $consents];
    }
}
