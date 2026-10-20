<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Compliance\Models\DataSubjectRequestVerification;
use Konventix\Identity\Models\User;
use Konventix\Platform\Authorization\ActorContext;

it('answers identically whether or not the address is known', function (): void {
    $this->withBrand();
    $known = User::factory()->create(['email' => 'known@example.de']);

    $first = $this->post('/privacy/request', ['email' => $known->email, 'type' => 'export']);
    $second = $this->post('/privacy/request', ['email' => 'stranger@example.de', 'type' => 'export']);

    // Identical status and identical redirect: anything else is an
    // account-enumeration oracle on a public URL (ADR-0050 §5).
    expect($first->getStatusCode())->toBe($second->getStatusCode())
        ->and($first->headers->get('Location'))->toBe($second->headers->get('Location'));
});

it('creates no request until the link is followed', function (): void {
    $this->withBrand();

    $this->post('/privacy/request', ['email' => 'someone@example.de', 'type' => 'export']);

    // The clock must not start before the request exists (ADR-0050 §4).
    expect(DataSubjectRequest::query()->count())->toBe(0)
        ->and(DataSubjectRequestVerification::query()->count())->toBe(1);
});

it('opens the request when the link is followed and spends the token', function (): void {
    $brand = $this->withBrand();
    Storage::fake('exports');
    [$row, $plain] = DataSubjectRequestVerification::issue('someone@example.de', DataSubjectRequestType::Export, $brand->getKey());

    $this->get("/privacy/request/{$plain}")->assertOk();

    $request = DataSubjectRequest::query()->firstOrFail();

    expect($request->subject_email)->toBe('someone@example.de')
        ->and($request->subject_id)->toBeNull()
        ->and($request->filed_on_brand_id)->toBe($brand->getKey())
        // Deletion of the row is the replay guard: the token is spent.
        ->and(DataSubjectRequestVerification::query()->find($row->getKey()))->toBeNull();

    $this->get("/privacy/request/{$plain}")->assertNotFound();
});

it('resolves the address to an account when one exists', function (): void {
    $brand = $this->withBrand();
    Storage::fake('exports');
    $user = User::factory()->create(['email' => 'known@example.de']);
    [, $plain] = DataSubjectRequestVerification::issue('known@example.de', DataSubjectRequestType::Export, $brand->getKey());

    $this->get("/privacy/request/{$plain}")->assertOk();

    // Indistinguishable from a self-service request from here on
    // (ADR-0050 §3).
    expect(DataSubjectRequest::query()->firstOrFail()->subject_id)->toBe($user->getKey());
});

it('opens only one request when the same address verifies the same type twice', function (): void {
    $brand = $this->withBrand();
    Storage::fake('exports');

    // Without this the sync queue would carry the first request all the way
    // to fulfilled before the second link is followed, and there would be
    // nothing open left for the dedup guard to find (mirrors
    // SubjectRequestConsoleTest's self-service equivalent).
    Queue::fake();

    [, $plainOne] = DataSubjectRequestVerification::issue('twice@example.de', DataSubjectRequestType::Export, $brand->getKey());
    $this->get("/privacy/request/{$plainOne}")->assertOk();

    $first = DataSubjectRequest::query()->firstOrFail();

    [, $plainTwo] = DataSubjectRequestVerification::issue('twice@example.de', DataSubjectRequestType::Export, $brand->getKey());
    $response = $this->get("/privacy/request/{$plainTwo}");

    // Still indistinguishable from opening a fresh request: same success
    // page, same deadline — the request already open, not a new one
    // (ADR-0050 §5).
    $response->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('opened.deadline', $first->deadline_at->toDateString()));

    expect(DataSubjectRequest::query()->count())->toBe(1)
        // Token spent either way — a verification round-trip is never left
        // hanging just because it found a request already open.
        ->and(DataSubjectRequestVerification::query()->count())->toBe(0);
});

it('throttles repeated submissions for one address', function (): void {
    $this->withBrand();

    foreach (range(1, 3) as $ignored) {
        $this->post('/privacy/request', ['email' => 'victim@example.de', 'type' => 'export']);
    }

    // Per-address as well as per-IP: per-IP alone lets a distributed
    // sender mail one victim repeatedly (ADR-0050 §5).
    $this->post('/privacy/request', ['email' => 'victim@example.de', 'type' => 'export'])
        ->assertStatus(429);
});

it('runs the public form, its confirmation and the archive download as their named system actors', function (): void {
    $brand = $this->withBrand();
    Storage::fake('exports');
    $actors = [];
    $record = function (string $step) use (&$actors): Closure {
        return function () use (&$actors, $step): void {
            $actors[$step] = app(ActorContext::class)->current()?->id;
        };
    };
    DataSubjectRequestVerification::creating($record('requested'));
    DataSubjectRequest::creating($record('confirmed'));
    DataSubjectRequest::updating($record('archive'));

    $this->post('/privacy/request', ['email' => 'someone@example.de', 'type' => 'export'])->assertRedirect();
    $actors = array_diff_key($actors, ['archive' => 1]);
    $form = $actors['requested'] ?? null;
    [, $plain] = DataSubjectRequestVerification::issue('other@example.de', DataSubjectRequestType::Export, $brand->getKey());
    $this->get("/privacy/request/{$plain}")->assertOk();

    $request = DataSubjectRequest::query()->firstOrFail();
    $request->forceFill(['archive_path' => 'subject-exports/a.json', 'archive_disk' => 'exports', 'archive_expires_at' => now()->addDays(14)])->saveQuietly();
    Storage::disk('exports')->put('subject-exports/a.json', '{"modules":{}}');
    $token = $request->issueArchiveToken();
    $actors = array_diff_key($actors, ['archive' => 1]);
    $this->get("/privacy/request/archive/{$token}")->assertOk();

    expect($form)->toBe('compliance:public-request')
        ->and($actors['confirmed'])->toBe('compliance:public-request')
        ->and($actors['archive'])->toBe('compliance:archive-token');
});
