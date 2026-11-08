<?php

declare(strict_types=1);

use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Konventix\Admission\Actions\IssueAdmissionClaimLink;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Tokens\ClaimLinkUrl;
use Konventix\Commerce\Actions\OpenCart;
use Konventix\Commerce\Models\CartLine;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\OrderLine;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\SettlementAccount;
use Konventix\Compliance\Models\Policy;
use Konventix\Compliance\Models\PolicyVersion;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Notices\NoticeLinks;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Models\StaticPage;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;
use Pest\Browser\Api\AwaitableWebpage;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
| The list `walkExtraPages()` returns (#755); see there for what each key means.
*/

/** The brand's own host, which is what a visitor types. */
$hostOf = fn (Brand $brand): string => (string) $brand->domains()->value('host');

/** Establishes the brand a factory stamps its rows with. */
$inBrand = function (Brand $brand): void {
    app(BrandContext::class)->set($brand);
};

/**
 * Stripe and a bank transfer: two ways to pay, so step one of the checkout
 * has a choice to show instead of handing the payer straight on.
 */
$twoWaysToPay = function (Brand $brand) use ($inBrand): void {
    $inBrand($brand);

    // Once per test: a walk prepares several pages that need them.
    if (app()->bound('walk.ways-to-pay')) {
        return;
    }

    app()->instance('walk.ways-to-pay', true);

    config()->set('services.stripe.secret', 'sk_test_walk');
    config()->set('services.stripe.webhook_secret', 'whsec_walk');

    SettlementAccount::factory()->bankTransfer()->create(['connected_at' => now()->subMinutes(2)]);
    SettlementAccount::factory()->provider(SettlementAccount::PROVIDER_STRIPE)->create(['connected_at' => now()->subMinute()]);
};

/**
 * A member who is checked in to the running event, which is what opens the
 * live screens (the hub's access projection, as the door's admission leaves it).
 */
$admitMember = function (Brand $brand) use ($inBrand): User {
    $inBrand($brand);
    $member = walkMember($brand);
    $admission = Admission::withoutBrandScope()->where('holder_user_id', $member->getKey())->firstOrFail();

    event(hubAdmitted($brand->getKey(), $member->getKey(), (string) $admission->event_id, admissionId: (string) $admission->getKey()));

    return $member;
};

return [
    // ---- Signed out -------------------------------------------------------
    [
        'name' => 'sign in', 'group' => 'public', 'component' => 'auth/Login',
        'prepare' => fn (TestCase $test, Brand $brand): array => ['host' => $hostOf($brand), 'path' => '/login', 'actor' => null],
    ],
    [
        'name' => 'register', 'group' => 'public', 'component' => 'auth/Register',
        'prepare' => fn (TestCase $test, Brand $brand): array => ['host' => $hostOf($brand), 'path' => '/register', 'actor' => null],
    ],
    [
        'name' => 'forgot password', 'group' => 'public', 'component' => 'auth/ForgotPassword',
        'prepare' => fn (TestCase $test, Brand $brand): array => ['host' => $hostOf($brand), 'path' => '/forgot-password', 'actor' => null],
    ],
    [
        'name' => 'reset password', 'group' => 'public', 'component' => 'auth/ResetPassword',
        'prepare' => fn (TestCase $test, Brand $brand): array => [
            'host' => $hostOf($brand), 'path' => '/reset-password/walk-token?email=ada@example.test', 'actor' => null,
        ],
    ],
    [
        // The second factor of a real sign-in: the account has one, so the
        // form that took the password hands on to the challenge.
        'name' => 'second factor', 'group' => 'public', 'component' => 'auth/TwoFactorChallenge',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf): array {
            User::factory()->withTwoFactor()->create(['email' => 'two-factor@example.test']);

            return [
                'host' => $hostOf($brand), 'path' => '/login', 'actor' => null,
                'drive' => function (AwaitableWebpage $page): void {
                    $page->fill('email', 'two-factor@example.test')->fill('password', 'password');
                    browserPress($page, 'Log in');
                    $page->assertPathIs('/two-factor-challenge');
                },
            ];
        },
    ],
    [
        // The link from a support receipt, opened after it expired (or
        // altered): no signature, so the page that offers a new one.
        'name' => 'support link expired', 'group' => 'public', 'component' => 'support/requests/LinkExpired',
        'prepare' => fn (TestCase $test, Brand $brand): array => [
            'host' => $hostOf($brand), 'path' => '/support/requests/'.Str::ulid(), 'actor' => null,
        ],
    ],

    // ---- An account that has to do something first ------------------------
    [
        'name' => 'verify email', 'group' => 'account', 'component' => 'auth/VerifyEmail',
        'prepare' => fn (TestCase $test, Brand $brand): array => [
            'host' => $hostOf($brand), 'path' => '/email/verify', 'actor' => User::factory()->unverified()->create(),
        ],
    ],
    [
        'name' => 'set email', 'group' => 'account', 'component' => 'auth/SetEmail',
        'prepare' => fn (TestCase $test, Brand $brand): array => [
            'host' => $hostOf($brand), 'path' => '/email/verify', 'actor' => User::factory()->undeliverable()->create(),
        ],
    ],

    // ---- Paying -----------------------------------------------------------
    [
        // Step one for a registration's order, two ways to pay on offer.
        'name' => 'pay a registration, step one', 'group' => 'account', 'component' => 'pay/Show',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $twoWaysToPay): array {
            $twoWaysToPay($brand);

            $payer = User::factory()->create();
            $order = Order::factory()->forPayer($payer->getKey())->create();
            OrderLine::factory()->forOrder($order)->create(['label' => 'Weekend ticket']);

            return ['host' => $hostOf($brand), 'path' => '/pay/registration/'.$order->settles_id, 'actor' => $payer];
        },
    ],
    [
        // Step one of the way back to a cart order, whose hold has run out:
        // the page that says why it cannot be paid.
        'name' => 'pay an order, step one', 'group' => 'account', 'component' => 'pay/Order',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf): array {
            $payer = User::factory()->create();
            $order = Order::factory()->forPayer($payer->getKey())->create(['settles_type' => 'cart']);
            OrderLine::factory()->forOrder($order)->create(['label' => 'Con Shirt']);

            return ['host' => $hostOf($brand), 'path' => '/pay/order/'.$order->getKey(), 'actor' => $payer];
        },
    ],

    [
        // Step two of the same payment: what the payer agrees to, reached by
        // choosing a way to pay on step one.
        'name' => 'pay a registration, step two', 'group' => 'account', 'component' => 'pay/Confirm',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $twoWaysToPay): array {
            $twoWaysToPay($brand);

            $payer = User::factory()->create();
            $order = Order::factory()->forPayer($payer->getKey())->create();
            OrderLine::factory()->forOrder($order)->create(['label' => 'Weekend ticket']);

            return [
                'host' => $hostOf($brand), 'path' => '/pay/registration/'.$order->settles_id, 'actor' => $payer,
                'drive' => function (AwaitableWebpage $page) use ($order): void {
                    browserPress($page, 'Continue');
                    $page->assertPathIs('/pay/registration/'.$order->settles_id.'/confirm');
                },
            ];
        },
    ],
    [
        // The cart, and the confirmation step it goes on to.
        'name' => 'cart, step two', 'group' => 'account', 'component' => 'cart/Confirm',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $twoWaysToPay): array {
            $twoWaysToPay($brand);

            $payer = User::factory()->create();
            $cart = app(OpenCart::class)->handle($brand->getKey(), $payer->getKey());
            CartLine::factory()->forCart($cart)->registration()->create(['label' => 'Weekend ticket', 'quantity' => 1]);

            return [
                'host' => $hostOf($brand), 'path' => '/cart', 'actor' => $payer,
                'drive' => function (AwaitableWebpage $page): void {
                    browserPress($page, 'Continue');
                    $page->assertPathIs('/cart/confirm');
                },
            ];
        },
    ],
    [
        // An Inertia visit that ends in a 404 is answered with this page
        // rather than a modal: the shop's product goes away while its card is
        // still on screen, and the click finds nothing.
        'name' => 'error page', 'group' => 'public', 'component' => 'errors/Error',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $inBrand): array {
            $inBrand($brand);
            $product = Product::query()->published()->orderBy('id')->firstOrFail();

            return [
                'host' => $hostOf($brand), 'path' => '/shop', 'actor' => User::factory()->create(),
                'drive' => function (AwaitableWebpage $page) use ($product, $brand, $inBrand): void {
                    $page->assertSee($product->name);
                    // The requests the page made have reset the brand.
                    $inBrand($brand);
                    $product->delete();
                    $page->click($product->name);
                    $page->assertSee('Not Found');
                },
            ];
        },
    ],

    [
        // A row ticket's "Change row" page, which stands where a single
        // seat's picker would.
        'name' => 'change row', 'group' => 'account', 'component' => 'seating/RowSwitch',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf): array {
            Feature::for($brand)->activate(app(ModuleGate::class)->featureName('resources'));

            $buyer = User::factory()->create();
            $scene = seatingRowTicket($brand, seats: 4, people: 2, min: 4, max: 6, buyerId: (string) $buyer->getKey());
            seatingRowOfPlaces($scene['plan'], $scene['type'], 5, 'Reihe 2', prefix: 'B');

            return ['host' => $hostOf($brand), 'path' => "/my/registrations/{$scene['registrationId']}/seat", 'actor' => $buyer];
        },
    ],

    // ---- Special screens --------------------------------------------------
    [
        // A brand that has not written a home page greets with the plain
        // welcome screen.
        'name' => 'welcome', 'group' => 'public', 'component' => 'Welcome',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $inBrand): array {
            $inBrand($brand);
            StaticPage::query()->where('slug', 'home')->delete();

            return ['host' => $hostOf($brand), 'path' => '/', 'actor' => null];
        },
    ],
    [
        // The signed link in a notice mail, on the console's host.
        'name' => 'acknowledge a notice', 'group' => 'public', 'component' => 'notices/Acknowledge',
        'prepare' => function (TestCase $test, Brand $brand): array {
            $notice = Notice::query()->create([
                'notice_type' => 'walk.incident', 'operator_id' => $brand->operator_id, 'brand_id' => $brand->getKey(),
                'subject_type' => 'walk.thing', 'subject_id' => (string) Str::ulid(), 'dedupe_key' => 'walk',
                'delivery_mode' => 'chain', 'stage_reached' => 1, 'payload' => [],
            ]);
            $path = URL::temporarySignedRoute(
                NoticeLinks::ACKNOWLEDGE_ROUTE,
                now()->addDay(),
                ['notice' => (string) $notice->getKey(), 'user' => (string) Str::ulid()],
                absolute: false,
            );

            return ['host' => 'admin.localhost', 'path' => $path, 'actor' => null];
        },
    ],
    [
        // The link a holder-less ticket is handed on with.
        'name' => 'claim a ticket', 'group' => 'account', 'component' => 'admission/claim/Show',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $inBrand): array {
            $inBrand($brand);

            $admission = Admission::factory()->create([
                'event_id' => Event::withoutBrandScope()->where('brand_id', $brand->getKey())->value('id'),
                'holder_user_id' => null,
                'state' => AdmissionState::Issued,
            ]);

            // Signed for the address the browser will use: the signature covers
            // the host and port, which the plugin's server picks at random.
            URL::forceRootUrl(rtrim(browserUrl('/', $hostOf($brand)), '/'));
            $url = app(ClaimLinkUrl::class)->urlFor(app(IssueAdmissionClaimLink::class)->handle($admission));
            URL::forceRootUrl(null);

            return [
                'host' => $hostOf($brand),
                'path' => parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY),
                // Signing in is part of claiming: the page is for an account.
                'actor' => User::factory()->create(),
            ];
        },
    ],
    [
        'name' => 'live hub', 'group' => 'account', 'component' => 'platform/live/Hub',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $admitMember): array {
            return ['host' => $hostOf($brand), 'path' => '/live', 'actor' => $admitMember($brand)];
        },
    ],
    [
        'name' => 'shoutbox', 'group' => 'account', 'component' => 'community/live/Room',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $admitMember): array {
            return ['host' => $hostOf($brand), 'path' => '/live/shoutbox', 'actor' => $admitMember($brand)];
        },
    ],

    // ---- Console refusals -------------------------------------------------
    [
        // Signed in to the console, but holding nothing that opens this screen.
        'name' => 'console without the capability', 'group' => 'console', 'component' => 'admin/Forbidden',
        'prepare' => function (): array {
            $operator = Operator::query()->firstOrFail();
            $registrar = app(PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($operator->getKey());
            $role = Role::query()->create(['name' => 'Console only', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
            $role->givePermissionTo(Permission::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']));
            $user = User::factory()->create();
            $user->assignRole($role);
            $registrar->setPermissionsTeamId(null);
            $registrar->forgetCachedPermissions();

            return ['host' => 'admin.localhost', 'path' => '/admin/roles', 'actor' => $user];
        },
    ],
    [
        // The seating plan's entry point: the events that have a published plan.
        'name' => 'seating plans', 'group' => 'console', 'component' => 'admin/seating/PlanEvents',
        'prepare' => fn (): array => [
            'host' => 'admin.localhost', 'path' => '/admin/seating/plan',
            'actor' => User::query()->firstWhere('email', 'admin@konventix.test'),
        ],
    ],
    [
        // A module switched off for every brand in scope.
        'name' => 'console module switched off', 'group' => 'console', 'component' => 'admin/ModuleInactive',
        'prepare' => function (): array {
            $operator = Operator::query()->firstOrFail();

            foreach (Brand::query()->get() as $brand) {
                Feature::for($brand)->deactivate(app(ModuleGate::class)->featureName('faq'));
            }

            return [
                'host' => 'admin.localhost', 'path' => '/admin/faq',
                'actor' => User::query()->firstWhere('email', 'admin@konventix.test'),
            ];
        },
    ],
    [
        'name' => 'a message', 'group' => 'console', 'component' => 'admin/messages/Show',
        'prepare' => function (TestCase $test, Brand $brand): array {
            $record = MessageRecord::factory()->sent()->make(['recipient_email' => 'walk@example.test']);
            $record->brand_id = $brand->getKey();
            $record->save();

            return [
                'host' => 'admin.localhost', 'path' => '/admin/messages/'.$record->getKey(),
                'actor' => User::query()->firstWhere('email', 'admin@konventix.test'),
            ];
        },
    ],

    // ---- The consent screen: last, it redirects every page after it -------
    [
        'name' => 'consent required', 'group' => 'account', 'component' => 'policies/Required',
        'prepare' => function (TestCase $test, Brand $brand) use ($hostOf, $inBrand): array {
            $inBrand($brand);
            $policy = Policy::factory()->create(['slug' => 'walk-terms', 'name' => 'Terms of the walk']);
            PolicyVersion::factory()->for($policy)->published()->create(['requires_consent' => true]);

            return ['host' => $hostOf($brand), 'path' => '/policies-required', 'actor' => User::factory()->create()];
        },
    ],
];
