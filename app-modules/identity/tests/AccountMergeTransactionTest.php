<?php

declare(strict_types=1);

use Illuminate\Database\UniqueConstraintViolationException;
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
use Konventix\Identity\Models\Passkey;
use Konventix\Identity\Models\Session;
use Konventix\Identity\Models\SocialIdentity;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\CacheSessionIndex;
use Konventix\Identity\Sessions\RedisSessionIndexRepository;
use Konventix\Identity\Sessions\SessionRepository;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Platform\Accounts\AccountMergeReport;
use Konventix\Platform\Accounts\AfterMergeCommit;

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

/**
 * Index one session for a user on the cache-backed `SessionIndex` the redis
 * driver's repository reads (the array store in tests), and bind that
 * repository so the merge reaches it.
 */
function identityMergeIndexSession(string $id, User $user): void
{
    app(CacheSessionIndex::class)->record($id, (string) $user->getKey(), [
        'user_id' => (string) $user->getKey(),
        'ip_address' => '10.0.0.1',
        'user_agent' => 'Test Browser',
        'last_activity' => now()->getTimestamp(),
    ], 7200);
}

function identityMergeUseIndexedSessions(): void
{
    app()->bind(SessionRepository::class, fn (): SessionRepository => new RedisSessionIndexRepository(app(CacheSessionIndex::class)));
}

it('ends every session of the closed account and its remember-me token, and leaves the survivor\'s alone', function (): void {
    Queue::fake();
    identityMergeUseIndexedSessions();
    [$survivor, $closed, $admin] = identityMergePair();
    $closed->forceFill(['remember_token' => 'remember-me-of-the-closed-account'])->save();
    identityMergeIndexSession('closed-phone', $closed);
    identityMergeIndexSession('closed-laptop', $closed);
    identityMergeIndexSession('survivor-phone', $survivor);

    app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    $index = app(CacheSessionIndex::class);

    expect($index->sessionIdsFor((string) $closed->getKey()))->toBe([])
        ->and($index->meta('closed-phone'))->toBeNull()
        ->and($index->sessionIdsFor((string) $survivor->getKey()))->toBe(['survivor-phone'])
        ->and($closed->refresh()->remember_token)->toBeNull();
});

it('ends the closed account\'s database sessions too', function (): void {
    Queue::fake();
    config()->set('session.driver', 'database');
    [$survivor, $closed, $admin] = identityMergePair();

    foreach ([['closed-row', $closed], ['survivor-row', $survivor]] as [$id, $owner]) {
        Session::updateOrCreate(['id' => $id], [
            'user_id' => $owner->getKey(),
            'ip_address' => '10.0.0.1',
            'user_agent' => 'Test Browser',
            'payload' => base64_encode(serialize([])),
            'last_activity' => now()->timestamp,
        ]);
    }

    app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    expect(Session::query()->whereKey('closed-row')->exists())->toBeFalse()
        ->and(Session::query()->whereKey('survivor-row')->exists())->toBeTrue();
});

it('leaves the closed account\'s sessions and remember-me token alone in a preview', function (): void {
    Queue::fake();
    identityMergeUseIndexedSessions();
    [$survivor, $closed, $admin] = identityMergePair();
    $closed->forceFill(['remember_token' => 'remember-me-of-the-closed-account'])->save();
    identityMergeIndexSession('closed-phone', $closed);

    app(MergeUserAccounts::class)->preview($survivor, 'closed@mergetx.test', $admin);

    expect(app(CacheSessionIndex::class)->sessionIdsFor((string) $closed->getKey()))->toBe(['closed-phone'])
        ->and($closed->refresh()->remember_token)->toBe('remember-me-of-the-closed-account');
});

it('moves the closed account\'s passkeys to the survivor and reports them', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    $keptOne = Passkey::factory()->for($survivor)->create();
    $movingOne = Passkey::factory()->for($closed)->create();
    $movingTwo = Passkey::factory()->for($closed)->create();

    $report = app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    expect($movingOne->refresh()->user_id)->toBe($survivor->getKey())
        ->and($movingTwo->refresh()->user_id)->toBe($survivor->getKey())
        ->and($keptOne->refresh()->user_id)->toBe($survivor->getKey())
        ->and($report->toArray()['moved'])->toContain(['module' => 'identity', 'what' => 'Passkeys', 'count' => 2]);
});

it('previews the passkeys it would move and leaves them in place', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    $passkey = Passkey::factory()->for($closed)->create();

    $report = app(MergeUserAccounts::class)->preview($survivor, 'closed@mergetx.test', $admin);

    expect($report->toArray()['moved'])->toContain(['module' => 'identity', 'what' => 'Passkeys', 'count' => 1])
        ->and($passkey->refresh()->user_id)->toBe($closed->getKey());
});

it('keeps a committed merge when an after-commit callback throws, and still runs the others and the receipts', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    $ran = [];
    Event::listen(AccountsMerged::class, function () use (&$ran): void {
        AfterMergeCommit::run(function () use (&$ran): void {
            $ran[] = 'first';

            throw new RuntimeException('redis blipped');
        });
        AfterMergeCommit::run(function () use (&$ran): void {
            $ran[] = 'second';
        });
    });

    $report = app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    expect($report)->toBeInstanceOf(AccountMergeReport::class)
        ->and($ran)->toBe(['first', 'second'])
        ->and($closed->refresh()->state)->toBe(AccountState::Merged);

    Queue::assertPushed(
        SendQueuedMessage::class,
        fn ($job): bool => $job->message->templateKey === 'identity.account-merged-survivor',
    );
});

it('does not run an after-commit callback in a preview', function (): void {
    Queue::fake();
    [$survivor, , $admin] = identityMergePair();
    $ran = false;
    Event::listen(AccountsMerged::class, function () use (&$ran): void {
        AfterMergeCommit::run(function () use (&$ran): void {
            $ran = true;
        });
    });

    app(MergeUserAccounts::class)->preview($survivor, 'closed@mergetx.test', $admin);

    expect($ran)->toBeFalse();
});

/**
 * #432: a concurrent write for the survivor can hit a unique index between
 * a listener's conflict check and its update. On PostgreSQL that poisons the
 * transaction, so the merge is retried once from the top, and a second
 * failure ends in a readable error and an audit entry instead of a 500.
 */
function identityMergeUniqueViolation(): UniqueConstraintViolationException
{
    return new UniqueConstraintViolationException('pgsql', 'insert into x', [], new RuntimeException('duplicate key value'));
}

it('retries the merge once when a concurrent write hits a unique index', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    $attempts = 0;
    Event::listen(AccountsMerged::class, function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw identityMergeUniqueViolation();
        }
    });

    app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);

    expect($attempts)->toBe(2)
        ->and($closed->refresh()->state)->toBe(AccountState::Merged)
        ->and($survivor->socialIdentities()->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'identity.accounts.merged')->count())->toBe(1)
        ->and(AuditLogEntry::query()->where('action', 'identity.accounts.merge-aborted')->exists())->toBeFalse();
});

it('aborts with a readable error and an audit entry when the retry hits the unique index too', function (): void {
    Queue::fake();
    [$survivor, $closed, $admin] = identityMergePair();
    $attempts = 0;
    Event::listen(AccountsMerged::class, function () use (&$attempts): void {
        $attempts++;

        throw identityMergeUniqueViolation();
    });

    try {
        app(MergeUserAccounts::class)->handle($survivor, 'closed@mergetx.test', $admin);
        $this->fail('The merge should have been refused.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKey('email');
    }

    $entry = AuditLogEntry::query()->where('action', 'identity.accounts.merge-aborted')->sole();

    expect($attempts)->toBe(2)
        ->and($closed->refresh()->state)->toBe(AccountState::Active)
        ->and($closed->socialIdentities()->count())->toBe(1)
        ->and($entry->subject_id)->toBe($survivor->getKey())
        ->and($entry->actor_user_id)->toBe($admin->getKey())
        ->and($entry->context)->toBe(['merged_user_id' => $closed->getKey(), 'reason' => 'unique_violation'])
        ->and(AuditLogEntry::query()->where('action', 'identity.accounts.merged')->exists())->toBeFalse()
        ->and(identityMergeBindingIsReleased(null))->toBeTrue();

    Queue::assertNothingPushed();
});

it('turns a unique violation in a preview into the same readable error', function (): void {
    Queue::fake();
    [$survivor, , $admin] = identityMergePair();
    Event::listen(AccountsMerged::class, fn () => throw identityMergeUniqueViolation());

    expect(fn () => app(MergeUserAccounts::class)->preview($survivor, 'closed@mergetx.test', $admin))
        ->toThrow(ValidationException::class);
});
