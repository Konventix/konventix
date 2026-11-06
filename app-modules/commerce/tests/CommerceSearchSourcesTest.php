<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Commerce\Data\BillingPartyData;
use Konventix\Commerce\Enums\OrderStatus;
use Konventix\Commerce\Models\Coupon;
use Konventix\Commerce\Models\CouponCode;
use Konventix\Commerce\Models\CouponTarget;
use Konventix\Commerce\Models\Invoice;
use Konventix\Commerce\Models\Order;
use Konventix\Commerce\Models\Product;
use Konventix\Commerce\Models\ProductCategory;
use Konventix\Commerce\Settlement\SettlementInstructions;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Operators\ConsoleSelection;
use Laravel\Pennant\Feature;

/**
 * Orders, invoice numbers, products, categories, coupons and coupon codes in
 * the console search (#677, D-SRC-06, D-SRC-09): each found by what its list
 * searches, shown as the list shows it, inside the person's brands, refused
 * without the list's capability, `%` and `_` literal, a fixed query count.
 * Helpers are prefixed `comSearch*` (Pest helpers are process-global).
 */
const COM_SEARCH_PERMISSIONS = ['platform.access-admin', 'commerce.view-orders', 'commerce.view-products', 'commerce.manage-coupons'];

/**
 * @param  list<string>  $permissions
 * @return array{0: User, 1: Brand, 2: Brand}
 */
function comSearchSetup(array $permissions = COM_SEARCH_PERMISSIONS): array
{
    [$operator, $admin] = identityConsoleAdmin($permissions);
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'com-search-a-'.Str::lower(Str::random(5)), 'name' => 'Alpha']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'com-search-b-'.Str::lower(Str::random(5)), 'name' => 'Beta']);

    foreach ([$a, $b] as $brand) {
        Feature::for($brand)->activate(app(ModuleGate::class)->featureName('commerce'));
    }

    return [$admin, $a, $b];
}

/** @return array<string, mixed> */
function comSearchJson(object $user, string $query, array $session = []): array
{
    $json = test()->actingAs($user)->withSession($session)
        ->postJson('http://admin.console-admin.test/admin/search/results', searchRequestBody($query))
        ->assertOk()
        ->json();
    app()->forgetScopedInstances();

    return $json;
}

/** @return list<array<string, mixed>> */
function comSearchRows(array $answer, string $type): array
{
    foreach ($answer['groups'] as $group) {
        if ($group['type'] === $type) {
            return $group['results'];
        }
    }

    return [];
}

/** @return list<string> */
function comSearchIds(array $answer, string $type): array
{
    return array_column(comSearchRows($answer, $type), 'id');
}

/** @param array<string, mixed> $attributes */
function comSearchOrder(Brand $brand, ?string $name = null, array $attributes = [], ?string $email = null, ?string $organization = null): Order
{
    app(BrandContext::class)->set($brand);

    return Order::factory()->create(array_merge(
        $name === null ? [] : ['billing_party' => BillingPartyData::ofAccount($name, $email ?? 'buyer@example.test', organizationName: $organization)],
        ['total_gross' => '119.00'],
        $attributes,
    ));
}

function comSearchInvoice(Order $order, string $number): Invoice
{
    app(BrandContext::class)->set(Brand::query()->findOrFail($order->brand_id));

    return Invoice::factory()->create(['order_id' => $order->id, 'invoice_number' => $number, 'billing_party' => $order->billing_party]);
}

it('finds an order by what it settles, the billing party and the payer, and shows what the Orders page shows', function (): void {
    [$admin, $a] = comSearchSetup();
    $anna = comSearchOrder($a, 'Anna Beispiel', ['status' => OrderStatus::Paid, 'paid_at' => now()], 'anna@beispiel.example', 'Beispiel GmbH');
    $erika = comSearchOrder($a, 'Erika Musterfrau', [], 'erika@musterfrau.example');
    $settled = comSearchOrder($a, 'Settled Person', ['settles_id' => '01SETT3DR3G5TRAT3KN4HJKMNP']);
    app(BrandContext::class)->set($a);
    $kid = User::factory()->create(['name' => 'Kasse Kind', 'username' => 'kassenkind']);
    BrandMembership::factory()->create(['brand_id' => $a->getKey(), 'user_id' => $kid->getKey()]);
    $kids = comSearchOrder($a, 'Someone Else', ['payer_user_id' => $kid->getKey()]);

    foreach ([
        'Anna Bei' => $anna,
        'anna@beispiel' => $anna,
        'beispiel gmbh' => $anna,
        'musterfrau' => $erika,
        'SETT3DR3G5TRAT' => $settled,
        'kassenkind' => $kids,
        'Kasse Kind' => $kids,
    ] as $term => $expected) {
        expect(comSearchIds(comSearchJson($admin, 'q='.urlencode($term)), 'order'))->toBe([$expected->id], "term {$term}");
    }

    expect(comSearchRows(comSearchJson($admin, 'q=anna%40beispiel'), 'order')[0])->toMatchArray([
        'id' => $anna->id,
        'title' => 'Beispiel GmbH',
        'subtitle' => SettlementInstructions::orderReference($anna).' · 119.00 EUR · Alpha',
        'badge' => 'Paid',
        'badgeState' => 'ok',
        'url' => '/admin/orders/'.$anna->id,
        'personal' => true,
        'exact' => false,
    ]);
});

it('finds an order by invoice number, and an exact number also gives an invoice row that opens the order', function (): void {
    [$admin, $a] = comSearchSetup();
    $order = comSearchOrder($a, 'Invoiced Person');
    $other = comSearchOrder($a, 'Other Person');
    comSearchInvoice($order, 'RE-2026-00042');
    comSearchInvoice($other, 'RE-2026-00043');

    $partial = comSearchJson($admin, 'q=00042');
    expect(comSearchIds($partial, 'order'))->toBe([$order->id])
        ->and(comSearchRows($partial, 'invoice'))->toBe([]);

    $exact = comSearchJson($admin, 'q='.urlencode('re-2026-00042'));
    $invoice = comSearchRows($exact, 'invoice');

    expect($invoice)->toHaveCount(1)
        ->and($invoice[0])->toMatchArray([
            'title' => 'RE-2026-00042',
            'subtitle' => 'Invoiced Person · Alpha',
            'url' => '/admin/orders/'.$order->id,
            'personal' => true,
            'exact' => true,
        ])
        ->and(comSearchIds($exact, 'order'))->toBe([$order->id]);

    test()->actingAs($admin)->get('http://admin.console-admin.test'.$invoice[0]['url'])->assertOk();
});

it('marks a pasted order id or printed reference as an exact hit and opens the order', function (): void {
    [$admin, $a] = comSearchSetup();
    $order = comSearchOrder($a, 'Reference Person');
    comSearchOrder($a, 'Another Person');

    $byId = comSearchRows(comSearchJson($admin, 'q='.strtoupper($order->id)), 'order');
    $byReference = comSearchRows(comSearchJson($admin, 'q='.SettlementInstructions::orderReference($order)), 'order');

    expect(array_column($byId, 'id'))->toBe([$order->id])
        ->and($byId[0]['exact'])->toBeTrue()
        ->and(array_column($byReference, 'id'))->toBe([$order->id])
        ->and($byReference[0]['exact'])->toBeTrue();

    test()->actingAs($admin)->get('http://admin.console-admin.test'.$byId[0]['url'])->assertOk();
});

it('leaves abandoned checkouts out, as the Orders page does by default', function (): void {
    [$admin, $a] = comSearchSetup();
    comSearchOrder($a, 'Walked Away', ['status' => OrderStatus::Abandoned]);

    expect(comSearchRows(comSearchJson($admin, 'q=walked'), 'order'))->toBe([]);
});

it('shows an order whose billing party is missing by its reference', function (): void {
    [$admin, $a] = comSearchSetup();
    $order = comSearchOrder($a, null, ['settles_id' => '01NPARTYK3GSTRATNK0000000']);

    $row = comSearchRows(comSearchJson($admin, 'q=nparty'), 'order')[0];

    expect($row['title'])->toBe(SettlementInstructions::orderReference($order));
});

it('finds products and categories by name and slug, as their lists do, and opens them', function (): void {
    [$admin, $a] = comSearchSetup();
    app(BrandContext::class)->set($a);
    $category = ProductCategory::factory()->create(['name' => 'Merchandise', 'slug' => 'merch-things']);
    $product = Product::factory()->create(['name' => 'Convention Hoodie', 'slug' => 'con-hoodie', 'category_id' => $category->id, 'published_at' => now()]);
    Product::factory()->create(['name' => 'Convention Mug', 'slug' => 'con-mug', 'category_id' => $category->id]);

    foreach (['hoodie', 'con-hoodie'] as $term) {
        expect(comSearchIds(comSearchJson($admin, 'q='.$term), 'product'))->toBe([$product->id]);
    }

    $answer = comSearchJson($admin, 'q=merch');

    expect(comSearchRows(comSearchJson($admin, 'q=hoodie'), 'product')[0])->toMatchArray([
        'title' => 'Convention Hoodie',
        'subtitle' => 'con-hoodie · Merchandise · Alpha',
        'badge' => 'Published',
        'badgeState' => 'ok',
        'url' => '/admin/products/'.$product->id.'/edit',
        'personal' => false,
    ])
        ->and(comSearchRows($answer, 'product-category')[0])->toMatchArray([
            'title' => 'Merchandise',
            'subtitle' => 'merch-things · Alpha',
            'snippet' => '2 products',
            'url' => '/admin/product-categories/'.$category->id.'/edit',
            'personal' => false,
        ]);

    foreach ([comSearchRows(comSearchJson($admin, 'q=hoodie'), 'product')[0], comSearchRows($answer, 'product-category')[0]] as $row) {
        test()->actingAs($admin)->get('http://admin.console-admin.test'.$row['url'])->assertOk();
    }
});

it('finds coupons by name and codes by code, never by owner, and shows no owner', function (): void {
    [$admin, $a] = comSearchSetup();
    app(BrandContext::class)->set($a);
    $owner = User::factory()->create(['name' => 'Owen Owner', 'email' => 'owen@example.test']);
    $coupon = Coupon::factory()->create(['name' => 'Summer Sale', 'max_uses' => 10]);
    $shared = CouponCode::factory()->forCoupon($coupon)->create(['code' => 'SUMMER25']);
    $personal = CouponCode::factory()->forCoupon($coupon)->personal($owner->getKey())->create(['code' => 'OWEN-ONLY']);
    CouponCode::factory()->forCoupon($coupon)->create(['code' => 'DEAD', 'disabled_at' => now()]);

    $byName = comSearchJson($admin, 'q=summer+sale');
    $byCode = comSearchJson($admin, 'q='.urlencode('summer 25'));

    expect(comSearchRows($byName, 'coupon')[0])->toMatchArray([
        'title' => 'Summer Sale',
        'subtitle' => '0 / 10 · Alpha',
        'badge' => 'Active',
        'url' => '/admin/coupons/'.$coupon->id.'/edit',
        'personal' => false,
    ])
        ->and(comSearchIds($byCode, 'coupon-code'))->toBe([$shared->id])
        ->and(comSearchRows($byCode, 'coupon-code')[0])->toMatchArray([
            'title' => 'SUMMER25',
            'subtitle' => 'Summer Sale · 0 · Alpha',
            'url' => '/admin/coupons/'.$coupon->id.'/codes?search=SUMMER25',
            'personal' => false,
            'exact' => true,
        ])
        ->and(comSearchIds(comSearchJson($admin, 'q=owen'), 'coupon-code'))->toBe([$personal->id])
        ->and(json_encode(comSearchJson($admin, 'q=owen')))->not->toContain($owner->getKey())->not->toContain('Owen Owner')->not->toContain('owen@example.test')
        ->and(comSearchRows(comSearchJson($admin, 'q=dead'), 'coupon-code')[0]['badge'])->toBe('Switched off');

    foreach ([comSearchRows($byName, 'coupon')[0], comSearchRows($byCode, 'coupon-code')[0]] as $row) {
        test()->actingAs($admin)->get('http://admin.console-admin.test'.$row['url'])->assertOk();
    }
});

it('treats % and _ in the term as themselves', function (): void {
    [$admin, $a] = comSearchSetup();
    $snake = comSearchOrder($a, 'Snake_case Buyer');
    comSearchOrder($a, 'Snakexcase Buyer');
    $percent = comSearchOrder($a, '100% Buyer');
    comSearchOrder($a, '100 Buyer');
    comSearchInvoice($snake, 'INV_1');
    comSearchInvoice($percent, 'INVX1');
    app(BrandContext::class)->set($a);
    $hoodie = Product::factory()->create(['name' => 'Hood_ie']);
    Product::factory()->create(['name' => 'Hoodxie']);
    $merch = ProductCategory::factory()->create(['name' => 'Mer_ch']);
    ProductCategory::factory()->create(['name' => 'Merxch']);
    $coupon = Coupon::factory()->create(['name' => 'Cou_pon']);
    Coupon::factory()->create(['name' => 'Couxpon']);
    $code = CouponCode::factory()->forCoupon($coupon)->create(['code' => 'AB_CD']);
    CouponCode::factory()->forCoupon($coupon)->create(['code' => 'ABXCD']);

    expect(comSearchIds(comSearchJson($admin, 'q='.urlencode('e_c')), 'order'))->toBe([$snake->id])
        ->and(comSearchIds(comSearchJson($admin, 'q='.urlencode('0%')), 'order'))->toBe([$percent->id])
        ->and(comSearchIds(comSearchJson($admin, 'q='.urlencode('inv_1')), 'invoice'))->toHaveCount(1)
        ->and(comSearchIds(comSearchJson($admin, 'q='.urlencode('d_i')), 'product'))->toBe([$hoodie->id])
        ->and(comSearchIds(comSearchJson($admin, 'q='.urlencode('r_c')), 'product-category'))->toBe([$merch->id])
        ->and(comSearchRows(comSearchJson($admin, 'q='.urlencode('u_p')), 'coupon'))->toHaveCount(1)
        ->and(comSearchIds(comSearchJson($admin, 'q='.urlencode('b_c')), 'coupon-code'))->toBe([$code->id]);
});

it('gives each list its own capability and no group, no error, without it', function (): void {
    [$admin, $a] = comSearchSetup(['platform.access-admin']);
    $order = comSearchOrder($a, 'Hidden Buyer');
    comSearchInvoice($order, 'RE-HIDDEN-1');
    app(BrandContext::class)->set($a);
    Product::factory()->create(['name' => 'Hidden Product']);
    Coupon::factory()->create(['name' => 'Hidden Coupon']);

    $answer = comSearchJson($admin, 'q=hidden');

    expect($answer['groups'])->toBe([])
        ->and($answer['incomplete'])->toBeFalse()
        ->and(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);

    [$orders] = comSearchSetup(['platform.access-admin', 'commerce.view-orders']);
    $groups = array_column(comSearchJson($orders, 'q=hidden')['groups'], 'type');
    expect($groups)->toContain('order')->not->toContain('product')->not->toContain('coupon');
});

it('stays inside the person\'s brand, also when another brand holds the identical name', function (): void {
    [, $a, $b] = comSearchSetup();
    $user = brandConsoleUser($a, COM_SEARCH_PERMISSIONS);
    $own = comSearchOrder($a, 'Twin Buyer');
    comSearchOrder($b, 'Twin Buyer');
    comSearchInvoice($own, 'TWIN-1');
    comSearchInvoice(comSearchOrder($b, 'Twin Buyer'), 'TWIN-1');
    app(BrandContext::class)->set($a);
    $product = Product::factory()->create(['name' => 'Twin Product']);
    $category = ProductCategory::factory()->create(['name' => 'Twin Category']);
    $coupon = Coupon::factory()->create(['name' => 'Twin Coupon']);
    $code = CouponCode::factory()->forCoupon($coupon)->create(['code' => 'TWINCODE']);
    app(BrandContext::class)->set($b);
    Product::factory()->create(['name' => 'Twin Product']);
    ProductCategory::factory()->create(['name' => 'Twin Category']);
    $foreign = Coupon::factory()->create(['name' => 'Twin Coupon']);
    CouponCode::factory()->forCoupon($foreign)->create(['code' => 'TWINCODE']);

    $answer = comSearchJson($user, 'q=twin', [ConsoleSelection::SESSION_BRAND => $a->getKey()]);

    expect(comSearchIds($answer, 'order'))->toBe([$own->id])
        ->and(comSearchRows(comSearchJson($user, 'q=twin-1', [ConsoleSelection::SESSION_BRAND => $a->getKey()]), 'invoice'))->toHaveCount(1)
        ->and(comSearchIds($answer, 'product'))->toBe([$product->id])
        ->and(comSearchIds($answer, 'product-category'))->toBe([$category->id])
        ->and(comSearchIds($answer, 'coupon'))->toBe([$coupon->id])
        ->and(comSearchIds($answer, 'coupon-code'))->toBe([$code->id]);
});

it('narrows to the picked event where rows belong to one, and keeps brand-wide rows', function (): void {
    [$admin, $a] = comSearchSetup();
    $one = (string) Str::ulid();
    $two = (string) Str::ulid();
    $orderOne = comSearchOrder($a, 'Pick Buyer One', ['event_id' => $one]);
    $orderTwo = comSearchOrder($a, 'Pick Buyer Two', ['event_id' => $two]);
    comSearchInvoice($orderOne, 'PICK-1');
    comSearchInvoice($orderTwo, 'PICK-2');
    app(BrandContext::class)->set($a);
    $productOne = Product::factory()->create(['name' => 'Pick product one', 'event_id' => $one]);
    Product::factory()->create(['name' => 'Pick product two', 'event_id' => $two]);
    $general = Product::factory()->create(['name' => 'Pick product general', 'event_id' => null]);
    $category = ProductCategory::factory()->create(['name' => 'Pick category']);
    $couponOne = Coupon::factory()->create(['name' => 'Pick coupon one']);
    CouponTarget::factory()->forCoupon($couponOne)->create(['target_id' => $one]);
    $couponTwo = Coupon::factory()->create(['name' => 'Pick coupon two']);
    CouponTarget::factory()->forCoupon($couponTwo)->create(['target_id' => $two]);
    $codeOne = CouponCode::factory()->forCoupon($couponOne)->create(['code' => 'PICKONE']);
    CouponCode::factory()->forCoupon($couponTwo)->create(['code' => 'PICKTWO']);

    $session = [ConsoleSelection::SESSION_BRAND => $a->getKey(), ConsoleSelection::SESSION_EVENT => $one];
    $answer = comSearchJson($admin, 'q=pick&scope=event', $session);

    expect(comSearchIds($answer, 'order'))->toBe([$orderOne->id])
        ->and(comSearchIds($answer, 'product'))->toEqualCanonicalizing([$productOne->id, $general->id])
        ->and(comSearchIds($answer, 'product-category'))->toBe([$category->id])
        ->and(comSearchIds($answer, 'coupon'))->toBe([$couponOne->id])
        ->and(comSearchIds($answer, 'coupon-code'))->toBe([$codeOne->id])
        ->and(comSearchRows(comSearchJson($admin, 'q=pick-2&scope=event', $session), 'invoice'))->toBe([])
        ->and(comSearchRows(comSearchJson($admin, 'q=pick-1&scope=event', $session), 'invoice'))->toHaveCount(1);
});

it('audits a search that returned orders as personal and one that returned only products as not', function (): void {
    [$admin, $a] = comSearchSetup();
    comSearchOrder($a, 'Audited Buyer');
    app(BrandContext::class)->set($a);
    Product::factory()->create(['name' => 'Plain Product']);

    comSearchJson($admin, 'q=plain+product');
    expect(DB::table('audit_log_entries')->where('action', 'platform.console-search')->count())->toBe(0);

    comSearchJson($admin, 'q=audited');
    $entry = DB::table('audit_log_entries')->where('action', 'platform.console-search')->first();
    expect($entry)->not->toBeNull()
        ->and(json_encode(DB::table('audit_log_entries')->get()))->not->toContain('audited');
});

it('runs the same number of queries for one hit and for many, and honours the limit', function (): void {
    [$admin, $a] = comSearchSetup();
    $count = function () use ($admin): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        comSearchJson($admin, 'q=bulk');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $make = function (int $i) use ($a): void {
        $order = comSearchOrder($a, "Bulk Buyer {$i}");
        comSearchInvoice($order, "BULK-{$i}");
        app(BrandContext::class)->set($a);
        Product::factory()->create(['name' => "Bulk product {$i}", 'category_id' => ProductCategory::factory()->create(['name' => "Bulk category {$i}"])->id]);
        $coupon = Coupon::factory()->create(['name' => "Bulk coupon {$i}"]);
        CouponCode::factory()->forCoupon($coupon)->create(['code' => "BULK{$i}"]);
    };

    $make(0);
    // The first request warms the permission and role caches, which only it pays for.
    $count();
    $one = $count();

    foreach ([1, 2, 3, 4, 5] as $i) {
        $make($i);
    }

    expect($count())->toBe($one)
        ->and(comSearchRows(comSearchJson($admin, 'q=bulk&limit=2'), 'order'))->toHaveCount(2)
        ->and(comSearchRows(comSearchJson($admin, 'q=bulk&limit=2'), 'coupon-code'))->toHaveCount(2);
});

it('finds an order by a billing name without regard to accents, and by a typo, but never by a near-miss number', function (): void {
    [$admin, $a] = comSearchSetup();
    $muller = comSearchOrder($a, 'Hans Müller', [], 'hans@mueller.example', 'Müller & Söhne GmbH');
    $weiss = comSearchOrder($a, 'Eva Weiß');
    $lindqvist = comSearchOrder($a, 'Mara Lindqvist');
    comSearchInvoice($muller, 'RE-2026-00042');

    // One character off the real id. Its last character is random, so a fixed
    // replacement would be the id itself one time in 32.
    $mullerId = strtolower($muller->id);
    $idOneOff = substr($mullerId, 0, -1).(str_ends_with($mullerId, 'z') ? 'y' : 'z');

    expect(comSearchIds(comSearchJson($admin, 'q=muller'), 'order'))->toBe([$muller->id])
        ->and(comSearchIds(comSearchJson($admin, 'q=soehne'), 'order'))->toBe([])
        ->and(comSearchIds(comSearchJson($admin, 'q=s%C3%B6hne'), 'order'))->toBe([$muller->id])
        ->and(comSearchIds(comSearchJson($admin, 'q=weiss'), 'order'))->toBe([$weiss->id])
        ->and(comSearchIds(comSearchJson($admin, 'q=lindkvist'), 'order'))->toBe([$lindqvist->id])
        // A number one digit off is not a match, however close it looks.
        ->and(comSearchIds(comSearchJson($admin, 'q='.urlencode('RE-2026-00043')), 'order'))->toBe([])
        ->and(comSearchRows(comSearchJson($admin, 'q='.urlencode('RE-2026-00043')), 'invoice'))->toBe([])
        ->and(comSearchIds(comSearchJson($admin, 'q='.$idOneOff), 'order'))->toBe([]);
});
