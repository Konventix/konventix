<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Messaging\Actions\DeleteNoticeGroup;
use Konventix\Messaging\Actions\SaveNoticeChain;
use Konventix\Messaging\Actions\UpdateNoticeGroup;
use Konventix\Messaging\Enums\Permission;
use Konventix\Messaging\Models\NoticeGroup;
use Konventix\Messaging\Notices\NoticeDelivery;
use Konventix\Messaging\Notices\NoticeTypeRegistry;
use Konventix\Messaging\Queries\NoticeChainSettingsQuery;
use Konventix\Messaging\Queries\NoticeGroupsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Exceptions\AuthorizationDenied;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;
use Konventix\Platform\Operators\OperatorContext;

/*
 * Notifications → Chains (#649 AP3): Support's escalation settings and group
 * suites (EscalationSettingsAdminTest, EscalationGroupsAdminTest) ported to
 * the generic page, plus the type picker, the delivery mode, the brand
 * filter and the on-call target. The pretend module is
 * `messagingNoticeFixtures()`; its subjects are visible to holders of
 * `messaging.view-message-log` on the brand.
 */

beforeEach(function (): void {
    messagingNoticeFixtures();
    $this->operator = Operator::factory()->create();
    $this->operator->forceFill(['admin_host' => 'admin.chains.test'])->save();
    app(OperatorContext::class)->set($this->operator);
    $this->brand = Brand::factory()->for($this->operator)->create(['name' => 'Sxlan']);
    $this->url = 'http://admin.chains.test/admin/notifications/chains';
    $this->groupsUrl = 'http://admin.chains.test/admin/notifications/groups';
    $this->manager = messagingNoticeHolder($this->operator->getKey(), ['platform.access-admin', Permission::ManageNoticeChains->value], 'Chain Manager');
    $this->a = messagingNoticeDesk($this->brand->id, 'Desk A');
    $this->b = messagingNoticeDesk($this->brand->id, 'Desk B');
});

/**
 * @param  list<array<string, mixed>>  $stages
 * @return array{delivery: string, stages: list<array<string, mixed>>}
 */
function messagingChainPayload(array $stages, string $delivery = 'chain'): array
{
    return ['delivery' => $delivery, 'stages' => $stages];
}

it('answers 403 without the permission, on every route', function (): void {
    $plain = messagingNoticeHolder($this->operator->getKey(), ['platform.access-admin', 'messaging.view-message-log'], 'Plain console');
    $group = messagingNoticeGroup($this->operator->getKey(), 'G');

    $this->actingAs($plain)->get($this->url)->assertForbidden();
    $this->actingAs($plain)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([]))->assertForbidden();
    $this->actingAs($plain)->getJson($this->url.'/members?q=abc')->assertForbidden();
    $this->actingAs($plain)->postJson($this->groupsUrl, ['name' => 'X', 'userIds' => []])->assertForbidden();
    $this->actingAs($plain)->putJson($this->groupsUrl.'/'.$group->id, ['name' => 'X', 'userIds' => []])->assertForbidden();
    $this->actingAs($plain)->deleteJson($this->groupsUrl.'/'.$group->id)->assertForbidden();
});

it('logs the refusal on the save and the member search', function (string $verb, string $path, array $payload): void {
    Log::spy();
    $plain = messagingNoticeHolder($this->operator->getKey(), ['platform.access-admin'], 'Plain console');

    $this->actingAs($plain)->{$verb}($this->url.$path, $payload)->assertForbidden();

    assertAuthorizationDeniedLogged(NoticeChainSettingsQuery::class);
})->with([
    'save' => ['putJson', '/messaging-test.incident', ['delivery' => 'chain', 'stages' => []]],
    'members' => ['getJson', '/members?q=abc', []],
]);

it('lists the types, picks the first and shows its default chain in words', function (): void {
    // The real modules' types (Support's since #649 AP4) are listed too;
    // the pretend module's keep their order among them, by label.
    $this->actingAs($this->manager)->get($this->url)->assertInertia(fn (AssertableInertia $page) => $page
        ->component('admin/notifications/chains/Index')
        ->where('types', fn ($types): bool => collect($types)->pluck('key')->filter(fn (string $key): bool => str_starts_with($key, 'messaging-test.'))->values()->all() === ['messaging-test.plain-digest', 'messaging-test.digest', 'messaging-test.incident'])
        ->where('type', fn (string $type): bool => $type === collect(app(NoticeTypeRegistry::class)->all())->keys()->first()));

    $this->actingAs($this->manager)->get($this->url.'?type=messaging-test.plain-digest')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('type', 'messaging-test.plain-digest')
        ->where('delivery', NoticeDelivery::DailySummary->value)
        ->where('stages', [])
        ->where('limits.maxStages', 10)
        ->where('limits.firstMinDelay', 0));

    $this->actingAs($this->manager)->get($this->url.'?type=messaging-test.incident')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('type', 'messaging-test.incident')
        ->where('delivery', 'chain')
        ->where('defaultStages.0.delayMinutes', 0)
        ->where('defaultStages.0.targets', ['The console’s admins'])
        ->where('defaultStages.1.delayMinutes', 240)
        ->where('defaultStages.1.pauseAtNight', true)
        ->where('defaultStages.1.brandOnly', true)
        ->where('defaultStages.1.targets', ['Holders of messaging.view-message-log on the brand']));
});

it('lists the stages with names, brand filter, on call and the per-brand access warning', function (): void {
    $blind = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Blind');
    messagingChainStage($this->operator->getKey(), 1, [$this->a->id]);
    messagingChainStage($this->operator->getKey(), 2, [$blind->id, $ghost = (string) Str::ulid()], delay: 30, brandIds: [$this->brand->id], onCall: true);

    $this->actingAs($this->manager)->get($this->url.'?type=messaging-test.incident')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('stages.0.members.0.name', $this->a->name)
        ->where('stages.0.members.0.username', $this->a->username)
        ->where('stages.0.members.0.lacksAccess', fn ($lacks): bool => ! in_array('Sxlan', collect($lacks)->all(), true))
        ->where('stages.0.brandIds', null)
        ->where('stages.1.delayMinutes', 30)
        ->where('stages.1.brandIds', [$this->brand->id])
        ->where('stages.1.includesOnCall', true)
        ->where('stages.1.members', fn ($members): bool => collect($members)->contains(
            fn ($m): bool => $m['id'] === $blind->id && in_array('Sxlan', $m['lacksAccess'], true),
        ))
        ->where('stages.1.members', fn ($members): bool => collect($members)->contains(
            fn ($m): bool => $m['id'] === $ghost && $m['name'] === null,
        ))
        ->where('types', fn ($types): bool => collect($types)->firstWhere('key', 'messaging-test.incident')['configured'] === true));
});

it('saves a chain as a whole with its delivery mode, keeps stage one\'s delay and night pause, and audits it', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->b->id]);
    // Another type's chain is not touched.
    messagingChainStage($this->operator->getKey(), 1, [$this->b->id], type: 'messaging-test.digest');

    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 99, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 30, 'pauseAtNight' => true, 'userIds' => [$this->b->id, $this->a->id], 'brandIds' => [$this->brand->id]],
        ['delayMinutes' => 240, 'pauseAtNight' => false, 'userIds' => [], 'includesOnCall' => true],
    ], 'in_app_only'))->assertRedirect($this->url.'?type=messaging-test.incident');

    $rows = DB::table('messaging_chain_stages')->where('notice_type', 'messaging-test.incident')->orderBy('position')->get();

    expect($rows->pluck('position')->all())->toBe([1, 2, 3])
        ->and($rows->pluck('delay_minutes')->all())->toBe([99, 30, 240])
        ->and($rows->pluck('pause_at_night')->map(fn ($v): bool => (bool) $v)->all())->toBe([true, true, false])
        ->and(json_decode((string) $rows[1]->brand_ids, true))->toBe([$this->brand->id])
        ->and($rows[0]->brand_ids)->toBeNull()
        ->and((bool) $rows[2]->includes_on_call)->toBeTrue()
        ->and(DB::table('messaging_chain_stage_members')->count())->toBe(4) // 3 here + the digest's 1
        ->and(DB::table('messaging_chain_stages')->where('notice_type', 'messaging-test.digest')->count())->toBe(1)
        ->and(DB::table('messaging_notice_settings')->where('notice_type', 'messaging-test.incident')->value('delivery_mode'))->toBe('in_app_only');

    $entry = AuditLogEntry::query()->where('action', 'messaging.notice-chain.saved')->sole();

    expect($entry->subject_id)->toBe((string) $this->operator->getKey())
        ->and($entry->context['type'])->toBe('messaging-test.incident')
        ->and($entry->context['delivery'])->toBe('in_app_only')
        ->and($entry->context['layout'])->toBe('99m 1p 0g 0r | 30m 2p 0g 0r 1b | 240m 0p 0g 0r oc');
});

it('changes the delivery mode on a second save without a second settings row', function (): void {
    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([], 'off'))->assertRedirect();
    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([], 'daily_summary'))->assertRedirect();

    expect(DB::table('messaging_notice_settings')->where('notice_type', 'messaging-test.incident')->pluck('delivery_mode')->all())->toBe(['daily_summary']);
});

it('accepts 0 for stage one and refuses it for a later stage', function (): void {
    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
    ]))->assertRedirect();

    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        ['delayMinutes' => 0, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('stages.1.delayMinutes');
});

it('refuses a delay out of range and keeps the previous chain', function (int $delay): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        ['delayMinutes' => $delay, 'pauseAtNight' => true, 'userIds' => [$this->a->id]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('stages.1.delayMinutes');

    expect(DB::table('messaging_chain_stages')->count())->toBe(1);
})->with([4, 10081]);

it('refuses a stage with no target and keeps the previous chain, but takes the on-call roster alone', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => []],
    ]))->assertUnprocessable()->assertJsonValidationErrors('stages.0.targets');

    expect(DB::table('messaging_chain_stage_members')->count())->toBe(1);

    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [], 'includesOnCall' => true],
    ]))->assertRedirect();

    expect(DB::table('messaging_chain_stage_members')->count())->toBe(0);
});

it('refuses a brand of another operator and an empty brand list', function (array $brandIds): void {
    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->a->id], 'brandIds' => $brandIds],
    ]))->assertUnprocessable()->assertJsonValidationErrors('stages.0.brandIds');
})->with([
    'foreign' => [[(string) Str::ulid()]],
    'empty' => [[]],
]);

it('refuses an unknown notice type', function (): void {
    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.unknown', messagingChainPayload([]))
        ->assertUnprocessable()->assertJsonValidationErrors('type');
});

it('saves groups and role keys with a stage and audits the layout', function (): void {
    messagingNoticeDesk($this->brand->id, 'Technik');
    $group = messagingNoticeGroup($this->operator->getKey(), 'Night shift', [$this->a->id]);

    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [], 'groupIds' => [$group->id], 'roleKeys' => ['name:Technik']],
    ]))->assertRedirect();

    $stage = DB::table('messaging_chain_stages')->sole();

    expect(DB::table('messaging_chain_stage_groups')->where('stage_id', $stage->id)->pluck('group_id')->all())->toBe([$group->id])
        ->and(DB::table('messaging_chain_stage_roles')->where('stage_id', $stage->id)->pluck('role_key')->all())->toBe(['name:Technik'])
        ->and(AuditLogEntry::query()->where('action', 'messaging.notice-chain.saved')->sole()->context['layout'])->toBe('0m 0p 1g 1r');
});

it('refuses a group of another operator, an unknown role and an unknown account', function (array $stage, string $errorKey): void {
    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [], ...$stage],
    ]))->assertUnprocessable()->assertJsonValidationErrors($errorKey);

    expect(DB::table('messaging_chain_stages')->count())->toBe(0);
})->with([
    'foreign group' => [fn (): array => ['groupIds' => [messagingNoticeGroup((string) Str::ulid(), 'Foreign')->id]], 'stages.0.groupIds'],
    'unknown role' => [['roleKeys' => ['name:Nobody']], 'stages.0.roleKeys'],
    'malformed role' => [['roleKeys' => ['Nobody']], 'stages.0.roleKeys.0'],
    'unknown account' => [['userIds' => ['01JZZZZZZZZZZZZZZZZZZZZZZZ']], 'stages.0.userIds'],
]);

it('refuses a group deleted just before the save with a validation error, not a server error', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->a->id]);
    $group = messagingNoticeGroup($this->operator->getKey(), 'Doomed', [$this->a->id]);
    app(DeleteNoticeGroup::class)->handle($group);

    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload([
        ['delayMinutes' => 0, 'pauseAtNight' => false, 'userIds' => [$this->b->id], 'groupIds' => [$group->id]],
    ]))->assertUnprocessable()->assertJsonValidationErrors('stages.0.groupIds');

    expect(DB::table('messaging_chain_stage_members')->pluck('user_id')->all())->toBe([$this->a->id]);
});

it('refuses more than ten stages and keeps the previous chain', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->a->id]);

    $stages = array_map(
        fn (int $i): array => ['delayMinutes' => $i === 0 ? 0 : 30, 'pauseAtNight' => false, 'userIds' => [$this->a->id]],
        range(0, 10),
    );

    $this->actingAs($this->manager)->putJson($this->url.'/messaging-test.incident', messagingChainPayload($stages))
        ->assertUnprocessable()->assertJsonValidationErrors('stages');

    expect(DB::table('messaging_chain_stages')->count())->toBe(1);
});

it('empties the chain (back to the default) when saved with no stages', function (): void {
    messagingChainStage($this->operator->getKey(), 1, [$this->a->id]);

    $this->actingAs($this->manager)->put($this->url.'/messaging-test.incident', messagingChainPayload([]))->assertRedirect();

    expect(DB::table('messaging_chain_stages')->count())->toBe(0);
});

it('lists the operator brands\' roles with their access warning for the type', function (): void {
    Brand::factory()->for($this->operator)->create(['name' => 'Lanparty']);
    messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Technik'); // cannot see the subjects on Sxlan

    $this->actingAs($this->manager)->get($this->url.'?type=messaging-test.incident')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('roles', fn ($roles): bool => collect($roles)->contains(fn ($role): bool => $role['key'] === 'name:Technik'
            && $role['presentOn'] === ['Sxlan']
            && $role['missingOn'] === ['Lanparty']
            && in_array('Sxlan', $role['lacksAccess'], true)
            && in_array('Console', $role['lacksAccess'], true)
            && $role['holderCount'] === 1)));
});

it('tells the picker which places a hit cannot see the type\'s subjects in', function (): void {
    $blind = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Blind');

    $users = $this->actingAs($this->manager)->getJson($this->url.'/members?type=messaging-test.incident&q='.substr($blind->email, 0, 8))
        ->assertOk()->assertJsonStructure(['users' => [['id', 'name', 'email', 'lacksAccess']]])->json('users');

    expect(collect($users)->firstWhere('id', $blind->id)['lacksAccess'])->toContain('Sxlan');

    $desk = collect($this->actingAs($this->manager)->getJson($this->url.'/members?type=messaging-test.incident&q='.substr($this->a->email, 0, 8))->json('users'))
        ->firstWhere('id', $this->a->id);

    expect($desk['lacksAccess'])->not->toContain('Sxlan');
});

it('adds a Notification chains entry to the console navigation, shown by the page Query', function (): void {
    $entry = app(NavigationRegistry::class)->all()->first(fn (NavigationItem $item): bool => $item->url === '/admin/notifications/chains');

    expect($entry)->not->toBeNull()
        ->and($entry->query)->toBe(NoticeChainSettingsQuery::class)
        ->and($entry->area)->toBe(NavigationItem::AREA_ADMIN)
        ->and(NoticeChainSettingsQuery::capability())->toBe(Permission::ManageNoticeChains);
});

it('keeps the capability out of brand roles', function (): void {
    expect(Permission::operatorOnly())->toBe([Permission::ManageNoticeChains]);
});

describe('notice groups', function (): void {
    it('creates, renames and fills a group, and audits each save with counts only', function (): void {
        $this->actingAs($this->manager)->post($this->groupsUrl.'?type=messaging-test.incident', ['name' => '  Technik ', 'userIds' => [$this->a->id]])
            ->assertRedirect($this->url.'?type=messaging-test.incident');

        $group = NoticeGroup::query()->sole();

        $this->actingAs($this->manager)->put($this->groupsUrl.'/'.$group->id, ['name' => 'Tech', 'userIds' => [$this->a->id, $this->b->id]])
            ->assertRedirect($this->url);

        expect($group->refresh()->name)->toBe('Tech')
            ->and(DB::table('messaging_notice_group_members')->where('group_id', $group->id)->count())->toBe(2)
            ->and(AuditLogEntry::query()->where('action', 'messaging.notice-group.created')->sole()->context)->toBe(['operator_id' => $this->operator->getKey(), 'members' => 1])
            ->and(AuditLogEntry::query()->where('action', 'messaging.notice-group.updated')->sole()->context['members'])->toBe(2);
    });

    it('refuses a second group of the same name whatever the case', function (): void {
        messagingNoticeGroup($this->operator->getKey(), 'Technik');

        $this->actingAs($this->manager)->postJson($this->groupsUrl, ['name' => 'technik', 'userIds' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
    });

    it('deletes a group out of every stage of every type, leaving the stages', function (): void {
        $group = messagingNoticeGroup($this->operator->getKey(), 'Doomed', [$this->a->id]);
        messagingChainStage($this->operator->getKey(), 1, groupIds: [$group->id]);
        messagingChainStage($this->operator->getKey(), 1, groupIds: [$group->id], type: 'messaging-test.digest');

        $this->actingAs($this->manager)->delete($this->groupsUrl.'/'.$group->id)->assertRedirect();

        expect(DB::table('messaging_notice_groups')->count())->toBe(0)
            ->and(DB::table('messaging_chain_stage_groups')->count())->toBe(0)
            ->and(DB::table('messaging_chain_stages')->count())->toBe(2)
            ->and(AuditLogEntry::query()->where('action', 'messaging.notice-group.deleted')->sole()->context['stages'])->toBe(2);
    });

    it('answers 404 for a group of another operator', function (): void {
        $foreign = messagingNoticeGroup((string) Str::ulid(), 'Foreign');

        $this->actingAs($this->manager)->putJson($this->groupsUrl.'/'.$foreign->id, ['name' => 'Mine', 'userIds' => []])->assertNotFound();
        $this->actingAs($this->manager)->deleteJson($this->groupsUrl.'/'.$foreign->id)->assertNotFound();
    });

    it('lists the groups with member names, deleted accounts and the access warning', function (): void {
        $blind = messagingNoticeHolder($this->brand->id, ['messaging.view-message-content'], 'Blind');
        messagingNoticeGroup($this->operator->getKey(), 'Technik', [$this->a->id, $blind->id, $ghost = (string) Str::ulid()]);

        $this->actingAs($this->manager)->get($this->url.'?type=messaging-test.incident')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('groups.0.name', 'Technik')
            ->where('groups.0.members', fn ($members): bool => collect($members)->contains(fn ($m): bool => $m['id'] === $this->a->id && $m['name'] === $this->a->name))
            ->where('groups.0.members', fn ($members): bool => collect($members)->contains(fn ($m): bool => $m['id'] === $ghost && $m['name'] === null))
            ->where('groups.0.members', fn ($members): bool => collect($members)->contains(
                fn ($m): bool => $m['id'] === $blind->id && in_array('Sxlan', $m['lacksAccess'], true),
            )));
    });

    it('lets a person save groups only for the operator the request resolved', function (): void {
        $other = Operator::factory()->create();
        $foreign = messagingNoticeGroup($other->getKey(), 'Foreign');
        messagingConsoleSignIn($this->operator, $this->manager);
        app(OperatorContext::class)->set($this->operator);

        expect(fn () => app(ActionDispatcher::class)->dispatch(UpdateNoticeGroup::class, $foreign, 'Mine', []))
            ->toThrow(AuthorizationDenied::class)
            ->and(fn () => app(ActionDispatcher::class)->dispatch(SaveNoticeChain::class, $other->getKey(), 'messaging-test.incident', NoticeDelivery::Chain, []))
            ->toThrow(AuthorizationDenied::class)
            ->and(app(ActionDispatcher::class)->query(NoticeGroupsQuery::class, $other->getKey())->count())->toBe(0);
    });
});

it('grants the new capability to every role that manages the escalation', function (): void {
    $role = Role::query()->create(['name' => 'Escalators', 'guard_name' => 'web', 'brand_id' => $this->operator->getKey()]);
    Konventix\Platform\Models\Permission::query()->firstOrCreate(['name' => 'support.manage-escalation', 'guard_name' => 'web']);
    $role->givePermissionTo('support.manage-escalation');
    DB::table('role_has_permissions')->where('role_id', $role->id)
        ->whereIn('permission_id', DB::table('permissions')->where('name', 'messaging.manage-notice-chains')->select('id'))
        ->delete();

    (require base_path('app-modules/messaging/database/migrations/2026_11_02_200100_grant_manage_notice_chains.php'))->up();
    (require base_path('app-modules/messaging/database/migrations/2026_11_02_200100_grant_manage_notice_chains.php'))->up();

    $granted = DB::table('role_has_permissions')
        ->join('permissions', 'permissions.id', '=', 'role_has_permissions.permission_id')
        ->where('role_has_permissions.role_id', $role->id)
        ->pluck('permissions.name')
        ->all();

    expect($granted)->toContain('messaging.manage-notice-chains')
        ->and(DB::table('permissions')->where('name', 'messaging.manage-notice-chains')->count())->toBe(1);
});
