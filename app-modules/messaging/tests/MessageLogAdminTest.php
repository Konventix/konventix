<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The delivery-log console and Resend (ADR-0048 decision 6, task-7): the
 * screen `messaging.view-message-log` / `messaging.view-message-content` /
 * `messaging.resend-message` were catalogued for but never got.
 */
function messageLogOperator(array $permissions = ['platform.access-admin', 'messaging.view-message-log', 'messaging.view-message-content', 'messaging.resend-message']): array
{
    // The instance's one operator (ADR-0001): the one every `Brand::factory()`
    // brand belongs to. The message log is narrowed to the console scope, so a
    // second operator here would leave the test's brands outside it.
    $operator = instanceOperator();
    $operator->forceFill(['admin_host' => 'admin.messages.test'])->save();

    $admin = messageLogUserFor($operator, $permissions);

    return [$operator, $admin];
}

/**
 * A second user on the SAME operator with a narrower role — `operators.
 * admin_host` is unique, so two tests needing two capability sets share
 * one operator rather than minting a second host (.ai/rules/tests.md).
 */
function messageLogUserFor(Operator $operator, array $permissions): User
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'Support '.uniqid(), 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $user = User::factory()->create();
    $user->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $user;
}

/**
 * A log row planted directly on a brand — the admin host resolves none, so
 * (like `ProductAdminTest::productOf()`) the row is stamped explicitly
 * rather than through ambient BrandContext.
 */
function messageLogOf(Brand $brand, array $attributes = []): MessageRecord
{
    $record = MessageRecord::factory()->make($attributes);
    $record->brand_id = $brand->getKey();
    $record->save();

    return $record;
}

it('lists only the selected brand\'s rows and filters by status', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-list']);
    $other = Brand::factory()->create(['slug' => 'ml-other']);

    messageLogOf($brand, ['status' => MessageStatus::Sent, 'recipient_email' => 'sent@example.test']);
    messageLogOf($brand, ['status' => MessageStatus::Failed, 'recipient_email' => 'failed@example.test']);
    messageLogOf($other, ['status' => MessageStatus::Sent, 'recipient_email' => 'elsewhere@example.test']);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey().'&status=failed')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Index')
            ->has('messages.data', 1)
            ->where('messages.data.0.recipientEmail', 'failed@example.test'));
});

/**
 * #238: the log printed the timestamp the server had formatted, which is
 * UTC. A system timestamp reaches the browser as an ISO-8601 instant and the
 * page renders it in the reader's own zone (`formatDateTime()`, #208) — the
 * same correction the orders list needed.
 */
it('sends the log timestamps as ISO instants rather than preformatted UTC (#238)', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-instants']);

    $record = messageLogOf($brand, [
        'status' => MessageStatus::Sent,
        'sent_at' => now()->subMinutes(5),
    ]);

    $iso = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/';

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('messages.data.0.queuedAt', fn (string $at): bool => (bool) preg_match($iso, $at))
            ->where('messages.data.0.sentAt', fn (string $at): bool => (bool) preg_match($iso, $at)));

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages/'.$record->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('message.queuedAt', fn (string $at): bool => (bool) preg_match($iso, $at)));
});

it('searches the log by recipient email', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-search']);

    messageLogOf($brand, ['recipient_email' => 'findme@example.test']);
    messageLogOf($brand, ['recipient_email' => 'someoneelse@example.test']);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey().'&search=findme')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Index')
            ->has('messages.data', 1)
            ->where('messages.data.0.recipientEmail', 'findme@example.test'));
});

/**
 * Ada (username `countess`) as a member of `$brand`, for the person
 * resolution tests (#486).
 */
function messageLogAda(Brand $brand): User
{
    $ada = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'username' => 'countess']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $ada->getKey()]);

    return $ada;
}

it('searches the log by a recipient\'s name and username as well as the e-mail', function (): void {
    [$operator, $admin] = messageLogOperator();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ml-people']);
    $ada = messageLogAda($brand);

    messageLogOf($brand, ['recipient_id' => $ada->getKey(), 'recipient_email' => 'unrelated@example.test']);
    messageLogOf($brand, ['recipient_email' => 'findme@example.test', 'recipient_id' => null]);

    $emails = fn (string $term): array => collect($this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey().'&search='.urlencode($term))
        ->assertOk()
        ->viewData('page')['props']['messages']['data'])->pluck('recipientEmail')->all();

    expect($emails('Lovelace'))->toBe(['unrelated@example.test'])
        ->and($emails('countess'))->toBe(['unrelated@example.test'])
        ->and($emails('findme'))->toBe(['findme@example.test'])
        ->and($emails('nobody-by-that-name'))->toBe([]);
});

it('shows the recipient\'s username on a row of the list (#788)', function (): void {
    [$operator, $admin] = messageLogOperator();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ml-handle']);
    $ada = messageLogAda($brand);

    messageLogOf($brand, ['recipient_id' => $ada->getKey(), 'recipient_email' => 'ada@example.test']);
    messageLogOf($brand, ['recipient_id' => null, 'recipient_email' => 'bare@example.test']);

    $rows = collect($this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey())
        ->assertOk()
        ->viewData('page')['props']['messages']['data'])->pluck('recipientUsername', 'recipientEmail')->all();

    // Both rows are written in the same instant, so the list's order between them is not fixed.
    expect($rows)->toEqual(['ada@example.test' => 'countess', 'bare@example.test' => null]);
});

it('does not resolve a person outside the viewer\'s brands when searching', function (): void {
    [$operator] = messageLogOperator();
    $mine = Brand::factory()->for($operator)->create(['slug' => 'ml-mine']);
    $foreign = Brand::factory()->for($operator)->create(['slug' => 'ml-foreign']);
    $ada = messageLogAda($foreign);

    $viewer = User::factory()->create();
    PermissionModel::query()->firstOrCreate(['name' => 'platform.access-admin', 'guard_name' => 'web']);
    PermissionModel::query()->firstOrCreate(['name' => 'messaging.view-message-log', 'guard_name' => 'web']);
    $role = Role::query()->create(['name' => 'Brand support', 'guard_name' => 'web', 'brand_id' => $mine->getKey()]);
    $role->givePermissionTo(['platform.access-admin', 'messaging.view-message-log']);
    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $viewer->getMorphClass(),
        'model_id' => $viewer->id,
        'brand_id' => $mine->getKey(),
    ]);

    messageLogOf($mine, ['recipient_id' => $ada->getKey(), 'recipient_email' => 'unrelated@example.test']);

    $this->actingAs($viewer)
        ->get('http://admin.messages.test/admin/messages?search=countess')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->has('messages.data', 0));

    $this->actingAs($viewer)
        ->get('http://admin.messages.test/admin/messages/'.MessageRecord::withoutBrandScope()->firstOrFail()->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('message.recipientName', null)
            ->where('message.recipientUsername', null)
            ->where('message.recipientUrl', null));
});

it('shows the recipient by name, username and a link to the person', function (): void {
    [$operator, $admin] = messageLogOperator(['platform.access-admin', 'messaging.view-message-log', 'identity.view-users']);
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ml-show']);
    $ada = messageLogAda($brand);
    $record = messageLogOf($brand, ['recipient_id' => $ada->getKey()]);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages/'.$record->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('message.recipientName', 'Ada Lovelace')
            ->where('message.recipientUsername', 'countess')
            ->where('message.recipientUrl', fn (string $url): bool => str_ends_with($url, '/admin/users/'.$ada->getKey().'/edit')));
});

it('gives no person link to a viewer who may not open users', function (): void {
    [$operator, $admin] = messageLogOperator();
    $brand = Brand::factory()->for($operator)->create(['slug' => 'ml-nolink']);
    $ada = messageLogAda($brand);
    $record = messageLogOf($brand, ['recipient_id' => $ada->getKey()]);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages/'.$record->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('message.recipientName', 'Ada Lovelace')
            ->where('message.recipientUrl', null));
});

it('redacts the rendered body without view-message-content, and reveals it with', function (): void {
    [$operator, $reader] = messageLogOperator(['platform.access-admin', 'messaging.view-message-log']);
    $full = messageLogUserFor($operator, ['platform.access-admin', 'messaging.view-message-log', 'messaging.view-message-content']);
    $brand = Brand::factory()->create(['slug' => 'ml-redact']);

    $record = messageLogOf($brand, [
        'status' => MessageStatus::Sent,
        'rendered_subject' => 'Hello Erika',
        'rendered_body' => '<p>Hi Erika</p>',
        'payload' => ['name' => 'Erika'],
    ]);

    $this->actingAs($reader)
        ->get("http://admin.messages.test/admin/messages/{$record->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Show')
            ->where('message.bodyRedacted', true)
            ->where('message.renderedSubject', null)
            ->where('message.renderedBody', null)
            // The payload is exactly as much personal data as the render —
            // a reader without view-message-content must not see the
            // template variables the body was built from either.
            ->where('message.payload', null));

    $this->actingAs($full)
        ->get("http://admin.messages.test/admin/messages/{$record->getKey()}")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Show')
            ->where('message.bodyRedacted', false)
            ->where('message.renderedSubject', 'Hello Erika')
            ->where('message.renderedBody', '<p>Hi Erika</p>')
            ->where('message.payload', ['name' => 'Erika']));
});

it('refuses to resend without the resend-message permission', function (): void {
    [, $reader] = messageLogOperator(['platform.access-admin', 'messaging.view-message-log']);
    $brand = Brand::factory()->create(['slug' => 'ml-perm']);
    $record = messageLogOf($brand, ['status' => MessageStatus::Sent]);

    $this->actingAs($reader)
        ->post("http://admin.messages.test/admin/messages/{$record->getKey()}/resend")
        ->assertForbidden();
});

it('resends a sent message, linking the new record and pushing the job onto messaging', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-resend']);
    $record = messageLogOf($brand, [
        'status' => MessageStatus::Failed,
        'template_key' => 'test.delivery-log',
        'recipient_email' => 'erika@example.test',
        'payload' => ['name' => 'Erika'],
        'channel' => Channel::Mail,
    ]);

    Queue::fake();

    $this->actingAs($admin)
        ->post("http://admin.messages.test/admin/messages/{$record->getKey()}/resend")
        ->assertRedirect();

    $new = MessageRecord::withoutBrandScope()->where('resent_from_id', $record->getKey())->sole();

    expect($new->id)->not->toBe($record->id)
        ->and($new->template_key)->toBe('test.delivery-log')
        ->and($new->recipient_email)->toBe('erika@example.test')
        ->and($new->status)->toBe(MessageStatus::Queued)
        ->and($new->urgent)->toBeTrue();

    Queue::assertPushedOn(
        'messaging',
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->messageId === $new->id,
    );
});

it('refuses to resend a message still queued or held', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-in-flight']);
    $record = messageLogOf($brand, ['status' => MessageStatus::Queued]);

    $this->actingAs($admin)
        ->post("http://admin.messages.test/admin/messages/{$record->getKey()}/resend")
        ->assertSessionHasErrors('resend');

    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $record->getKey())->exists())->toBeFalse();
});

it('refuses to resend a skipped message', function (): void {
    // #354: a skipped row's address can never receive mail; a resend would
    // only be skipped again. The row carries a deliverable address here so
    // the refusal must come from the status, not from SendMessage's own
    // address check.
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-skipped']);
    $record = messageLogOf($brand, [
        'status' => 'skipped',
        'recipient_email' => 'skipped@example.test',
        'channel' => Channel::Mail,
    ]);

    Queue::fake();

    $this->actingAs($admin)
        ->post("http://admin.messages.test/admin/messages/{$record->getKey()}/resend")
        ->assertInvalid(['resend' => 'can never receive mail']);

    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $record->getKey())->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('refuses to resend a message whose recipient is still suppressed, and pushes nothing', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-suppressed']);
    $record = messageLogOf($brand, [
        'status' => MessageStatus::Failed,
        'recipient_email' => 'blocked@example.test',
        'channel' => Channel::Mail,
    ]);

    Suppression::factory()->create([
        'brand_id' => $brand->getKey(),
        'channel' => Channel::Mail,
        'email' => 'blocked@example.test',
    ]);

    Queue::fake();

    $this->actingAs($admin)
        ->post("http://admin.messages.test/admin/messages/{$record->getKey()}/resend")
        ->assertSessionHasErrors('resend');

    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $record->getKey())->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('filters the index by template and by channel', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-filters']);

    messageLogOf($brand, [
        'recipient_email' => 'invoice@example.test',
        'template_key' => 'commerce.invoice-issued',
        'channel' => Channel::Mail,
    ]);
    messageLogOf($brand, [
        'recipient_email' => 'announcement@example.test',
        'template_key' => 'messaging.announcement',
        'channel' => Channel::InApp,
    ]);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey().'&template=commerce.invoice-issued')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Index')
            ->has('messages.data', 1)
            ->where('messages.data.0.recipientEmail', 'invoice@example.test'));

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey().'&channel=in_app')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Index')
            ->has('messages.data', 1)
            ->where('messages.data.0.recipientEmail', 'announcement@example.test'));
});

/**
 * #354: one announcement's wave is found by its correlation key (a free
 * value, like `template`), and a refusal's reason is shown on the detail
 * page — `skipped` alone does not say why.
 */
it('filters the log by correlation key and shows the reason on the detail page', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-wave']);

    messageLogOf($brand, ['recipient_email' => 'sent@example.test', 'correlation_key' => 'entry:A', 'status' => MessageStatus::Sent]);
    $skipped = messageLogOf($brand, [
        'recipient_email' => 'steam-1@pending.invalid',
        'correlation_key' => 'entry:A',
        'status' => MessageStatus::Skipped,
        'status_reason' => 'undeliverable_address',
    ]);
    messageLogOf($brand, ['recipient_email' => 'other-wave@example.test', 'correlation_key' => 'entry:B']);
    messageLogOf($brand, ['recipient_email' => 'no-wave@example.test']);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand='.$brand->getKey().'&correlation=entry:A')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Index')
            ->has('messages.data', 2)
            ->where('messages.data', fn ($rows): bool => collect($rows)->pluck('correlationKey')->unique()->values()->all() === ['entry:A'])
            ->where('filters.correlation', 'entry:A'));

    $this->app->forgetScopedInstances();

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages/'.$skipped->getKey())
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/messages/Show')
            ->where('message.status', 'skipped')
            ->where('message.statusReason', 'undeliverable_address')
            ->where('message.correlationKey', 'entry:A'));
});

it('shows a brand user only their brand\'s messages', function (): void {
    // #163: a brand user's message log spans their brand, never a sibling's.
    [$operator] = messageLogOperator();
    $a = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-a', 'name' => 'Brand A']);
    $b = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'bu-b', 'name' => 'Brand B']);
    $mine = messageLogOf($a, ['recipient_email' => 'mine@example.test']);
    $theirs = messageLogOf($b, ['recipient_email' => 'theirs@example.test']);
    $user = brandConsoleUser($a, ['platform.access-admin', 'messaging.view-message-log']);

    $this->actingAs($user)
        ->get('http://admin.messages.test/admin/messages?brand=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('messages.data', fn ($rows) => collect($rows)->pluck('recipientEmail')->all() === ['mine@example.test'])
            ->where('messages.data.0.brandName', 'Brand A'));

    $this->actingAs($user)
        ->get('http://admin.messages.test/admin/messages/'.$mine->getKey())
        ->assertOk();

    $this->actingAs($user)
        ->get('http://admin.messages.test/admin/messages/'.$theirs->getKey())
        ->assertNotFound();
});

it('refuses to resend a message an import suppressed, and pushes nothing', function (): void {
    [, $admin] = messageLogOperator();
    $brand = Brand::factory()->create(['slug' => 'ml-import']);
    $record = messageLogOf($brand, [
        'status' => 'suppressed',
        'status_reason' => 'suppressed_import',
        'recipient_email' => 'import@example.test',
        'channel' => Channel::Mail,
    ]);

    Queue::fake();

    $this->actingAs($admin)
        ->post("http://admin.messages.test/admin/messages/{$record->getKey()}/resend")
        ->assertInvalid(['resend' => 'recorded by an import']);

    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $record->getKey())->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('answers 404 to an operator user for a message of a brand outside the operator, and never resends it (#499)', function (): void {
    [$operator, $admin] = messageLogOperator();
    $mine = Brand::factory()->for($operator)->create(['slug' => 'ml-scope-mine']);
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'ml-scope-foreign']);
    $own = messageLogOf($mine, ['status' => MessageStatus::Sent, 'template_key' => 'scope.mine']);
    $theirs = messageLogOf($foreign, ['status' => MessageStatus::Sent, 'template_key' => 'scope.foreign']);

    Queue::fake();

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages/'.$own->getKey())
        ->assertOk();

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages/'.$theirs->getKey())
        ->assertNotFound();

    $this->actingAs($admin)
        ->post("http://admin.messages.test/admin/messages/{$theirs->getKey()}/resend")
        ->assertNotFound();

    expect(MessageRecord::withoutBrandScope()->where('resent_from_id', $theirs->getKey())->exists())->toBeFalse();
    Queue::assertNothingPushed();
});

it('lists, and offers as template filter options, only the rows of the console scope (#499)', function (): void {
    [$operator, $admin] = messageLogOperator();
    $mine = Brand::factory()->for($operator)->create(['slug' => 'ml-opts-mine']);
    $foreign = Brand::factory()->for(Operator::factory()->create())->create(['slug' => 'ml-opts-foreign']);
    messageLogOf($mine, ['recipient_email' => 'mine@example.test', 'template_key' => 'scope.mine']);
    messageLogOf($foreign, ['recipient_email' => 'theirs@example.test', 'template_key' => 'scope.foreign']);

    $this->actingAs($admin)
        ->get('http://admin.messages.test/admin/messages?brand=all')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('messages.data', fn ($rows) => collect($rows)->pluck('recipientEmail')->all() === ['mine@example.test'])
            ->where('templates', ['scope.mine']));
});
