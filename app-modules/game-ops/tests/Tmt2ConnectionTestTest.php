<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Konventix\GameOps\Actions\TestConnection;
use Konventix\GameOps\Models\GameOpsConnection;

/**
 * "Test connection" on a TMT2 connection (spec §11): the token against
 * `GET /api/matches`, the outcome recorded on the row, nothing secret in the
 * answer, and the console's TMT2 card offering the button.
 */
beforeEach(function (): void {
    $this->brand = $this->withBrand();
    $this->activateModule('game-ops', $this->brand);
    [$this->operator, $this->user] = gameOpsConsoleOperator(
        $this->brand,
        ['platform.access-admin', 'game-ops.manage-connections'],
    );
    $this->admin = "http://{$this->operator->admin_host}/admin";
    $this->connection = gameOpsTmt2Connection();
});

it('says ok when TMT2 accepts the token', function (): void {
    Http::fake(['tmt2.cs2.svc.cluster.local:8080/api/matches' => Http::response([], 200)]);

    $result = gameOpsDispatch(TestConnection::class, $this->connection);

    expect($result->ok)->toBeTrue()
        ->and($result->outcome)->toBe('ok');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && $request->header('Authorization') === ['Bearer tmt2-test-token']);
});

it('tells a wrong token from an unreachable TMT2 and an error, and records the outcome', function (): void {
    Http::fake(['tmt2.cs2.svc.cluster.local:8080/api/matches' => Http::sequence()
        ->push(['message' => 'Unauthorized', 'echo' => 'tmt2-test-token'], 401)
        ->push(['message' => 'boom'], 500)
        ->pushFailedConnection('cURL error 7 for http://tmt2.cs2.svc.cluster.local:8080 with Bearer tmt2-test-token')]);

    $wrongToken = gameOpsDispatch(TestConnection::class, $this->connection);
    $failed = gameOpsDispatch(TestConnection::class, $this->connection);

    $unreachable = gameOpsDispatch(TestConnection::class, $this->connection);

    expect($wrongToken->ok)->toBeFalse()
        ->and($wrongToken->outcome)->toBe('misconfigured')
        ->and($failed->outcome)->toBe('error')
        ->and($unreachable->outcome)->toBe('unreachable')
        ->and($this->connection->fresh()->last_test_outcome)->toBe('unreachable')
        ->and($this->connection->fresh()->last_tested_at)->not->toBeNull()
        ->and(json_encode([$wrongToken, $failed, $unreachable]))->not->toContain('tmt2-test-token');
});

it('keeps one TMT2 connection per brand: saving a second one updates the first', function (): void {
    Http::fake();

    $this->actingAs($this->user)
        ->put("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/tmt2", [
            'baseUrl' => 'https://tmt.example.org',
            'token' => 'rotated-tmt2-token',
            'webhookBaseUrl' => 'http://konventix-web.konventix.svc.cluster.local:8000',
        ])
        ->assertSessionHasNoErrors();

    $rows = GameOpsConnection::withoutBrandScope()
        ->forBrand((string) $this->brand->getKey())
        ->where('kind', 'tmt2')
        ->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->sole()->getKey())->toBe($this->connection->getKey())
        ->and($rows->sole()->base_url)->toBe('https://tmt.example.org')
        ->and($rows->sole()->secret('token'))->toBe('rotated-tmt2-token');
});

it('shows the test button on the TMT2 card and tests the stored connection from the console', function (): void {
    Http::fake(['tmt2.cs2.svc.cluster.local:8080/api/matches' => Http::response([], 200)]);

    $this->actingAs($this->user)
        ->get("{$this->admin}/game-ops/connections")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->component('admin/game-ops/connections/Index')
            ->where('testable', ['spawnpoint', 'tmt2'])
            ->where('brands.0.cards.1.kind', 'tmt2')
            ->where('brands.0.cards.1.configured', true));

    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/tmt2/test")
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'success');

    expect($this->connection->refresh()->last_test_outcome)->toBe('ok')
        ->and(json_encode(session()->all()))->not->toContain('tmt2-test-token');
});

it('reports a refused TMT2 token on the console as an error toast', function (): void {
    Http::fake(['tmt2.cs2.svc.cluster.local:8080/api/matches' => Http::response(['message' => 'Unauthorized'], 403)]);

    $this->actingAs($this->user)
        ->post("{$this->admin}/game-ops/connections/{$this->brand->getKey()}/tmt2/test")
        ->assertRedirect()
        ->assertSessionHas('inertia.flash_data.toast.type', 'error');

    expect($this->connection->refresh()->last_test_outcome)->toBe('misconfigured');
});

it('tests the connection through the handler that names its kind, not through TMT2 by name (A4)', function (): void {
    $fake = gameOpsFakeHandler();
    $fake->probeOutcome = 'unauthorized';

    $result = gameOpsDispatch(TestConnection::class, $this->connection);

    expect($fake->probed)->toBe([(string) $this->connection->getKey()])
        ->and($result->outcome)->toBe('misconfigured')
        ->and(TestConnection::testableKinds())->toBe(['spawnpoint', 'tmt2']);
});
