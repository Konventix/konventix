<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Enums\ModuleResponseState;
use Konventix\Compliance\Events\SubjectRequestRefused;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestResponse;
use Konventix\Identity\Models\BrandMembership;
use Konventix\Identity\Models\User;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Models\Permission as PermissionModel;
use Konventix\Platform\Models\Role;
use Konventix\Platform\Operators\ConsoleSelection;
use Spatie\Permission\PermissionRegistrar;

/**
 * ADR-0029: the data subject request queue in the operator console, and the
 * three-way capability split that makes reading the queue, acting on it and
 * reading an export's contents different levels of access.
 *
 * Own helper rather than PolicyAdminTest's: Pest helpers are process-global,
 * so a shared one would tie this file's ability to run alone to another
 * file's load order (.ai/rules/tests.md).
 */
function complianceRequestOperator(array $permissions = [
    'platform.access-admin',
    'compliance.view-subject-requests',
    'compliance.handle-subject-requests',
    'compliance.download-subject-export',
], string $host = 'admin.dsr.test'): array
{
    $operator = Operator::factory()->create();
    $operator->forceFill(['admin_host' => $host])->save();

    $registrar = app(PermissionRegistrar::class);
    $registrar->setPermissionsTeamId($operator->getKey());

    foreach ($permissions as $name) {
        PermissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::query()->create([
        'name' => 'Operator Admin',
        'guard_name' => 'web',
        'brand_id' => $operator->getKey(),
    ]);
    $role->givePermissionTo($permissions);

    $admin = User::factory()->create();
    $admin->assignRole($role);

    $registrar->setPermissionsTeamId(null);

    return [$operator, $admin];
}

it('403s the request queue without the view capability', function (): void {
    [, $admin] = complianceRequestOperator(['platform.access-admin']);

    $this->actingAs($admin)
        ->get('http://admin.dsr.test/admin/subject-requests')
        ->assertForbidden();
});

it('lists requests with days left and the number of modules still open', function (): void {
    [, $admin] = complianceRequestOperator();
    $this->withBrand();

    $request = DataSubjectRequest::factory()->create([
        'type' => DataSubjectRequestType::Export,
        'state' => DataSubjectRequestState::InProgress,
        'deadline_at' => now()->addDays(3),
    ]);

    DataSubjectRequestResponse::factory()->create([
        'data_subject_request_id' => $request->id,
        'module' => 'registration',
        'state' => ModuleResponseState::Failed,
    ]);
    DataSubjectRequestResponse::factory()->create([
        'data_subject_request_id' => $request->id,
        'module' => 'commerce',
        'state' => ModuleResponseState::Completed,
    ]);

    $this->actingAs($admin)
        ->get('http://admin.dsr.test/admin/subject-requests?state=in_progress')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/subject-requests/Index')
            ->has('requests.data', 1)
            ->where('requests.data.0.daysLeft', 3)
            ->where('requests.data.0.openModules', 1));
});

it('shows per-module responses and names modules the fan-out never addressed', function (): void {
    [, $admin] = complianceRequestOperator();
    $this->withBrand();

    $request = DataSubjectRequest::factory()->create(['type' => DataSubjectRequestType::Export]);
    DataSubjectRequestResponse::factory()->create([
        'data_subject_request_id' => $request->id,
        'module' => 'registration',
        'state' => ModuleResponseState::Completed,
    ]);

    $this->actingAs($admin)
        ->get("http://admin.dsr.test/admin/subject-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/subject-requests/Show')
            ->has('responses', 1)
            ->where('responses.0.module', 'registration')
            // Every other module that registered a handler after this
            // request opened shows as never addressed — which is what
            // re-dispatch fixes.
            ->where('missingModules', fn (Collection $missing): bool => ! $missing->contains('registration')
                && $missing->contains('identity'))
            ->where('canHandle', true)
            ->where('canDownload', true));
});

it('shows an email-only request by its address rather than a null subject id', function (): void {
    [, $admin] = complianceRequestOperator();
    $this->withBrand();

    $request = DataSubjectRequest::factory()->forEmail('nobody@example.de')->create([
        'type' => DataSubjectRequestType::Export,
    ]);

    $this->actingAs($admin)
        ->get("http://admin.dsr.test/admin/subject-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/subject-requests/Show')
            ->where('request.subjectId', 'nobody@example.de'));
});

it('finds an email-only request by searching its address in the queue', function (): void {
    [, $admin] = complianceRequestOperator();
    $this->withBrand();

    $match = DataSubjectRequest::factory()->forEmail('findme@example.de')->create();
    DataSubjectRequest::factory()->forEmail('someoneelse@example.de')->create();

    $this->actingAs($admin)
        ->get('http://admin.dsr.test/admin/subject-requests?search=findme')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/subject-requests/Index')
            ->has('requests.data', 1)
            ->where('requests.data.0.id', $match->id)
            ->where('requests.data.0.subjectId', 'findme@example.de'));
});

it('hides the handling actions from an operator who may only read the queue', function (): void {
    [, $admin] = complianceRequestOperator(['platform.access-admin', 'compliance.view-subject-requests']);
    $this->withBrand();

    $request = DataSubjectRequest::factory()->create();

    $this->actingAs($admin)
        ->get("http://admin.dsr.test/admin/subject-requests/{$request->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('canHandle', false)
            ->where('canDownload', false));

    $this->actingAs($admin)
        ->post("http://admin.dsr.test/admin/subject-requests/{$request->id}/refuse", [
            'reasonCode' => 'art_12_5',
        ])
        ->assertForbidden();
});

it('refuses a request with a legal ground and emits SubjectRequestRefused', function (): void {
    [, $admin] = complianceRequestOperator();
    $brand = $this->withBrand();

    $request = DataSubjectRequest::factory()->create([
        'filed_on_brand_id' => $brand->getKey(),
        'type' => DataSubjectRequestType::Deletion,
        'mode' => DeletionMode::Anonymize,
    ]);

    Event::fake([SubjectRequestRefused::class]);

    $this->actingAs($admin)
        ->post("http://admin.dsr.test/admin/subject-requests/{$request->id}/refuse", [
            'reasonCode' => 'art_17_3_b_legal_obligation',
        ])
        ->assertRedirect();

    expect($request->refresh()->state)->toBe(DataSubjectRequestState::Refused)
        ->and($request->reason_code)->toBe('art_17_3_b_legal_obligation')
        ->and($request->closed_at)->not->toBeNull();

    Event::assertDispatched(
        SubjectRequestRefused::class,
        fn (SubjectRequestRefused $event): bool => $event->requestId === $request->id
            && $event->brandId === $brand->id
            && $event->reasonCode === 'art_17_3_b_legal_obligation',
    );
});

it('streams the archive only to an operator holding the download capability', function (): void {
    Storage::fake('exports');
    $this->withBrand();

    $request = DataSubjectRequest::factory()->create([
        'archive_path' => 'archive.json',
        'archive_disk' => 'exports',
        'archive_expires_at' => now()->addDays(5),
        'state' => DataSubjectRequestState::Fulfilled,
    ]);

    Storage::disk('exports')->put('archive.json', '{"modules":{}}');

    // Two operators, so two admin hosts — `operators.admin_host` is unique.
    [, $reader] = complianceRequestOperator(
        ['platform.access-admin', 'compliance.view-subject-requests', 'compliance.handle-subject-requests'],
        host: 'admin.dsr-reader.test',
    );

    $this->actingAs($reader)
        ->get("http://admin.dsr-reader.test/admin/subject-requests/{$request->id}/download")
        ->assertForbidden();

    [, $downloader] = complianceRequestOperator();

    $this->actingAs($downloader)
        ->get("http://admin.dsr.test/admin/subject-requests/{$request->id}/download")
        ->assertOk();
});

it('404s a download whose archive has expired', function (): void {
    Storage::fake('exports');
    [, $admin] = complianceRequestOperator();
    $this->withBrand();

    $request = DataSubjectRequest::factory()->create([
        'archive_path' => 'archive.json',
        'archive_disk' => 'exports',
        'archive_expires_at' => now()->subDay(),
    ]);

    $this->actingAs($admin)
        ->get("http://admin.dsr.test/admin/subject-requests/{$request->id}/download")
        ->assertNotFound();
});

it('opens one self-service request per type and refuses a second while it is open', function (): void {
    $this->withBrand();
    $user = User::factory()->create();
    Storage::fake('exports');

    // Without this the sync queue would carry the first request all the way
    // to fulfilled before the second arrives, and there would be nothing open
    // for the guard to catch.
    Queue::fake();

    $this->actingAs($user)
        ->post('http://localhost/data-requests', ['type' => 'deletion'])
        ->assertRedirect();

    $this->actingAs($user)
        ->post('http://localhost/data-requests', ['type' => 'deletion'])
        ->assertRedirect();

    expect(DataSubjectRequest::query()->where('subject_id', $user->id)->count())->toBe(1);

    $request = DataSubjectRequest::query()->firstOrFail();

    // Self-service deletion is always anonymize-with-tombstone; erasure is an
    // operator decision, not a button.
    expect($request->mode)->toBe(DeletionMode::Anonymize);
});

it('lets a subject download their own archive and nobody else theirs', function (): void {
    Storage::fake('exports');
    $this->withBrand();

    $user = User::factory()->create();
    $other = User::factory()->create();

    $request = DataSubjectRequest::factory()->create([
        'subject_id' => $user->id,
        'archive_path' => 'mine.json',
        'archive_disk' => 'exports',
        'archive_expires_at' => now()->addDays(3),
        'state' => DataSubjectRequestState::Fulfilled,
    ]);

    Storage::disk('exports')->put('mine.json', '{"modules":{}}');

    $this->actingAs($user)
        ->get("http://localhost/data-requests/{$request->id}/download")
        ->assertOk();

    // Step 5 (R4): another person's request does not exist for them.
    $this->actingAs($other)
        ->get("http://localhost/data-requests/{$request->id}/download")
        ->assertNotFound();
});

it('shows a subject their own requests on the privacy page', function (): void {
    $this->withBrand();
    $user = User::factory()->create();

    DataSubjectRequest::factory()->create([
        'subject_id' => $user->id,
        'type' => DataSubjectRequestType::Export,
        'state' => DataSubjectRequestState::Received,
    ]);
    DataSubjectRequest::factory()->create(['subject_id' => (string) Str::ulid()]);

    $this->actingAs($user)
        ->get('http://localhost/settings/privacy')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('requests', 1)
            ->where('requests.0.type', 'export')
            ->where('openTypes', ['export']));
});

it('defaults the request queue to the console selection and lets it deviate (#379)', function (): void {
    [$operator, $admin] = complianceRequestOperator();
    $sx31 = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'dsr-sx31']);
    $other = Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'dsr-oth']);
    DataSubjectRequest::factory()->create(['subject_id' => null, 'subject_email' => 'sx31@example.test', 'filed_on_brand_id' => $sx31->getKey()]);
    DataSubjectRequest::factory()->create(['subject_id' => null, 'subject_email' => 'other@example.test', 'filed_on_brand_id' => $other->getKey()]);
    $url = 'http://admin.dsr.test/admin/subject-requests';
    $subjects = fn ($rows) => collect($rows)->pluck('subjectId')->sort()->values()->all();

    $this->actingAs($admin)->withSession([ConsoleSelection::SESSION_BRAND => $sx31->getKey(), ConsoleSelection::SESSION_EVENT => null]);

    $this->get($url)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.brand', $sx31->getKey())
            ->where('requests.data', fn ($rows) => $subjects($rows) === ['sx31@example.test']));
    $this->get($url.'?brand=all')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('filters.brand', null)
            ->where('requests.data', fn ($rows) => $subjects($rows) === ['other@example.test', 'sx31@example.test']));
    $this->get($url.'?brand='.$other->getKey())->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('requests.data', fn ($rows) => $subjects($rows) === ['other@example.test']));
});

it('shows and finds a request by the person it concerns (#486)', function (): void {
    [$operator, $admin] = complianceRequestOperator();
    $brand = $this->withBrand(Brand::factory()->for($operator)->create());
    $ada = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'username' => 'countess']);
    BrandMembership::factory()->create(['brand_id' => $brand->getKey(), 'user_id' => $ada->getKey()]);

    $byAda = DataSubjectRequest::factory()->create(['subject_id' => $ada->getKey()]);
    $byMail = DataSubjectRequest::factory()->forEmail('only@example.de')->create();

    $rows = fn (string $query = ''): array => $this->actingAs($admin)
        ->get('http://admin.dsr.test/admin/subject-requests'.$query)
        ->assertOk()
        ->viewData('page')['props']['requests']['data'];

    $all = collect($rows())->keyBy('id');

    expect($all[$byAda->id]['subjectName'])->toBe('Ada Lovelace')
        ->and($all[$byAda->id]['subjectEmail'])->toBe('ada@example.test')
        ->and($all[$byAda->id]['subjectUsername'])->toBe('countess')
        ->and($all[$byMail->id]['subjectName'])->toBeNull()
        ->and($all[$byMail->id]['subjectUsername'])->toBeNull()
        ->and($all[$byMail->id]['subjectEmail'])->toBe('only@example.de')
        ->and(collect($rows('?search=countess'))->pluck('id')->all())->toBe([$byAda->id])
        ->and(collect($rows('?search=Lovelace'))->pluck('id')->all())->toBe([$byAda->id])
        ->and($rows('?search=nobody-by-that-name'))->toBe([]);

    $this->actingAs($admin)
        ->get("http://admin.dsr.test/admin/subject-requests/{$byAda->id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('request.subjectName', 'Ada Lovelace')
            ->where('request.subjectEmail', 'ada@example.test'));
});
