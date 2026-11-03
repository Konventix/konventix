<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Konventix\Identity\Events\UserRegistered;
use Konventix\Identity\Models\User;
use Konventix\Messaging\Actions\AdvanceNotice;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Models\ChainStage;
use Konventix\Messaging\Models\Notice;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Messaging\Models\NoticeStageRun;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Support\Data\SupportContextData;
use Konventix\Support\Models\SupportRequest;
use Konventix\Support\Notices\RequestNoticeSubject;
use Spatie\Permission\PermissionRegistrar;

/**
 * Helpers more than one file of this module's suite calls. Pest loads every
 * module's `tests/Helpers.php` once per process, which is what makes them
 * exist in every worker of a parallel run — a function declared inside a
 * `*Test.php` file exists only in the process that loaded that file, and
 * the names are process-global across all modules (`.ai/rules/tests.md`).
 * Hence the `support` prefix on every one of them.
 */

/**
 * An account Messaging can actually address.
 *
 * The recipient read model has no factory: rows exist only through
 * `ProjectRecipient`'s projection, so a test that needs `SendMessage` to
 * resolve an address emits the Identity event rather than inserting one.
 */
function supportRecipient(string $brandId): User
{
    $user = User::factory()->create();

    event(new UserRegistered(
        userId: $user->id,
        brandId: $brandId,
        email: $user->email,
        displayName: $user->name,
        username: $user->username,
        locale: $user->locale,
        registeredAt: now()->toIso8601String(),
    ));

    return $user;
}

/**
 * Somebody holding capabilities on one team — a brand for Support's own
 * capabilities, the *operator* for `platform.access-admin`, which is how
 * console roles are teamed in this project (`MaterializeOperatorAdminRole`).
 *
 * @param  list<string>  $permissions
 */
function supportHolder(string $teamId, array $permissions, string $roleName = 'Support Desk'): User
{
    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => $roleName,
        'guard_name' => 'web',
        'brand_id' => $teamId,
    ]);
    $role->givePermissionTo($permissions);

    $user = supportRecipient($teamId);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $teamId,
    ]);

    return $user;
}

/**
 * An operator answering on its own admin host, so a test can reach the
 * console surface of the report channel (ADR-0029, ADR-0063).
 */
function supportOperator(string $adminHost): Operator
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $adminHost])->save();

    return $operator;
}

/**
 * The body the dialog posts (design §6.2/§6.4), with only the parts a test
 * cares about overridden.
 *
 * `context` defaults to the client half that a real browser sends, so a
 * test asserting the trust boundary can override one field of it and say
 * exactly what it means.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function supportSubmission(array $overrides = []): array
{
    return array_replace([
        'categories' => ['function'],
        'message' => 'The pay button does nothing on my phone and then the page reloads.',
        'email' => 'visitor@example.test',
        'contactConsent' => true,
        'context' => array_replace([
            'pageCorrelationId' => '01K5MZ6V4N8YQ2W3J7R9T1X0AB',
            'url' => 'http://localhost/',
            'previousUrl' => 'http://localhost/events',
            'previousCorrelationId' => '01K5MZ6V4N8YQ2W3J7R9T1X0AC',
            'recentVisits' => [],
            'viewport' => ['width' => 390, 'height' => 844, 'dpr' => 3],
            'clientSentAt' => '2026-09-21T10:05:00+00:00',
            'lastClientError' => null,
        ], $overrides['context'] ?? []),
    ], array_diff_key($overrides, ['context' => null]));
}

/**
 * Somebody who can reach the operator console with exactly these Support
 * capabilities.
 *
 * Console roles are teamed on the **operator**, which is what the admin
 * host resolves (ADR-0029, `MaterializeOperatorAdminRole`) — a Support
 * capability granted on a brand is invisible there, which is why the
 * operator key goes in and `platform.access-admin` is always added: without
 * it the route middleware refuses before any capability is consulted.
 *
 * @param  list<string>  $permissions
 */
function supportConsoleUser(
    Operator $operator,
    array $permissions = [
        'support.view-requests',
        'support.triage-requests',
        'support.view-reporter-contact',
    ],
    string $roleName = 'Console Desk',
): User {
    return supportHolder(
        (string) $operator->getKey(),
        ['platform.access-admin', ...$permissions],
        $roleName,
    );
}

/**
 * A context snapshot carrying the two correlation ids and nothing else —
 * what the console's "Find in logs" is built from (design §9.2).
 */
function supportContextWithIds(string $pageId, string $submitId): SupportContextData
{
    $empty = SupportContextData::ofNothing();

    return new SupportContextData(
        pageCorrelationId: $pageId,
        submitCorrelationId: $submitId,
        url: $empty->url,
        route: $empty->route,
        previousUrl: $empty->previousUrl,
        previousCorrelationId: $empty->previousCorrelationId,
        recentVisits: $empty->recentVisits,
        release: $empty->release,
        commit: $empty->commit,
        brand: $empty->brand,
        event: $empty->event,
        userId: $empty->userId,
        locale: $empty->locale,
        timezone: $empty->timezone,
        userAgent: $empty->userAgent,
        viewport: $empty->viewport,
        clientSentAt: $empty->clientSentAt,
        receivedAt: $empty->receivedAt,
        lastClientError: $empty->lastClientError,
    );
}

/**
 * The Messaging sends one template key produced, under `Queue::fake()`.
 *
 * Here rather than in a `*Test.php` file because three files call it, and
 * under `--parallel` a helper declared in a test file exists only in the
 * worker that loaded that file (`.ai/rules/tests.md`). The `support`
 * prefix is the other half of that rule: these names are process-global
 * across every module's suite.
 *
 * @return Collection<int, SendQueuedMessage>
 */
function supportQueuedSends(string $templateKey): Collection
{
    return Queue::pushed(
        SendQueuedMessage::class,
        fn (SendQueuedMessage $job): bool => $job->message->templateKey === $templateKey,
    );
}

/**
 * A configured escalation stage with its members (#464): since #649 AP4 a
 * stage of the operator's chain for Support's notice type on Messaging's
 * chains. Stage 1 defaults to immediate without a pause, later stages to 30
 * minutes with one. Messaging's own helper writes the rows.
 *
 * @param  list<string>  $userIds
 * @param  list<string>  $groupIds
 * @param  list<string>  $roleKeys
 */
function supportEscalationStage(string $operatorId, int $position, array $userIds, ?int $delay = null, ?bool $pause = null, array $groupIds = [], array $roleKeys = []): ChainStage
{
    return messagingChainStage($operatorId, $position, $userIds, $delay, $pause, $groupIds, $roleKeys, type: RequestNoticeSubject::TYPE);
}

/**
 * An escalation group with its members (#495): a notice group on Messaging's
 * chains since #649 AP4.
 *
 * @param  list<string>  $userIds
 */
function supportEscalationGroup(string $operatorId, string $name, array $userIds = []): NoticeGroup
{
    return messagingNoticeGroup($operatorId, $name, $userIds);
}

/**
 * The request's notice on Messaging's chain (#649 AP4), if one was raised.
 */
function supportNotice(SupportRequest $request): ?Notice
{
    return Notice::query()
        ->where('notice_type', RequestNoticeSubject::TYPE)
        ->where('subject_type', RequestNoticeSubject::SUBJECT_TYPE)
        ->where('subject_id', (string) $request->getKey())
        ->first();
}

/**
 * The reached stages of one request — or of every request — what
 * `support_request_escalations` held before #649 AP4.
 *
 * @return Builder<NoticeStageRun>
 */
function supportStageRuns(?SupportRequest $request = null): Builder
{
    return NoticeStageRun::query()->whereHas('notice', fn (Builder $notice) => $notice
        ->where('notice_type', RequestNoticeSubject::TYPE)
        ->when($request !== null, fn (Builder $one) => $one->where('subject_id', (string) $request?->getKey())));
}

/** The highest stage the request's escalation reached; 0 before stage 1. */
function supportEscalationReached(SupportRequest $request): int
{
    return supportNotice($request)->stage_reached ?? 0;
}

/** When the request's next stage is due; null when nothing is pending. */
function supportEscalationClock(SupportRequest $request): ?CarbonImmutable
{
    return supportNotice($request)?->next_stage_at;
}

/**
 * A request's notice in a given state, written directly — what a test that
 * used to set `escalation_stage` / `next_escalation_at` on the request needs.
 */
function supportEscalationNotice(SupportRequest $request, int $stageReached = 0, ?CarbonImmutable $clock = null): Notice
{
    $existing = supportNotice($request);

    if ($existing !== null) {
        $existing->forceFill(['stage_reached' => $stageReached, 'next_stage_at' => $clock])->save();

        return $existing;
    }

    $owner = $request->filed_on_brand_id === null ? null : Brand::query()->whereKey($request->filed_on_brand_id)->value('operator_id');

    return Notice::query()->create([
        'notice_type' => RequestNoticeSubject::TYPE,
        'operator_id' => $owner ?? (string) Brand::query()->oldest('created_at')->value('operator_id'),
        'brand_id' => $request->filed_on_brand_id,
        'subject_type' => RequestNoticeSubject::SUBJECT_TYPE,
        'subject_id' => (string) $request->getKey(),
        'dedupe_key' => RequestNoticeSubject::dedupeKey((string) $request->getKey()),
        'delivery_mode' => 'chain',
        'stage_reached' => $stageReached,
        'next_stage_at' => $clock,
        'payload' => ['reference' => $request->reference()],
    ]);
}

/**
 * The record of one stage having fired for a request: a stage run of its
 * notice (the notice is created when the request has none yet).
 *
 * @param  list<string>  $notified
 * @param  list<string>  $skipped
 */
function supportEscalationRow(SupportRequest $request, int $position, array $notified, array $skipped = []): NoticeStageRun
{
    $notice = supportNotice($request) ?? supportEscalationNotice($request);

    return NoticeStageRun::query()->create([
        'notice_id' => $notice->getKey(),
        'stage_position' => $position,
        'notified_user_ids' => $notified,
        'skipped_user_ids' => $skipped,
        'reached_at' => now(),
    ]);
}

/**
 * The next stage of the request's escalation, now — what
 * `EscalateSupportRequest::handle($request, $n)` did before #649 AP4, as
 * Messaging's tick does it for one notice. Null when nothing was due or
 * allowed (or the request has no notice).
 */
function supportEscalationAdvance(SupportRequest $request): ?NoticeStageRun
{
    $notice = supportNotice($request);

    return $notice === null ? null : app(AdvanceNotice::class)->handle($notice);
}

/**
 * A brand desk: may view and triage requests on that brand's team.
 */
function supportEscalationDesk(string $brandId, string $roleName): User
{
    return supportHolder($brandId, ['support.view-requests', 'support.triage-requests'], $roleName);
}

/**
 * A new holder of a brand's role of that name (the role is reused or created
 * on the brand, with a default key when given), granted these permissions.
 *
 * @param  list<string>  $permissions
 */
function supportRoleMember(string $brandId, string $roleName, array $permissions = ['support.view-requests', 'support.triage-requests'], ?string $defaultKey = null): User
{
    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->firstOrCreate(
        ['name' => $roleName, 'guard_name' => 'web', 'brand_id' => $brandId],
        ['default_key' => $defaultKey],
    );
    $role->givePermissionTo($permissions);

    $user = supportRecipient($brandId);

    DB::table('model_has_roles')->insert([
        'role_id' => $role->id,
        'model_type' => $user->getMorphClass(),
        'model_id' => $user->id,
        'brand_id' => $brandId,
    ]);

    return $user;
}

/**
 * Gives a brand its Messaging timezone (the zone quiet hours and the
 * escalation night pause are counted in).
 */
function supportEscalationTimezone(string $brandId, string $timezone): void
{
    $settings = BrandMailSettings::withoutBrandScope()->where('brand_id', $brandId)->first() ?? new BrandMailSettings;
    $settings->forceFill([
        'brand_id' => $brandId,
        'from_name' => $settings->from_name ?? 'Support test',
        'from_address' => $settings->from_address ?? 'support@example.test',
        'timezone' => $timezone,
    ])->save();
}

/**
 * ADR-0015 denial for a Support Action: a signed-in person who holds nothing
 * is refused by the dispatcher, the refusal is audited as
 * `authorization.denied` carrying the Action's class and capability, and a
 * WARNING `authorization.denied` log record is written (step 1 of 0.27.0).
 * The caller asserts "nothing was written" itself.
 *
 * For an Action that declares `Capability::Authenticated` the refusal comes
 * from its row rule instead, so the caller passes arguments the fresh person
 * does not own.
 */
function supportAssertDenied(string $action, mixed ...$arguments): void
{
    Log::spy();

    $user = User::factory()->create();
    test()->actingAs($user);

    expect(fn () => app(ActionDispatcher::class)->dispatch($action, ...$arguments))->toThrow(AuthorizationDenied::class);

    $audit = DB::table('audit_log_entries')
        ->where('action', 'authorization.denied')
        ->where('actor_id', (string) $user->getKey())
        ->get()
        ->first(fn (object $row): bool => (json_decode((string) $row->context, true)['action'] ?? null) === $action);

    expect($audit)->not->toBeNull()
        ->and($audit->actor_type)->toBe('user')
        ->and(json_decode((string) $audit->context, true)['capability'])->toBe($action::capability()->value);

    assertAuthorizationDeniedLogged($action);
}

/**
 * What the console middleware does for a request, for a test that dispatches
 * without making one: the permission team (the operator for an operator user,
 * the brand for a brand user), the person signed in, the console scope
 * resolved and — for a brand user — narrowed to the brand they work in.
 */
function supportSignIn(Operator $operator, User $user, ?string $activeBrandId = null): void
{
    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($activeBrandId ?? (string) $operator->getKey());
    $registrar->forgetCachedPermissions();

    test()->actingAs($user->fresh());

    $scope = app(ConsoleScope::class);
    $scope->resolve($operator, $user);

    if ($activeBrandId !== null) {
        $scope->activate($activeBrandId);
    }
}

/*
| The escalation's rollback copy (#649 AP4): 0.36's `support_escalation_*`
| tables and `support_request_escalations` stay until 0.38.0 and are written
| only by the data migration's source data, the account merge and the GDPR
| erasure. These helpers write them as 0.36 did, with the query builder.
*/

/**
 * A 0.36 escalation stage with its members, groups and roles; answers its id.
 *
 * @param  list<string>  $userIds
 * @param  list<string>  $groupIds
 * @param  list<string>  $roleKeys
 */
function supportLegacyStage(string $operatorId, int $position, array $userIds, int $delay = 0, bool $pause = false, array $groupIds = [], array $roleKeys = []): string
{
    $id = (string) Str::ulid();
    DB::table('support_escalation_stages')->insert([
        'id' => $id, 'operator_id' => $operatorId, 'position' => $position,
        'delay_minutes' => $delay, 'pause_at_night' => $pause, 'created_at' => now(), 'updated_at' => now(),
    ]);

    foreach ($userIds as $userId) {
        DB::table('support_escalation_stage_members')->insert(['stage_id' => $id, 'user_id' => $userId]);
    }

    foreach ($groupIds as $groupId) {
        DB::table('support_escalation_stage_groups')->insert(['stage_id' => $id, 'group_id' => $groupId]);
    }

    foreach ($roleKeys as $roleKey) {
        DB::table('support_escalation_stage_roles')->insert(['stage_id' => $id, 'role_key' => $roleKey]);
    }

    return $id;
}

/**
 * A 0.36 escalation group with its members; answers its id.
 *
 * @param  list<string>  $userIds
 */
function supportLegacyGroup(string $operatorId, string $name, array $userIds = []): string
{
    $id = (string) Str::ulid();
    DB::table('support_escalation_groups')->insert(['id' => $id, 'operator_id' => $operatorId, 'name' => $name, 'created_at' => now(), 'updated_at' => now()]);

    foreach ($userIds as $userId) {
        DB::table('support_escalation_group_members')->insert(['group_id' => $id, 'user_id' => $userId]);
    }

    return $id;
}

/**
 * A 0.36 record of one stage having fired for a request; answers its id.
 *
 * @param  list<string>  $notified
 * @param  list<string>  $skipped
 */
function supportLegacyEscalation(SupportRequest $request, int $position, array $notified, array $skipped = [], ?CarbonImmutable $at = null): string
{
    $id = (string) Str::ulid();
    DB::table('support_request_escalations')->insert([
        'id' => $id, 'support_request_id' => (string) $request->getKey(), 'stage_position' => $position,
        'notified_user_ids' => json_encode($notified), 'skipped_user_ids' => json_encode($skipped),
        'escalated_at' => $at ?? now(),
    ]);

    return $id;
}

/**
 * The id lists of one 0.36 escalation row.
 *
 * @return array{notified: list<string>, skipped: list<string>}
 */
function supportLegacyEscalationLists(string $id): array
{
    $row = DB::table('support_request_escalations')->where('id', $id)->first();

    return [
        'notified' => json_decode((string) $row?->notified_user_ids, true),
        'skipped' => json_decode((string) $row?->skipped_user_ids, true),
    ];
}
