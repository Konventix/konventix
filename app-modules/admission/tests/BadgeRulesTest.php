<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\QueueFirstLabel;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\LabelJobKind;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Labels\BadgeFieldsResolver;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Labels\BadgeRuleBook;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\BadgeSetting;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\Person;
use Konventix\Admission\Models\RegistrationSummary;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\RegistrationType;

/**
 * The badge rules (#759, D-BDG-16, D-BDG-19, D-BDG-20, D-BDG-22): who gets a
 * label and which label fields the visitor may choose. With no rule set the
 * answer is what happened before the rules existed (wave rule 2026-11-09).
 */
function rulesRow(Brand $brand, string $scope, string $key, array $attributes = []): BadgeRule
{
    $rule = new BadgeRule(array_merge(['rule_key' => $key, 'scope' => $scope], $attributes));
    $rule->forceFill(['brand_id' => $brand->getKey()])->save();

    return $rule;
}

/** A visitor with a username, a station at the event, and the ticket type `$typeId` when given. */
function rulesScene(Brand $brand, ?string $typeId = null): array
{
    ticketSigningKey($brand);
    $scene = labelStationScene($brand);
    $holder = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $holder->id], ['display_name' => 'Max Mustermann', 'username' => 'Frag0r', 'email' => $holder->email]);
    $admission = $scene['admission'];
    $admission->forceFill(['holder_user_id' => $holder->id, 'state' => AdmissionState::Assigned, 'role' => 'visitor'])->save();

    if ($typeId !== null) {
        $registrationId = (string) Str::ulid();
        (new RegistrationSummary(['registration_id' => $registrationId, 'registration_type_id' => $typeId, 'type_name' => 'Weekend', 'status' => 'confirmed']))
            ->forceFill(['brand_id' => $brand->getKey()])->save();
        $admission->forceFill(['registration_id' => $registrationId])->save();
    }

    return $scene + ['holder' => $holder, 'admission' => $admission->fresh()];
}

function rulesFirstCheckIn(Admission $admission): ?LabelJob
{
    $checkIn = CheckIn::factory()->create(['admission_id' => $admission->id, 'direction' => 'in', 'result' => CheckInResult::Accepted]);

    return app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(
        QueueFirstLabel::class, $admission->brand_id, $admission->event_id, $admission->id, null, $checkIn->id,
    );
}

function rulesFields(array $scene): array
{
    return test()->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->json('jobs.0.fields') ?? [];
}

it('queues a label and shows the ticket page section when no rule is set, as before', function (): void {
    $scene = rulesScene($this->withBrand());

    expect(rulesFirstCheckIn($scene['admission']))->not->toBeNull();

    $this->actingAs($scene['holder'])->get('/my/tickets/'.$scene['admission']->id)
        ->assertInertia(fn (Assert $page) => $page
            ->where('badge.username', true)
            ->where('badge.qrOwn', false)
            ->where('badge.modes.name', 'choice'));
});

it('prints and shows nothing without rules when the operator switched the default to off, and follows saved rules again', function (): void {
    config(['admission.badges.without_rules' => 'off']);
    $brand = $this->withBrand();
    $scene = rulesScene($brand);

    expect(rulesFirstCheckIn($scene['admission']))->toBeNull();
    $this->actingAs($scene['holder'])->get('/my/tickets/'.$scene['admission']->id)
        ->assertInertia(fn (Assert $page) => $page->where('badge', null));

    rulesRow($brand, BadgeRule::BRAND, 'brand', ['label_enabled' => true]);

    expect(app(BadgePolicy::class)->labelFor($scene['admission']->fresh()))->toBeTrue();
});

it('queues no label where the brand says no, and the ticket page has no section', function (): void {
    $brand = $this->withBrand();
    rulesRow($brand, BadgeRule::BRAND, 'brand', ['label_enabled' => false]);
    $scene = rulesScene($brand);

    expect(rulesFirstCheckIn($scene['admission']))->toBeNull()
        ->and(LabelJob::query()->count())->toBe(0);

    $this->actingAs($scene['holder'])->get('/my/tickets/'.$scene['admission']->id)
        ->assertInertia(fn (Assert $page) => $page->where('badge', null));
    $this->actingAs($scene['holder'])->put('/my/tickets/'.$scene['admission']->id.'/badge', [
        'username' => true, 'name' => true, 'seat' => true, 'ticket_type' => true, 'social_handles' => true,
    ])->assertNotFound();
});

it('lets a ticket type, then the event, override the brand, and crew follow their own level', function (): void {
    $brand = $this->withBrand();
    $typeId = (string) Str::ulid();
    $scene = rulesScene($brand, $typeId);
    $eventId = $scene['eventId'];
    rulesRow($brand, BadgeRule::BRAND, 'brand', ['label_enabled' => true]);
    rulesRow($brand, BadgeRule::TYPE, "type:{$eventId}:{$typeId}", ['event_id' => $eventId, 'registration_type_id' => $typeId, 'label_enabled' => false]);

    expect(rulesFirstCheckIn($scene['admission']))->toBeNull();

    // Another ticket type of the same event follows the brand: one job.
    $other = rulesScene($brand, (string) Str::ulid());
    $other['admission']->forceFill(['event_id' => $eventId])->save();
    expect(rulesFirstCheckIn($other['admission']->fresh()))->not->toBeNull();

    // Crew: the event level says no, the brand's crew says yes: the event wins.
    $crew = Admission::factory()->create(['event_id' => $eventId, 'registration_id' => null, 'role' => 'crew']);
    rulesRow($brand, BadgeRule::CREW, 'crew', ['label_enabled' => true]);
    rulesRow($brand, BadgeRule::EVENT, "event:{$eventId}", ['event_id' => $eventId, 'label_enabled' => false]);

    expect(rulesFirstCheckIn($crew))->toBeNull();
});

it('stops a waiting first job when the rule changes, but never a reprint', function (): void {
    $brand = $this->withBrand();
    $scene = rulesScene($brand);
    $first = rulesFirstCheckIn($scene['admission']);
    $reprint = LabelJob::factory()->create([
        'label_station_id' => $scene['station']->id, 'event_id' => $scene['eventId'], 'admission_id' => $scene['admission']->id,
        'kind' => LabelJobKind::Reprint, 'created_at' => now()->addSecond(),
    ]);

    rulesRow($brand, BadgeRule::BRAND, 'brand', ['label_enabled' => false]);

    $jobs = $this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->assertOk()->json('jobs');

    expect(array_column($jobs, 'id'))->toBe([$reprint->id])
        ->and($first?->fresh()->status)->toBe(LabelJobStatus::Expired);
});

it('follows always, never and choice per field, shows the role of crew, and gives the QR its own field', function (): void {
    $brand = $this->withBrand();
    $scene = rulesScene($brand);
    $admission = $scene['admission'];
    BadgeSetting::query()->create(['admission_id' => $admission->id, 'holder_user_id' => $scene['holder']->id, 'fields' => ['username' => false, 'name' => true, 'seat' => true, 'ticket_type' => true, 'social_handles' => false]]);
    rulesRow($brand, BadgeRule::BRAND, 'brand', ['label_enabled' => true, 'fields' => [
        'username' => ['mode' => 'always', 'default' => true],
        'name' => ['mode' => 'choice', 'default' => true],
        'seat' => ['mode' => 'never', 'default' => true],
        'ticket_type' => ['mode' => 'never', 'default' => true],
        'social_handles' => ['mode' => 'choice', 'default' => false],
        'qr' => ['mode' => 'never', 'default' => true],
    ]]);
    $resolver = app(BadgeFieldsResolver::class);
    $fields = $resolver->resolve($admission);

    // The holder switched the username off, "always" wins; "never" removes the seat and the type;
    // the name is the holder's choice (on); the QR is "never".
    expect($fields->username)->toBe('Frag0r')
        ->and($fields->name)->toBe('Max Mustermann')
        ->and($fields->seat)->toBeNull()
        ->and($fields->ticketType)->toBeNull()
        ->and($fields->qrUrl)->toBeNull();

    // Crew shows the role whatever the ticket type field says (D-BDG-22).
    $admission->forceFill(['registration_id' => null, 'role' => 'crew'])->save();
    expect($resolver->resolve($admission->fresh())->ticketType)->toBe('crew');

    $this->actingAs($scene['holder'])->get('/my/tickets/'.$admission->id)->assertInertia(fn (Assert $page) => $page
        ->where('badge.modes.seat', 'never')
        ->where('badge.modes.username', 'always')
        ->where('badge.qrOwn', true));
});

it('keeps the QR following the username while the fields are not configured', function (): void {
    $scene = rulesScene($this->withBrand());
    BadgeSetting::query()->create(['admission_id' => $scene['admission']->id, 'holder_user_id' => $scene['holder']->id, 'fields' => ['username' => false, 'name' => true, 'seat' => true, 'ticket_type' => true, 'social_handles' => false]]);

    $fields = app(BadgeFieldsResolver::class)->resolve($scene['admission']);

    expect($fields->username)->toBeNull()->and($fields->qrUrl)->toBeNull();
});

it('lets only the operator save the brand rules, audited, and refuses the others', function (): void {
    $brand = $this->withBrand();
    [$operator, $admin] = attendeeConsoleOperator($brand, ['platform.access-admin', 'platform.manage-brands']);
    [, $desk] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.manage-badge-rules'], $operator);
    $body = ['labelEnabled' => false, 'crewLabel' => true, 'fields' => array_map(
        fn (string $key): array => ['mode' => 'choice', 'default' => true],
        array_flip(['username', 'name', 'seat', 'ticket_type', 'social_handles', 'qr']),
    )];
    $url = "http://{$operator->admin_host}/admin/brands/{$brand->getKey()}/badge-rules";

    $this->actingAs($desk)->put($url, $body)->assertForbidden();
    expect(BadgeRule::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($admin)->put($url, $body)->assertSessionHasNoErrors();

    expect(BadgeRule::withoutBrandScope()->where('brand_id', $brand->getKey())->where('rule_key', 'brand')->value('label_enabled'))->toBeFalse()
        ->and(BadgeRule::withoutBrandScope()->where('rule_key', 'crew')->value('label_enabled'))->toBeTrue()
        ->and(AuditLogEntry::query()->where('action', 'admission.badge-rules-saved')->where('subject_id', $brand->getKey())->exists())->toBeTrue();

    $this->actingAs($admin)->put($url, ['labelEnabled' => true, 'fields' => ['username' => ['mode' => 'sometimes', 'default' => true]]])->assertSessionHasErrors();
});

it('lets the capability holder override the event and its ticket types, refusing foreign types and others', function (): void {
    $brand = $this->withBrand();
    $typeId = (string) Str::ulid();
    $scene = rulesScene($brand, $typeId);
    $eventId = $scene['eventId'];
    [$operator, $organiser] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.manage-badge-rules']);
    [, $plain] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.manage-checkpoints'], $operator);
    $url = entranceConsoleUrl($operator, $eventId, 'badge-rules');

    $this->actingAs($plain)->get($url)->assertForbidden();
    $this->actingAs($plain)->put($url, ['labelEnabled' => false, 'crewLabel' => null, 'types' => []])->assertForbidden();

    $this->actingAs($organiser)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('admin/entrance/BadgeRules')
        ->where('tabs.current', 'badge-rules')
        ->where('overview.0.source', 'default'));

    $this->actingAs($organiser)->put($url, ['labelEnabled' => true, 'crewLabel' => null, 'types' => [$typeId => false]])->assertSessionHasNoErrors();

    expect(BadgeRule::withoutBrandScope()->where('rule_key', "type:{$eventId}:{$typeId}")->value('label_enabled'))->toBeFalse()
        ->and(BadgeRule::withoutBrandScope()->where('rule_key', "event:{$eventId}")->value('label_enabled'))->toBeTrue()
        ->and(AuditLogEntry::query()->where('action', 'admission.badge-rules-saved')->where('subject_id', $eventId)->exists())->toBeTrue();

    $this->actingAs($organiser)->put($url, ['labelEnabled' => null, 'crewLabel' => null, 'types' => [(string) Str::ulid() => false]])->assertSessionHasErrors();

    // Everything back to "inherit" removes the rows.
    $this->actingAs($organiser)->put($url, ['labelEnabled' => null, 'crewLabel' => null, 'types' => [$typeId => null]])->assertSessionHasNoErrors();
    expect(BadgeRule::withoutBrandScope()->count())->toBe(0);
});

it('lists every ticket type of the event for the rules, sold or not, from Registration through the Platform contract', function (): void {
    $brand = $this->withBrand();
    $scene = rulesScene($brand, (string) Str::ulid());
    $unsold = RegistrationType::factory()->create(['event_id' => $scene['eventId'], 'name' => 'Not sold yet']);
    RegistrationType::factory()->create(['event_id' => (string) Str::ulid(), 'name' => 'Another event']);

    $types = app(BadgeRuleBook::class)->typesOfEvent($brand->getKey(), $scene['eventId']);

    expect($types)->toHaveKey($unsold->id)
        ->and($types[$unsold->id])->toBe('Not sold yet')
        ->and(array_values($types))->toContain('Weekend')
        ->and(array_values($types))->not->toContain('Another event');
});
