<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Konventix\Admission\Actions\QueueFirstLabel;
use Konventix\Admission\Documents\A6BadgeDocument;
use Konventix\Admission\Documents\InvalidA6Pdf;
use Konventix\Admission\Enums\AdmissionState;
use Konventix\Admission\Enums\BadgeMedium;
use Konventix\Admission\Enums\BadgeRoute;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\LabelJobStatus;
use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\BadgeIssuance;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Models\LabelJob;
use Konventix\Admission\Models\Person;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Media\StoreMediaUpload;
use Konventix\Platform\Models\Brand;
use Konventix\Registration\Models\RegistrationType;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;

/**
 * The A6 badge (#759, D-BDG-14, D-BDG-15, D-BDG-25, D-BDG-26, D-BDG-28): the
 * uploaded two-page PDF, its rules, and the routes it takes: download, the
 * entrance printer, the console and the batch.
 */
function a6Pdf(int $pages = 2, array $size = [105.0, 148.0], bool $mixed = false): string
{
    $landscape = $size[0] > $size[1];
    $pdf = new FPDF($landscape ? 'L' : 'P', 'mm', $size);

    for ($page = 0; $page < $pages; $page++) {
        // FPDF takes a size as given, the orientation decides the way up.
        $turned = $mixed && $page === 1 ? ! $landscape : $landscape;
        $pdf->AddPage($turned ? 'L' : 'P', $size);
        $pdf->SetFont('Helvetica', 'B', 16);
        $pdf->Text(10, 20, $page === 0 ? 'FRONT' : 'BACK');
    }

    return $pdf->Output('S');
}

function a6PageCount(string $bytes): int
{
    return (new Fpdi)->setSourceFile(StreamReader::createByString($bytes));
}

function a6Row(Brand $brand, string $scope, string $key, array $attributes = []): BadgeRule
{
    $rule = new BadgeRule(array_merge(['rule_key' => $key, 'scope' => $scope], $attributes));
    $rule->forceFill(['brand_id' => $brand->getKey()])->save();

    return $rule;
}

/**
 * A holder with a username at an event with a station that prints both media,
 * the brand's A6 PDF uploaded through the console and the brand's rules giving
 * the A6 the given routes.
 *
 * @param  list<string>  $routes
 */
function a6Scene(object $test, Brand $brand, array $routes, array $stationAttributes = ['prints' => ['label', 'a6']]): array
{
    Storage::fake('media');
    app(BrandContext::class)->set($brand);
    ticketSigningKey($brand);
    $scene = labelStationScene($brand, $stationAttributes);
    $holder = User::factory()->create();
    Person::query()->updateOrCreate(['id' => $holder->id], ['display_name' => 'Max Mustermann', 'username' => 'Frag0r', 'email' => $holder->email]);
    $scene['admission']->forceFill(['holder_user_id' => $holder->id, 'state' => AdmissionState::Assigned, 'role' => 'visitor'])->save();

    // The brand's PDF as the console's upload leaves it (the upload route has its own test).
    $item = app(StoreMediaUpload::class)->handle($brand->getKey(), UploadedFile::fake()->createWithContent('badge.pdf', a6Pdf()), null, null);
    $rule = a6Row($brand, BadgeRule::BRAND, 'brand', ['a6_enabled' => $routes === [] ? null : true, 'a6_routes' => $routes === [] ? null : $routes, 'a6_media_id' => $item->getKey()]);

    app(BrandContext::class)->set($brand);

    return $scene + ['holder' => $holder, 'admission' => $scene['admission']->fresh(), 'rule' => $rule];
}

function a6FirstCheckIn(Admission $admission, BadgeMedium $medium): ?LabelJob
{
    // One check-in per visitor: the same "first" serves the label and the A6.
    $checkIn = CheckIn::withoutBrandScope()->where('admission_id', $admission->id)->first()
        ?? CheckIn::factory()->create(['admission_id' => $admission->id, 'direction' => 'in', 'result' => CheckInResult::Accepted]);

    return app(ActionDispatcher::class)->as(Actor::system('test'))->dispatch(
        QueueFirstLabel::class, $admission->brand_id, $admission->event_id, $admission->id, null, $checkIn->id, $medium,
    );
}

it('accepts a two-page A6 PDF, either way up, and refuses everything else with the reason', function (): void {
    $document = app(A6BadgeDocument::class);

    expect($document->inspect(a6Pdf())['orientation'])->toBe('P')
        ->and($document->inspect(a6Pdf(2, [148.0, 105.0]))['orientation'])->toBe('L');

    foreach ([[a6Pdf(1), 'two pages'], [a6Pdf(3), 'two pages'], [a6Pdf(2, [210.0, 297.0]), 'A6'], [a6Pdf(2, [105.0, 148.0], true), 'A6'], ['not a pdf at all', 'PDF']] as [$bytes, $word]) {
        expect(fn () => $document->inspect($bytes))->toThrow(InvalidA6Pdf::class, $word);
    }
});

it('makes one copy per ticket, both sides, and marks the copies off production', function (): void {
    $document = app(A6BadgeDocument::class);

    $plain = $document->copies(a6Pdf(), 3, false);
    $marked = $document->copies(a6Pdf(), 3, true);

    expect(a6PageCount($plain))->toBe(6)
        ->and(a6PageCount($marked))->toBe(6)
        ->and($marked)->not->toBe($plain)
        ->and(strlen($marked))->toBeGreaterThan(strlen($plain));
});

it('is off without a rule in either mode, and follows the event before the brand', function (): void {
    $brand = $this->withBrand();
    $scene = a6Scene($this, $brand, ['download']);
    $eventId = $scene['eventId'];
    $policy = app(BadgePolicy::class);

    expect($policy->a6For($scene['admission']))->toMatchArray(['enabled' => true, 'routes' => ['download'], 'source' => 'brand']);

    a6Row($brand, BadgeRule::EVENT, "event:{$eventId}", ['event_id' => $eventId, 'a6_enabled' => true, 'a6_routes' => ['entrance', 'batch']]);

    expect($policy->a6For($scene['admission']))->toMatchArray(['enabled' => true, 'routes' => ['entrance', 'batch'], 'source' => 'event'])
        ->and($policy->a6Allows($scene['admission'], BadgeRoute::Download))->toBeFalse()
        ->and($policy->a6Allows($scene['admission'], BadgeRoute::Entrance))->toBeTrue();

    // The ticket type before the event: a type that says no is no A6.
    BadgeRule::withoutBrandScope()->where('rule_key', 'like', 'event:%')->delete();
    BadgeRule::withoutBrandScope()->where('rule_key', 'brand')->update(['a6_enabled' => null, 'a6_routes' => null]);

    foreach (['today', 'off'] as $mode) {
        config(['admission.badges.without_rules' => $mode]);

        expect($policy->a6For($scene['admission'])['enabled'])->toBeFalse()
            ->and($policy->handoutFor($scene['admission'])['a6'])->toBe('none');
    }

    // Without any rule the door has nothing new to show.
    BadgeRule::withoutBrandScope()->delete();

    expect($policy->handoutFor($scene['admission'])['configured'])->toBeFalse();
});

it('lets only the operator upload the brand PDF and refuses a bad file with its reason, audited', function (): void {
    Storage::fake('media');
    $brand = $this->withBrand();
    [$operator, $admin] = attendeeConsoleOperator($brand, ['platform.access-admin', 'platform.manage-brands']);
    [, $desk] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.manage-badge-rules'], $operator);
    $url = "http://{$operator->admin_host}/admin/brands/{$brand->getKey()}/badge-rules/pdf";
    $file = fn (string $bytes) => UploadedFile::fake()->createWithContent('badge.pdf', $bytes);

    $this->actingAs($desk)->post($url, ['file' => $file(a6Pdf())])->assertForbidden();
    expect(BadgeRule::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($admin)->post($url, ['file' => $file(a6Pdf(1))])->assertSessionHasErrors('file');
    $this->actingAs($admin)->post($url, ['file' => $file(a6Pdf(2, [210.0, 297.0]))])->assertSessionHasErrors('file');
    expect(BadgeRule::withoutBrandScope()->count())->toBe(0);

    $this->actingAs($admin)->post($url, ['file' => $file(a6Pdf())])->assertSessionHasNoErrors();

    $mediaId = BadgeRule::withoutBrandScope()->where('rule_key', 'brand')->value('a6_media_id');
    expect($mediaId)->not->toBeNull()
        ->and(AuditLogEntry::query()->where('action', 'admission.badge-pdf-set')->where('subject_id', $brand->getKey())->exists())->toBeTrue();

    $this->actingAs($admin)->delete($url)->assertSessionHasNoErrors();
    expect(BadgeRule::withoutBrandScope()->count())->toBe(0)
        ->and(AuditLogEntry::query()->where('action', 'admission.badge-pdf-removed')->exists())->toBeTrue();
});

it('gives the holder and the buyer the download only with the route, and counts the first download once', function (): void {
    $brand = $this->withBrand();
    $scene = a6Scene($this, $brand, ['download']);
    $admission = $scene['admission'];
    $buyer = User::factory()->create();
    $admission->forceFill(['buyer_user_id' => $buyer->id])->save();
    $url = '/my/tickets/'.$admission->id.'/badge.pdf';

    $this->actingAs($scene['holder'])->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->actingAs($buyer)->get($url)->assertOk();
    $this->actingAs($scene['holder'])->get($url)->assertOk();

    $ledger = BadgeIssuance::withoutBrandScope()->where('admission_id', $admission->id)->get();
    expect($ledger)->toHaveCount(1)
        ->and($ledger->first()->only(['medium', 'route', 'reprint']))->toBe(['medium' => 'a6', 'route' => 'download', 'reprint' => false])
        ->and($ledger->first()->document_media_id)->not->toBeNull();

    $this->actingAs(User::factory()->create())->get($url)->assertNotFound();

    $this->actingAs($scene['holder'])->get('/my/tickets/'.$admission->id)->assertInertia(fn (Assert $page) => $page
        ->where('handout.a6', 'download')
        ->where('handout.downloadUrl', "/my/tickets/{$admission->id}/badge.pdf"));

    // Without the route the button is gone and the route refuses.
    $scene['rule']->forceFill(['a6_routes' => ['batch']])->save();

    $this->actingAs($scene['holder'])->get($url)->assertNotFound();
    $this->actingAs($scene['holder'])->get('/my/tickets/'.$admission->id)->assertInertia(fn (Assert $page) => $page
        ->where('handout.a6', 'batch')
        ->where('handout.downloadUrl', null));
});

it('shows no handout and no download on a ticket page where nothing is set', function (): void {
    $scene = a6Scene($this, $this->withBrand(), ['download']);
    BadgeRule::withoutBrandScope()->delete();
    $url = '/my/tickets/'.$scene['admission']->id;

    $this->actingAs($scene['holder'])->get($url)->assertInertia(fn (Assert $page) => $page->where('handout', null));
    $this->actingAs($scene['holder'])->get($url.'/badge.pdf')->assertNotFound();
});

it('prints a ticket from the console even where the rules say no, logged, and refuses without print-badge', function (): void {
    $brand = $this->withBrand();
    $scene = a6Scene($this, $brand, []);
    $scene['rule']->forceFill(['a6_enabled' => false])->save();
    [$operator, $printer] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.print-badge'], null, 'admin.a6-print.test');
    [, $nobody] = attendeeConsoleOperator($brand, ['platform.access-admin'], $operator, 'admin.a6-print.test');
    $url = "http://{$operator->admin_host}/admin/admissions/{$scene['admission']->id}/a6";

    $this->actingAs($nobody)->get($url)->assertForbidden();
    expect(BadgeIssuance::withoutBrandScope()->count())->toBe(0);

    $response = $this->actingAs($printer)->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');

    expect(a6PageCount((string) $response->getContent()))->toBe(2)
        ->and(BadgeIssuance::withoutBrandScope()->where('admission_id', $scene['admission']->id)->first()->only(['medium', 'route']))->toBe(['medium' => 'a6', 'route' => 'console'])
        ->and(AuditLogEntry::query()->where('action', 'admission.a6-printed-against-rule')->where('subject_id', $scene['admission']->id)->exists())->toBeTrue();

    $this->actingAs($printer)->get($url)->assertOk();
    expect(BadgeIssuance::withoutBrandScope()->where('admission_id', $scene['admission']->id)->where('reprint', true)->count())->toBe(1);
});

it('prints a batch as one PDF with a copy per ticket and one ledger line each, only those still missing', function (): void {
    $brand = $this->withBrand();
    $scene = a6Scene($this, $brand, ['batch']);
    $eventId = $scene['eventId'];
    $second = ticketAdmissionFor($eventId, null, ['state' => AdmissionState::Issued]);
    $third = ticketAdmissionFor($eventId, null, ['state' => AdmissionState::Issued]);
    BadgeIssuance::factory()->create(['admission_id' => $third->id, 'medium' => 'a6', 'route' => 'download']);
    [$operator, $printer] = attendeeConsoleOperator($brand, ['platform.access-admin', 'admission.print-badge', 'admission.check-in-attendees'], null, 'admin.a6-batch.test');
    $url = attendeeListUrl($operator, $eventId, ['scope' => 'pending'], '/a6');

    $response = $this->actingAs($printer)->get($url)->assertOk();

    expect(a6PageCount((string) $response->getContent()))->toBe(4)
        ->and(BadgeIssuance::withoutBrandScope()->where('medium', 'a6')->where('route', 'batch')->pluck('admission_id')->sort()->values()->all())
        ->toBe(collect([$scene['admission']->id, $second->id])->sort()->values()->all());

    // Nothing is missing any more: a second print has nothing to print.
    $this->actingAs($printer)->get($url)->assertStatus(422);

    // The whole list is the staff's own choice.
    $all = $this->actingAs($printer)->get(attendeeListUrl($operator, $eventId, ['scope' => 'listed'], '/a6'))->assertOk();
    expect(a6PageCount((string) $all->getContent()))->toBeGreaterThanOrEqual(6);
});

it('queues an A6 job at the first check-in only for a station that prints A6, once, and not after a download', function (): void {
    $brand = $this->withBrand();
    $scene = a6Scene($this, $brand, ['entrance']);

    $job = a6FirstCheckIn($scene['admission'], BadgeMedium::A6);

    expect($job)->not->toBeNull()
        ->and($job->medium)->toBe(BadgeMedium::A6)
        ->and($job->label_station_id)->toBe($scene['station']->id);
    // The label job of the same visitor is independent of it.
    expect(a6FirstCheckIn($scene['admission'], BadgeMedium::Label))->not->toBeNull()
        ->and(LabelJob::withoutBrandScope()->count())->toBe(2);

    // Nothing for a station that never said it prints A6 (clients up to 1.2.0).
    $old = labelStationScene($brand, ['prints' => null]);

    expect(a6FirstCheckIn($old['admission'], BadgeMedium::A6))->toBeNull();

    // Nor where a download already counts as issued.
    $again = labelStationScene($brand, ['prints' => ['label', 'a6']]);
    BadgeIssuance::factory()->create(['admission_id' => $again['admission']->id, 'medium' => 'a6', 'route' => 'download']);

    expect(a6FirstCheckIn($again['admission'], BadgeMedium::A6))->toBeNull();
});

it('hands the A6 job to the station with its document, records the ledger on ack, and keeps old clients away from it', function (): void {
    $brand = $this->withBrand();
    $scene = a6Scene($this, $brand, ['entrance']);
    $job = a6FirstCheckIn($scene['admission'], BadgeMedium::A6);
    $headers = labelStationHeaders($scene['token']);

    $jobs = $this->getJson('/api/label-station/jobs', $headers)->assertOk()->json('jobs');

    expect($jobs)->toHaveCount(1)
        ->and($jobs[0])->toMatchArray(['id' => $job->id, 'medium' => 'a6', 'document_url' => "/api/label-station/jobs/{$job->id}/document"])
        ->and($jobs[0])->not->toHaveKey('label_url')
        ->and($jobs[0]['fields'])->toBe([]);

    $this->get("/api/label-station/jobs/{$job->id}/label.png", $headers)->assertNotFound();
    $pdf = $this->get("/api/label-station/jobs/{$job->id}/document", $headers)->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(a6PageCount((string) $pdf->getContent()))->toBe(2);

    $this->postJson("/api/label-station/jobs/{$job->id}/ack", [], $headers)->assertNoContent();

    expect(BadgeIssuance::withoutBrandScope()->where('admission_id', $scene['admission']->id)->first()->only(['medium', 'route', 'reprint']))->toBe(['medium' => 'a6', 'route' => 'entrance', 'reprint' => false]);

    // A station that never reported `prints` is never handed the job.
    $old = labelStationScene($brand, ['prints' => null]);
    LabelJob::factory()->create(['label_station_id' => $old['station']->id, 'event_id' => $old['eventId'], 'admission_id' => $old['admission']->id, 'medium' => BadgeMedium::A6, 'status' => LabelJobStatus::Pending]);

    expect($this->getJson('/api/label-station/jobs', labelStationHeaders($old['token']))->json('jobs'))->toBe([]);

    // The station reports what it prints; a client that says nothing keeps its answer.
    $this->postJson('/api/label-station/status', ['client_version' => '1.3.0', 'printer_state' => 'idle', 'prints' => ['label', 'a6']], labelStationHeaders($old['token']))->assertNoContent();
    expect($old['station']->fresh()->prints)->toBe(['label', 'a6']);
    $this->postJson('/api/label-station/status', ['client_version' => '1.3.0', 'printer_state' => 'idle'], labelStationHeaders($old['token']))->assertNoContent();
    expect($old['station']->fresh()->prints)->toBe(['label', 'a6']);
});

it('stops a waiting A6 job when the rules no longer give the entrance route', function (): void {
    $scene = a6Scene($this, $this->withBrand(), ['entrance']);
    $job = a6FirstCheckIn($scene['admission'], BadgeMedium::A6);
    $scene['rule']->forceFill(['a6_routes' => ['download']])->save();

    expect($this->getJson('/api/label-station/jobs', labelStationHeaders($scene['token']))->json('jobs'))->toBe([])
        ->and($job->fresh()->status)->toBe(LabelJobStatus::Expired);
});

it('serves the resolved handout table in the entrance feed only once the brand has rules, without personal data', function (): void {
    $brand = $this->withBrand();
    $lane = entranceTestLane();
    $typeId = (string) Str::ulid();
    $headers = entranceTestHeaders($lane['token']);

    // No rule at all: the door shows nothing, as before.
    $this->getJson('/api/entrance/delta', $headers)->assertOk()->assertJsonPath('badge_handouts', null);

    $item = app(StoreMediaUpload::class)->handle($brand->getKey(), UploadedFile::fake()->createWithContent('badge.pdf', a6Pdf()), null, null);
    a6Row($brand, BadgeRule::BRAND, 'brand', ['label_enabled' => true, 'a6_enabled' => true, 'a6_routes' => ['entrance'], 'a6_media_id' => $item->getKey()]);
    a6Row($brand, BadgeRule::TYPE, "type:{$lane['eventId']}:{$typeId}", ['event_id' => $lane['eventId'], 'registration_type_id' => $typeId, 'label_enabled' => false, 'a6_enabled' => false]);
    a6Row($brand, BadgeRule::CREW, 'crew', ['a6_enabled' => false]);
    RegistrationType::factory()->create(['id' => $typeId, 'event_id' => $lane['eventId'], 'name' => 'Day pass']);

    $table = $this->getJson('/api/entrance/delta', $headers)->assertOk()->json('badge_handouts');

    expect($table['default'])->toBe(['label' => true, 'a6' => 'printer'])
        ->and($table['crew'])->toBe(['label' => true, 'a6' => 'none'])
        ->and($table['types'])->toBe([['id' => $typeId, 'name' => 'Day pass', 'label' => false, 'a6' => 'none']])
        ->and(json_encode($table))->not->toContain('Mustermann');
});
