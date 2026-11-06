<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Events\UserDeletionCompleted;
use Konventix\Compliance\Gdpr\GdprHandlerRegistry;
use Konventix\Compliance\Jobs\RunSubjectDeletion;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Konventix\Identity\Enums\AccountState;
use Konventix\Identity\Events\UserProfileUpdated;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Registration\Models\Registrant;

/**
 * #700: a restored database holds people who had been erased. The command
 * re-runs the handlers of fulfilled deletion requests and leaves the requests
 * themselves, their per-module responses, the mail queue and the event
 * stream exactly as they were.
 *
 * Helpers prefixed `reapplyCase*` — Pest helpers are process-global.
 */

/** @return array{0: User, 1: DataSubjectRequest} an erased person, as a fulfilled request records it */
function reapplyCaseErased(DeletionMode $mode = DeletionMode::Anonymize): array
{
    $user = User::factory()->create(['name' => 'Erika Realname', 'email' => 'erika.reapply@example.test', 'username' => 'erika-reapply']);

    event(new UserProfileUpdated(
        userId: (string) $user->getKey(),
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        tagline: null,
        statusEmoji: null,
        socialLinks: [],
        visibility: 'internal',
        listedInAttendees: true,
        locale: 'en',
        updatedAt: now()->toIso8601String(),
    ));

    $request = DataSubjectRequest::create([
        'subject_id' => $user->getKey(),
        'type' => DataSubjectRequestType::Deletion,
        'mode' => $mode,
        'deadline_at' => now()->addDays(30),
    ]);

    (new RunSubjectDeletion($request->getKey()))
        ->handle(app(GdprHandlerRegistry::class), app(ActionDispatcher::class));

    return [$user, $request->refresh()];
}

/** What a restore from before the deletion does to the person. */
function reapplyCaseRestore(User $user): void
{
    User::query()->whereKey($user->getKey())->update([
        'name' => 'Erika Realname',
        'email' => 'erika.reapply@example.test',
        'username' => 'erika-reapply',
        'state' => AccountState::Active->value,
    ]);

    Registrant::query()->whereKey($user->getKey())->update([
        'display_name' => 'Erika Realname',
        'email' => 'erika.reapply@example.test',
        'username' => 'erika-reapply',
        'listed' => true,
    ]);
}

it('erases a restored person again without touching the request, the responses, the mail or the events', function (DeletionMode $mode): void {
    $this->withBrand();
    [$user, $request] = reapplyCaseErased($mode);
    reapplyCaseRestore($user);

    $before = $request->only(['state', 'closed_at', 'updated_at', 'mode']);
    $responses = DataSubjectRequestResponse::query()->orderBy('module')->get(['module', 'state', 'responded_at', 'updated_at'])->toArray();
    $messages = MessageRecord::withoutBrandScope()->count();
    $completed = 0;
    Event::listen(UserDeletionCompleted::class, function () use (&$completed): void {
        $completed++;
    });

    $this->travel(2)->days();

    $this->artisan('compliance:reapply-deletions', ['--since' => '2000-01-01'])->assertSuccessful();

    expect(User::query()->findOrFail($user->getKey())->state)->toBe(AccountState::Anonymized)
        ->and(User::query()->findOrFail($user->getKey())->name)->toBe('Deleted account')
        ->and(Registrant::query()->findOrFail((string) $user->getKey())->only(['display_name', 'listed']))
        ->toBe(['display_name' => 'Deleted account', 'listed' => false]);

    $request->refresh();

    expect($request->only(['state', 'closed_at', 'updated_at', 'mode']))->toEqual($before)
        ->and($request->state)->toBe(DataSubjectRequestState::Fulfilled)
        ->and(DataSubjectRequestResponse::query()->orderBy('module')->get(['module', 'state', 'responded_at', 'updated_at'])->toArray())->toEqual($responses)
        ->and(MessageRecord::withoutBrandScope()->count())->toBe($messages)
        ->and($completed)->toBe(0);
})->with([DeletionMode::Anonymize, DeletionMode::Erase]);

it('changes nothing on a dry run, and runs nothing for a request closed before the date', function (): void {
    $this->withBrand();
    [$user, $request] = reapplyCaseErased();
    reapplyCaseRestore($user);

    $this->artisan('compliance:reapply-deletions', ['--since' => '2000-01-01', '--dry-run' => true])
        ->expectsOutputToContain("would re-run {$request->getKey()}")
        ->assertSuccessful();

    expect(User::query()->findOrFail($user->getKey())->name)->toBe('Erika Realname');

    $this->artisan('compliance:reapply-deletions', ['--since' => now()->addDay()->toDateString()])->assertSuccessful();

    expect(User::query()->findOrFail($user->getKey())->name)->toBe('Erika Realname');
});

it('skips requests that are not fulfilled deletions', function (): void {
    $this->withBrand();
    [$user, $request] = reapplyCaseErased();
    reapplyCaseRestore($user);

    $request->forceFill(['state' => DataSubjectRequestState::InProgress])->save();

    $this->artisan('compliance:reapply-deletions', ['--since' => '2000-01-01'])->assertSuccessful();

    expect(User::query()->findOrFail($user->getKey())->name)->toBe('Erika Realname');
});

it('wants a readable date', function (): void {
    $this->artisan('compliance:reapply-deletions')->assertExitCode(2);
    $this->artisan('compliance:reapply-deletions', ['--since' => 'not a date'])->assertExitCode(2);
});
