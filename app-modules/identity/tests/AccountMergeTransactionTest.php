<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Actions\MergeUserAccounts;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\AccountsMerged;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Platform\Accounts\AccountMergeReport;

/**
 * The scoped binding is released once a merge is over: what the container
 * hands out next is a fresh, empty report, not the one just returned.
 */
function identityMergeBindingIsReleased(?AccountMergeReport $last): bool
{
    $next = app(AccountMergeReport::class);

    return $next !== $last && $next->toArray() === ['moved' => [], 'conflicts' => []] && ! $next->isDryRun();
}

/**
 * #285: the merge transaction around `AccountsMerged` — what the report
 * collects, that a preview leaves nothing behind, and that one failing
 * listener rolls the whole merge back. A fixture listener stands in for the
 * modules, so this file pins Identity's part alone.
 */
function identityMergePair(): array
{
    $survivor = User::factory()->create(['email' => 'kept@mergetx.test']);
    $closed = User::factory()->create(['email' => 'closed@mergetx.test']);
    SocialIdentity::factory()->for($closed)->create(['provider' => 'steam', 'provider_user_id' => '76561198000000901']);

    return [$survivor, $closed, User::factory()->create()];
}

it('collects what the listeners report and returns it after the merge', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    Event::listen(AccountsMerged::class, fn () => app(AccountMergeReport::class)->record('fixture', 'Things', 2));

    $report = app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    expect($report->isDryRun())->toBeFalse()
        ->and($report->toArray()['moved'])->toContain(['module' => 'fixture', 'what' => 'Things', 'count' => 2])
        ->and($closed->refresh()->state)->toBe(AccountState::Merged)
        ->and(identityMergeBindingIsReleased($report))->toBeTrue();
});

it('previews a merge without changing anything or sending mail', function (): void {
    Queue::fake();
    Mail::fake();
    Notification::fake();
    $messagesBefore = DB::table('messaging_messages')->count();
    [$survivor, $closed, $admin] = identityMergePair();
    Event::listen(AccountsMerged::class, function (): void {
        $report = app(AccountMergeReport::class);
        $report->record('fixture', 'Things', $report->isDryRun() ? 5 : 0);
    });

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@mergetx.test', $admin);

    expect($report->isDryRun())->toBeTrue()
        ->and($report->toArray()['moved'])->toBe([['module' => 'fixture', 'what' => 'Things', 'count' => 5]])
        ->and($closed->refresh()->state)->toBe(AccountState::Active)
        ->and($closed->socialIdentities()->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'identity.accounts.merged')->exists())->toBeFalse()
        ->and(DB::table('messaging_messages')->count())->toBe($messagesBefore)
        ->and(identityMergeBindingIsReleased($report))->toBeTrue();

    Queue::assertNothingPushed();
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
    Notification::assertNothingSent();
});

it('refuses a preview the same way it refuses a merge', function (): void {
    [$survivor, , $admin] = identityMergePair();

    app(MergeUserAccounts::class)->preview($survivor, 'nobody@mergetx.test', $admin);
})->throws(ValidationException::class);

it('rolls the whole merge back when one listener throws', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    Event::listen(AccountsMerged::class, fn () => throw new RuntimeException('a module could not move its rows'));

    expect(fn () => app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin))
        ->toThrow(RuntimeException::class, 'a module could not move its rows');

    expect($closed->refresh()->state)->toBe(AccountState::Active)
        ->and($closed->merged_into_user_id)->toBeNull()
        ->and($closed->socialIdentities()->count())->toBe(1)
        ->and($survivor->socialIdentities()->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'identity.accounts.merged')->exists())->toBeFalse()
        ->and(identityMergeBindingIsReleased(null))->toBeTrue();

    Queue::assertNothingPushed();
});

it('audits the merge with the report counts and no ids of other people', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    Event::listen(AccountsMerged::class, function (): void {
        app(AccountMergeReport::class)->record('fixture', 'Brand memberships', 3);
        app(AccountMergeReport::class)->conflict('fixture', 'Presence at an event', 'Kept.');
    });

    app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    $entry = AuditLogEntry::query()->where('action', 'identity.accounts.merged')->sole();

    expect($entry->subject_id)->toBe($survivor->getKey())
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        ->and($entry->context)->toBe([
            'merged_user_id' => $closed->getKey(),
            'conflicts' => 1,
            'moved.fixture.brand_memberships' => 3,
        ]);
});

it('sums two labels that slug to the same audit key instead of overwriting one', function (): void {
    Queue::fake();
    [$survivor, , $admin] = identityMergePair();
    Event::listen(AccountsMerged::class, function (): void {
        app(AccountMergeReport::class)->record('fixture', 'Chat lines', 3);
        app(AccountMergeReport::class)->record('fixture', 'Chat-lines', 4);
    });

    app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    $entry = AuditLogEntry::query()->where('action', 'identity.accounts.merged')->sole();

    expect($entry->context['moved.fixture.chat_lines'])->toBe(7);
});
