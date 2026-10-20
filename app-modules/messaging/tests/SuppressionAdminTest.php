<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Events\RecipientSuppressionLifted;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\Suppression;
use Konventix\Messaging\Queries\SuppressionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * #562 A8: the console's Sperrliste — mail suppressions of the console
 * scope, "Sperre aufheben" through `LiftSuppression`. `suppressionAdmin*`
 * helpers are scoped to this file.
 */
function suppressionAdminOperator(): Operator
{
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.sperrliste.test'])->save();

    return $operator;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function suppressionAdminRow(Brand $brand, array $attributes = []): Suppression
{
    $row = Suppression::factory()->make($attributes);
    $row->brand_id = $brand->getKey();
    $row->save();

    return $row;
}

const SUPPRESSION_ADMIN_URL = 'http://admin.sperrliste.test/admin/suppressions';

it('refuses the list and the lift without the capability, before looking at the row', function (): void {
    $operator = suppressionAdminOperator();
    $row = suppressionAdminRow(Brand::factory()->for($operator)->create());
    $user = messagingConsoleUser($operator, ['platform.access-admin']);

    $this->actingAs($user)->get(SUPPRESSION_ADMIN_URL)->assertForbidden();
    $this->actingAs($user)->post(SUPPRESSION_ADMIN_URL.'/'.$row->getKey().'/lift')->assertForbidden();

    expect($row->fresh()->lifted_at)->toBeNull();
});

it('lists the live mail suppressions by default, lifted and all on request, never another channel', function (): void {
    $operator = suppressionAdminOperator();
    $brand = Brand::factory()->for($operator)->create(['name' => 'SXLan']);
    suppressionAdminRow($brand, ['email' => 'live@example.test', 'reason_code' => 'hard_bounce']);
    suppressionAdminRow($brand, ['email' => 'lifted@example.test', 'lifted_at' => now()]);
    suppressionAdminRow($brand, ['channel' => Channel::Push, 'email' => null, 'recipient_id' => (string) Str::ulid()]);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $this->actingAs($admin)->get(SUPPRESSION_ADMIN_URL)
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/suppressions/Index')
            ->has('suppressions.data', 1)
            ->where('suppressions.data.0.email', 'live@example.test')
            ->where('suppressions.data.0.brandName', 'SXLan')
            ->where('suppressions.data.0.reasonCode', 'hard_bounce')
            ->where('filters.state', 'active'));

    $this->actingAs($admin)->get(SUPPRESSION_ADMIN_URL.'?state=lifted')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('suppressions.data', 1)->where('suppressions.data.0.email', 'lifted@example.test'));

    $this->actingAs($admin)->get(SUPPRESSION_ADMIN_URL.'?state=all')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('suppressions.data', 2));
});

it('searches by address', function (): void {
    $operator = suppressionAdminOperator();
    $brand = Brand::factory()->for($operator)->create();
    suppressionAdminRow($brand, ['email' => 'gone@example.test']);
    suppressionAdminRow($brand, ['email' => 'other@example.test']);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $this->actingAs($admin)->get(SUPPRESSION_ADMIN_URL.'?search=gone')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('suppressions.data', 1)->where('suppressions.data.0.email', 'gone@example.test'));
});

it('takes % and _ in the search literally', function (): void {
    $operator = suppressionAdminOperator();
    $brand = Brand::factory()->for($operator)->create();
    suppressionAdminRow($brand, ['email' => 'a_b@example.test']);
    suppressionAdminRow($brand, ['email' => 'axb@example.test']);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $this->actingAs($admin)->get(SUPPRESSION_ADMIN_URL.'?search=a_b')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('suppressions.data', 1)->where('suppressions.data.0.email', 'a_b@example.test'));

    $this->actingAs($admin)->get(SUPPRESSION_ADMIN_URL.'?search=%25')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('suppressions.data', 0));
});

it('reads nothing without a resolved console scope', function (): void {
    $operator = instanceOperator();
    suppressionAdminRow(Brand::factory()->for($operator)->create());
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);
    messagingConsoleSignIn($operator, $admin, resolveScope: false);

    expect(app(ActionDispatcher::class)->query(SuppressionsQuery::class)->count())->toBe(0);
});

it('links the bounced mail only for a reader of the message log, and only when a bounce exists', function (): void {
    $operator = suppressionAdminOperator();
    $brand = Brand::factory()->for($operator)->create();
    $bounced = suppressionAdminRow($brand, ['email' => 'bounced@example.test']);
    suppressionAdminRow($brand, ['email' => 'manual@example.test', 'reason_code' => 'operator']);
    $bounce = MailBounce::factory()->make(['suppression_id' => $bounced->getKey(), 'address' => 'bounced@example.test']);
    $bounce->brand_id = $brand->getKey();
    $bounce->save();

    $reader = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list', 'messaging.view-message-log']);
    $notReader = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $props = fn ($user): array => collect($this->actingAs($user)->get(SUPPRESSION_ADMIN_URL)->viewData('page')['props']['suppressions']['data'])->keyBy('email')->all();

    expect($props($reader)['bounced@example.test']['bounceMessageId'])->toBe($bounce->message_id)
        ->and($props($reader)['manual@example.test']['bounceMessageId'])->toBeNull()
        ->and($props($notReader)['bounced@example.test']['bounceMessageId'])->toBeNull();
});

it('keeps a brand user to their brand, and answers a sibling\'s row with 404', function (): void {
    $operator = suppressionAdminOperator();
    $a = Brand::factory()->for($operator)->create(['slug' => 'sl-a']);
    $b = Brand::factory()->for($operator)->create(['slug' => 'sl-b']);
    suppressionAdminRow($a, ['email' => 'a@example.test']);
    $sibling = suppressionAdminRow($b, ['email' => 'b@example.test']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $this->actingAs($user)->get(SUPPRESSION_ADMIN_URL.'?state=all')
        ->assertInertia(fn (AssertableInertia $page) => $page->has('suppressions.data', 1)->where('suppressions.data.0.email', 'a@example.test'));

    $this->actingAs($user)->post(SUPPRESSION_ADMIN_URL.'/'.$sibling->getKey().'/lift')->assertNotFound();

    expect($sibling->fresh()->lifted_at)->toBeNull();
});

it('lifts a suppression once and announces it', function (): void {
    Event::fake([RecipientSuppressionLifted::class]);
    $operator = suppressionAdminOperator();
    $row = suppressionAdminRow(Brand::factory()->for($operator)->create(), ['email' => 'back@example.test']);
    $admin = messagingConsoleUser($operator, ['platform.access-admin', 'messaging.manage-suppression-list']);

    $this->actingAs($admin)->from(SUPPRESSION_ADMIN_URL)->post(SUPPRESSION_ADMIN_URL.'/'.$row->getKey().'/lift')->assertRedirect(SUPPRESSION_ADMIN_URL);
    $liftedAt = $row->fresh()->lifted_at;

    $this->travel(5)->minutes();
    $this->actingAs($admin)->post(SUPPRESSION_ADMIN_URL.'/'.$row->getKey().'/lift')->assertRedirect();

    expect($liftedAt)->not->toBeNull()
        ->and($row->fresh()->lifted_at?->toIso8601String())->toBe($liftedAt?->toIso8601String());
    Event::assertDispatchedTimes(RecipientSuppressionLifted::class, 1);
});
