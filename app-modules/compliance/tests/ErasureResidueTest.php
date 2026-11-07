<?php

declare(strict_types=1);

use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Jobs\RunSubjectDeletion;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Identity\Models\Session;
use Konventix\Identity\Models\User;
use Konventix\Identity\Sessions\CacheSessionIndex;
use Konventix\Identity\Sessions\SessionIndex;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * #701: what is left of an account after every GDPR handler has run. Same
 * approach as the registration module's `ErasureAcrossHandlersTest`: run the
 * whole registry through `RunSubjectDeletion`, then look for the person.
 *
 * Helpers prefixed `erasureResidue*` — Pest helpers are process-global.
 */
function erasureResidueRun(User $user, DeletionMode $mode): void
{
    $request = DataSubjectRequest::create([
        'subject_id' => $user->getKey(),
        'type' => DataSubjectRequestType::Deletion,
        'mode' => $mode,
        'deadline_at' => now()->addDays(30),
    ]);

    (new RunSubjectDeletion($request->getKey()))
        ->handle(app(GdprHandlerRegistry::class), app(ActionDispatcher::class));
}

it('leaves neither address of an operator email change in the audit trail', function (DeletionMode $mode): void {
    $user = User::factory()->create(['email' => 'new.address@example.test']);
    $other = User::factory()->create();

    AuditLogEntry::factory()->create([
        'action' => 'identity.email.changed-by-operator',
        'subject_id' => (string) $user->getKey(),
        'context' => ['old_email' => 'old.address@example.test', 'new_email' => 'new.address@example.test', 'marked_verified' => true],
    ]);
    $strangers = AuditLogEntry::factory()->create([
        'action' => 'identity.email.changed-by-operator',
        'subject_id' => (string) $other->getKey(),
        'context' => ['old_email' => 'keep.old@example.test', 'new_email' => 'keep.new@example.test', 'marked_verified' => false],
    ]);

    erasureResidueRun($user, $mode);

    $entry = AuditLogEntry::query()->where('subject_id', (string) $user->getKey())->where('action', 'identity.email.changed-by-operator')->sole();

    expect(json_encode($entry->context))->not->toContain('address@example.test')
        ->and($entry->context['marked_verified'])->toBeTrue()
        ->and($strangers->fresh()->context['old_email'])->toBe('keep.old@example.test');
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

it('revokes the database sessions of an erased account', function (): void {
    config(['session.driver' => 'database']);
    $user = User::factory()->create();

    Session::updateOrCreate(['id' => 'erased-db-session'], [
        'user_id' => $user->getKey(),
        'ip_address' => '10.0.0.1',
        'user_agent' => 'Test',
        'payload' => base64_encode(serialize([])),
        'last_activity' => now()->timestamp,
    ]);

    erasureResidueRun($user, DeletionMode::Anonymize);

    expect(Session::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('revokes the indexed redis sessions of an erased account', function (): void {
    config(['session.driver' => 'redis']);
    app()->bind(SessionIndex::class, fn () => app(CacheSessionIndex::class));
    $user = User::factory()->create();
    $index = app(CacheSessionIndex::class);

    $index->record('erased-redis-session', (string) $user->getKey(), [
        'user_id' => (string) $user->getKey(),
        'ip_address' => '10.0.0.1',
        'user_agent' => 'Test',
        'last_activity' => now()->timestamp,
    ], 3600);

    erasureResidueRun($user, DeletionMode::Anonymize);

    expect($index->sessionIdsFor((string) $user->getKey()))->toBe([])
        ->and($index->meta('erased-redis-session'))->toBeNull();
});
