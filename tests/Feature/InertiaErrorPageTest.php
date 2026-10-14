<?php

declare(strict_types=1);

use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Support\Facades\Route;
use Konventix\Platform\Models\Brand;

/**
 * An error answered to an Inertia visit is an error *page* (bootstrap/app.php
 * `respond`), never the HTML document Inertia would put in a modal; a plain
 * request keeps the HTML view.
 */
/**
 * @return array<string, string>
 */
function inertiaErrorHeaders(): array
{
    return [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ];
}

it('answers an Inertia visit to an unknown path with the error page and a 404', function (): void {
    $this->withBrand();

    $response = $this->get('/no-such-page', inertiaErrorHeaders());

    $response->assertNotFound()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'errors/Error')
        ->assertJsonPath('props.status', 404)
        ->assertJsonPath('props.title', 'Not Found');
});

it('translates the error page into the request locale and carries the correlation ID', function (): void {
    $host = 'de-brand.inertia-error.test';
    Brand::factory()->withDomain($host)->create(['locale' => 'de']);

    $response = $this->get("https://{$host}/no-such-page", inertiaErrorHeaders());

    $response->assertNotFound()
        ->assertJsonPath('props.title', 'Nicht gefunden');
    expect($response->json('props.correlationId'))->toBeString()->not->toBeEmpty();
});

it('answers a forbidden Inertia visit with the error page and the exception message', function (): void {
    $this->withBrand();
    Route::middleware('web')->get('/_forbidden-probe', fn () => abort(403, 'Nope'));

    $this->get('/_forbidden-probe', inertiaErrorHeaders())
        ->assertForbidden()
        ->assertJsonPath('component', 'errors/Error')
        ->assertJsonPath('props.status', 403)
        ->assertJsonPath('props.message', 'Nope');
});

it('renders the error page for a matched route with the shared props', function (): void {
    $this->withBrand();
    Route::middleware('web')->get('/_missing-probe', fn () => abort(404));

    $this->get('/_missing-probe', inertiaErrorHeaders())
        ->assertNotFound()
        ->assertJsonPath('component', 'errors/Error')
        ->assertJsonPath('props.status', 404)
        ->assertJsonStructure(['props' => ['footer', 'correlationId']]);
});

it('keeps the HTML error view for a plain request', function (): void {
    $this->withBrand();

    $this->get('/no-such-page')
        ->assertNotFound()
        ->assertHeaderMissing('X-Inertia')
        ->assertSee('<!DOCTYPE html>', escape: false);
});

it('keeps the problem response for an API request', function (): void {
    $this->withBrand();

    $this->getJson('/api/no-such-endpoint')->assertNotFound()->assertJsonMissingPath('component');
});
