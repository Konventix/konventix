<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\EventPresence;
use Konventix\Commerce\Models\Cart;
use Konventix\Commerce\Models\Order;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Models\Consent;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Registration\Models\Registration;
use Konventix\Registration\Models\RegistrationType;
use Konventix\Registration\Models\WaitlistEntry;
use Spatie\Permission\PermissionRegistrar;

/**
 * #285 acceptance: after a console merge the person sees their
 * registrations, orders, tickets and consents on the surviving account —
 * proven across all four modules at once — and a second delivery of
 * `AccountsMerged` changes nothing.
 */
function identityAcrossModulesAdmin(): User
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => 'admin.mergeacross.test'])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    $permissions = ['platform.access-admin', 'identity.view-users', 'identity.manage-users'];

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create(['name' => 'User Admin', 'guard_name' => 'web', 'brand_id' => $operator->getKey()]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);
    $registrar->setPermissionsTeamId(null);

    return $admin;
}

/**
 * What a second delivery still moves, apart from Messaging: the merge's own
 * "accounts merged" receipt to the closed address is written after the commit
 * and sits on the closed account's recipient id, so a replay legitimately
 * finds that one delivery-log row. Every other module finds nothing.
 *
 * @return list<array<string, int|string>>
 */
function identityAcrossModulesMovedByReplay(AccountMergeReport $report): array
{
    return array_values(array_filter(
        $report->toArray()['moved'],
        static fn (array $line): bool => $line['module'] !== 'messaging',
    ));
}

it('moves registrations, orders, tickets and consents to the surviving account', function (): void {
    Queue::fake();
    $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create(['email' => 'across@mergeacross.test']);

    $registration = Registration::factory()->forRegistrant($closed->getKey())->confirmed()->create();
    $order = Order::factory()->forPayer($closed->getKey())->paid()->create();
    $ticket = Admission::factory()->create(['holder_user_id' => $closed->getKey(), 'buyer_user_id' => $closed->getKey()]);
    $consent = Consent::factory()->create(['subject_id' => $closed->getKey()]);

    $admin = identityAcrossModulesAdmin();

    $this->actingAs($admin)
        ->post("http://admin.mergeacross.test/admin/users/{$survivor->getKey()}/merge", ['email' => 'across@mergeacross.test'])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($closed->refresh()->state)->toBe(AccountState::Merged)
        ->and($registration->refresh()->registrant_user_id)->toBe($survivor->getKey())
        ->and($order->refresh()->payer_user_id)->toBe($survivor->getKey())
        ->and($ticket->refresh()->holder_user_id)->toBe($survivor->getKey())
        ->and($ticket->buyer_user_id)->toBe($survivor->getKey())
        ->and($consent->refresh()->subject_id)->toBe($survivor->getKey());

    expect(identityAcrossModulesMovedByReplay(identityMergeDispatch($survivor->getKey(), $closed->getKey())))->toBe([]);
});

/**
 * R8-D9: every module's conflict rule firing in the same merge. The preview
 * (the console's dry run, rolled back) reports them and changes nothing;
 * the real merge reports the same collisions, resolves each as its module
 * rules, and a second delivery moves nothing more.
 */
it('reports and resolves every collision at once, and previews them without changing anything', function (): void {
    Queue::fake();
    $this->withBrand();
    $survivor = User::factory()->create();
    $closed = User::factory()->create(['email' => 'collide@mergeacross.test']);
    $survivorId = $survivor->getKey();
    $closedId = $closed->getKey();
    $performedBy = User::factory()->create();

    $type = RegistrationType::factory()->create();
    $kept = Registration::factory()->forType($type)->forRegistrant($survivorId)->confirmed()->create();
    $double = Registration::factory()->forType($type)->forRegistrant($closedId)->confirmed()->create(['event_id' => $kept->event_id]);
    WaitlistEntry::factory()->forType($type)->create(['registrant_user_id' => $survivorId]);
    WaitlistEntry::factory()->forType($type)->create(['registrant_user_id' => $closedId]);

    Cart::factory()->forPayer($survivorId)->create();
    $abandoned = Cart::factory()->forPayer($closedId)->create(['expires_at' => now()->addMinutes(15)]);
    $dueBefore = $abandoned->refresh()->expires_at;

    $eventId = (string) Str::ulid();
    EventPresence::factory()->create(['event_id' => $eventId, 'user_id' => $survivorId]);
    $droppedPresence = EventPresence::factory()->create(['event_id' => $eventId, 'user_id' => $closedId]);

    $request = DataSubjectRequest::factory()->create(['subject_id' => $closedId, 'subject_email' => null, 'state' => DataSubjectRequestState::InProgress]);
    $order = Order::factory()->forPayer($closedId)->paid()->create();
    $ticket = Admission::factory()->create(['holder_user_id' => $closedId, 'buyer_user_id' => $closedId]);

    $expectedConflicts = [
        'Open cart on the same brand',
        'Open data-subject request',
        'Presence at an event',
        'Registration for an event both accounts registered for',
        'Waitlist entry for a ticket type both accounts queued for',
    ];
    $conflictNames = static fn ($report): array => collect($report->toArray()['conflicts'])->pluck('what')->sort()->values()->all();

    $preview = app(MergeUserAccounts::class)->preview($survivor, 'collide@mergeacross.test', $performedBy);

    expect($conflictNames($preview))->toBe($expectedConflicts)
        ->and($closed->refresh()->state)->not->toBe(AccountState::Merged)
        ->and($double->refresh()->registrant_user_id)->toBe($closedId)
        ->and(Registration::withoutBrandScope()->where('registrant_user_id', $closedId)->count())->toBe(1)
        ->and(WaitlistEntry::withoutBrandScope()->where('registrant_user_id', $closedId)->count())->toBe(1)
        ->and($abandoned->refresh()->expires_at->equalTo($dueBefore))->toBeTrue()
        ->and(EventPresence::withoutBrandScope()->whereKey($droppedPresence->getKey())->exists())->toBeTrue()
        ->and($order->refresh()->payer_user_id)->toBe($closedId)
        ->and($ticket->refresh()->holder_user_id)->toBe($closedId)
        ->and($ticket->buyer_user_id)->toBe($closedId);

    $report = app(MergeUserAccounts::class)->handle($survivor, 'collide@mergeacross.test', $performedBy);

    expect($conflictNames($report))->toBe($expectedConflicts)
        ->and($closed->refresh()->state)->toBe(AccountState::Merged)
        ->and($double->refresh()->registrant_user_id)->toBe($survivorId)
        ->and(WaitlistEntry::withoutBrandScope()->where('registrant_user_id', $survivorId)->count())->toBe(2)
        ->and($abandoned->refresh()->payer_user_id)->toBe($closedId)
        ->and($abandoned->expires_at->lessThanOrEqualTo(now()))->toBeTrue()
        ->and(EventPresence::withoutBrandScope()->whereKey($droppedPresence->getKey())->exists())->toBeFalse()
        ->and($request->refresh()->subject_id)->toBe($closedId);

    expect(identityAcrossModulesMovedByReplay(identityMergeDispatch($survivorId, $closedId)))->toBe([])
        ->and(Registration::withoutBrandScope()->where('registrant_user_id', $survivorId)->count())->toBe(2);
});
