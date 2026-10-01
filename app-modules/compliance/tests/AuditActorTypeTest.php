<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\ComplianceGdprHandler;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorContext;
use Konventix\Platform\Events\ActionAuthorizationDenied;
use Konventix\Platform\Events\OperatorApiSwitched;

it('records the ambient system actor when the entry names none', function (): void {
    app(ActorContext::class)->runAs(Actor::system('eventula-import'), function (): void {
        app(AuditRecorder::class)->record('test.happened');
    });

    $entry = AuditLogEntry::query()->where('action', 'test.happened')->sole();

    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('eventula-import')
        ->and($entry->actor_user_id)->toBeNull();
});

it('keeps recording a signed-in user exactly as before', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    app(AuditRecorder::class)->record('test.user');

    $entry = AuditLogEntry::query()->where('action', 'test.user')->sole();

    expect($entry->actor_type)->toBe('user')
        ->and($entry->actor_user_id)->toBe((string) $user->getKey())
        ->and($entry->actor_id)->toBe((string) $user->getKey());
});

it('keeps an explicit actorUserId over the ambient actor', function (): void {
    $user = User::factory()->create();

    app(ActorContext::class)->runAs(Actor::system('x'), function () use ($user): void {
        app(AuditRecorder::class)->record('test.explicit', actorUserId: (string) $user->getKey());
    });

    $entry = AuditLogEntry::query()->where('action', 'test.explicit')->sole();

    expect($entry->actor_type)->toBe('user')->and($entry->actor_user_id)->toBe((string) $user->getKey());
});

it('records a dispatcher denial with its actor', function (): void {
    event(new ActionAuthorizationDenied(
        actionClass: 'Some\\Action',
        capability: 'platform.manage-brands',
        actorType: 'system',
        actorId: 'probe',
        subjectId: null,
        brandId: null,
    ));

    $entry = AuditLogEntry::query()->where('action', 'authorization.denied')->sole();

    expect($entry->actor_type)->toBe('system')
        ->and($entry->actor_id)->toBe('probe')
        ->and($entry->context['capability'])->toBe('platform.manage-brands');
});

it('nulls the issuer reference on a token actor entry when the issuer is erased', function (): void {
    $issuer = (string) Str::ulid();
    $other = (string) Str::ulid();

    AuditLogEntry::factory()->create(['action' => 'a.mine', 'actor_type' => 'api_token', 'actor_id' => 'tok', 'on_behalf_of_user_id' => $issuer]);
    AuditLogEntry::factory()->create(['action' => 'a.other', 'actor_type' => 'api_token', 'actor_id' => 'tok', 'on_behalf_of_user_id' => $other]);

    (new ComplianceGdprHandler)->delete(SubjectRef::forUser($issuer), DeletionMode::Erase);

    expect(AuditLogEntry::query()->where('action', 'a.mine')->sole()->on_behalf_of_user_id)->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'a.other')->sole()->on_behalf_of_user_id)->toBe($other);
});

it('audits the operator API switch', function (): void {
    $operator = (string) Str::ulid();

    event(new OperatorApiSwitched(operatorId: $operator, enabled: false, actorUserId: null));

    $entry = AuditLogEntry::query()->where('action', 'platform.api.disabled')->sole();

    expect($entry->subject_id)->toBe($operator);
});
