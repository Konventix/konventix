<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Konventix\Extensibility\Http\Middleware\RestrictApiHost;
use Konventix\Platform\ExternalReferences\ExternalReferenceConflict;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(fn () => RestrictApiHost::flush());
afterEach(fn () => RestrictApiHost::flush());

it('renders an unknown route on the API host as problem+json', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    $this->getJson(apiUrl('nothing-here'), apiHeaders($secret))
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 404, 'code' => 'not_found', 'title' => 'Not Found']);
});

it('renders a non-/v1 path on the API host as problem+json', function (): void {
    apiTokenFor(['platform.view-brands']);

    $this->get('https://api.api.test/login')
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'not_found');
});

it('renders validation errors per field', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->post('probe-validation', fn (Request $r) => $r->validate(['name' => 'required']));

    $this->postJson(apiUrl('probe-validation'), [], apiHeaders($secret))
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonStructure(['errors' => ['name']]);
});

it('announces its rate limit on every answer and refuses with 429 beyond it', function (): void {
    config(['extensibility.api.per_minute' => 2]);
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    $this->getJson(apiUrl('me'), apiHeaders($secret))->assertHeader('RateLimit-Limit', '2')->assertHeader('RateLimit-Remaining', '1');
    $this->getJson(apiUrl('me'), apiHeaders($secret))->assertOk();
    $this->getJson(apiUrl('me'), apiHeaders($secret))
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('RateLimit-Limit', '2')
        ->assertHeader('RateLimit-Remaining', '0')
        ->assertHeader('RateLimit-Reset')
        ->assertJsonPath('code', 'rate_limited');
});

it('never leaks a trace outside debug', function (): void {
    config(['app.debug' => false]);
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->get('probe-boom', fn () => throw new RuntimeException('secret detail'));

    $this->getJson(apiUrl('probe-boom'), apiHeaders($secret))
        ->assertStatus(500)
        ->assertJsonPath('code', 'internal_error')
        ->assertJsonMissing(['detail' => 'secret detail']);
});

it('renders a token whose roles were all removed as a coded 403, not an Inertia page', function (): void {
    [$operator, $token, $secret] = apiTokenFor(['platform.view-brands']);
    app(PermissionRegistrar::class)->setPermissionsTeamId($operator->getKey());
    $token->syncRoles([]);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    $this->getJson(apiUrl('me'), apiHeaders($secret))
        ->assertForbidden()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'forbidden')
        ->assertJsonMissing(['detail' => 'no-role']);
});

it('renders an external-reference conflict as 409', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->get('probe-conflict', fn () => throw new ExternalReferenceConflict('already points elsewhere'));

    $this->getJson(apiUrl('probe-conflict'), apiHeaders($secret))
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 409, 'code' => 'external_reference_conflict', 'title' => 'Conflict']);
});

it('renders the in_use marker conflict as 409 in_use and any other conflict generically', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->get('probe-in-use', fn () => throw new ConflictHttpException('in_use'));
    Route::middleware('api-v1')->prefix('v1')->get('probe-other-conflict', fn () => throw new ConflictHttpException('stale'));

    $this->getJson(apiUrl('probe-in-use'), apiHeaders($secret))
        ->assertStatus(409)->assertJson(['status' => 409, 'code' => 'in_use']);
    $this->getJson(apiUrl('probe-other-conflict'), apiHeaders($secret))
        ->assertStatus(409)->assertJson(['code' => 'http_409', 'detail' => 'stale']);
});

it('renders any HttpException carrying a problemCode with that code, on a non-batch route too', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    $coded = new class(422, 'refused by a module') extends HttpException
    {
        public readonly string $problemCode;

        public function __construct(int $status, string $message)
        {
            parent::__construct($status, $message);
            $this->problemCode = 'gross_mismatch';
        }
    };
    Route::middleware('api-v1')->prefix('v1')->get('probe-coded', fn () => throw $coded);

    $this->getJson(apiUrl('probe-coded'), apiHeaders($secret))
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJson(['status' => 422, 'code' => 'gross_mismatch', 'detail' => 'refused by a module']);
});

it('answers a 5xx HttpException with fixed text outside debug and keeps a 4xx message', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->get('probe-503', fn () => throw new HttpException(503, 'db host 10.0.0.7 down'));
    Route::middleware('api-v1')->prefix('v1')->get('probe-418', fn () => throw new HttpException(418, 'short and stout'));

    config(['app.debug' => false]);
    $this->getJson(apiUrl('probe-503'), apiHeaders($secret))
        ->assertStatus(503)->assertJson(['code' => 'http_503', 'detail' => 'Something went wrong.']);
    $this->getJson(apiUrl('probe-418'), apiHeaders($secret))
        ->assertStatus(418)->assertJson(['code' => 'http_418', 'detail' => 'short and stout']);
    // 405 keeps the framework's message
    $this->postJson(apiUrl('me'), [], apiHeaders($secret))->assertStatus(405)->assertJsonPath('code', 'http_405')->assertJsonPath('detail', fn (string $detail): bool => str_contains($detail, 'not supported'));

    config(['app.debug' => true]);
    $this->getJson(apiUrl('probe-503'), apiHeaders($secret))->assertStatus(503)->assertJsonPath('detail', 'db host 10.0.0.7 down');
});
