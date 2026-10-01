<?php

declare(strict_types=1);

use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use Konventix\Commerce\Data\Imports\ImportOrderData;
use Konventix\Extensibility\OpenApi\DataSchemaBuilder;
use Konventix\Extensibility\OpenApi\OpenApiGenerator;
use Konventix\Identity\Data\Imports\ImportAccountData;
use Konventix\Registration\Data\Imports\ImportRegistrationTypeData;
use Konventix\Registration\Data\QuotaData;

it('describes every /v1 route', function (): void {
    $document = app(OpenApiGenerator::class)->generate();
    $described = [];

    foreach ($document['paths'] as $path => $item) {
        foreach (array_keys($item) as $method) {
            $described[] = strtoupper($method).' /v1'.$path;
        }
    }

    // Colon action segments and `where()` constraints do not change a route's
    // uri, so the generator and this test agree on the literal path.
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'v1/'))
        ->flatMap(fn ($route) => collect($route->methods())
            ->reject(fn ($method) => $method === 'HEAD')
            ->map(fn ($method) => $method.' /'.preg_replace('/\{(\w+)\?\}/', '{$1}', $route->uri())))
        ->values()->all();

    expect($routes)->not->toBe([])
        ->and(array_diff($routes, $described))->toBe([])
        ->and(array_diff($described, $routes))->toBe([]);
});

it('matches the committed openapi.json', function (): void {
    $this->artisan('api:openapi', ['--check' => true])->assertSuccessful();
});

it('is byte-stable whatever order the routes were registered in', function (): void {
    $original = Route::getRoutes();
    $json = app(OpenApiGenerator::class)->toJson();

    $reversed = new RouteCollection;
    foreach (array_reverse($original->getRoutes()) as $route) {
        $reversed->add($route);
    }

    Route::setRoutes($reversed);

    try {
        expect(app(OpenApiGenerator::class)->toJson())->toBe($json);
    } finally {
        Route::setRoutes($original);
    }
});

it('describes a Data payload with nullable, enum and nested types', function (): void {
    $schema = app(DataSchemaBuilder::class)->for(QuotaData::class);

    expect($schema['properties']['capacity']['type'])->toBe('integer')
        ->and($schema['properties']['resourceTypeId']['type'])->toBe(['string', 'null'])
        ->and($schema['required'])->toBe(['name', 'capacity']);
});

it('resolves enums, dates, nested Data and typed lists', function (): void {
    $builder = app(DataSchemaBuilder::class);
    $type = $builder->for(ImportRegistrationTypeData::class);
    $account = $builder->for(ImportAccountData::class);
    $order = $builder->for(ImportOrderData::class);

    expect($type['properties']['settlement']['enum'])->toBeArray()->not->toBeEmpty()
        ->and($type['properties']['maxQuantityPerRegistration']['type'])->toBe(['integer', 'null'])
        ->and($type['properties']['grants']['items'])->toBe(['$ref' => '#/components/schemas/GrantData'])
        ->and($account['properties']['createdAt'])->toBe(['type' => 'string', 'format' => 'date-time'])
        ->and($order['properties']['lines']['items'])->toBe(['$ref' => '#/components/schemas/ImportOrderLineData'])
        ->and($builder->schemas())->toHaveKeys(['GrantData', 'ImportOrderLineData']);
});

it('declares the shared schemas, the security scheme and the server variable', function (): void {
    $document = app(OpenApiGenerator::class)->generate();

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['servers'][0]['url'])->toBe('https://{apiHost}/v1')
        ->and($document['servers'][0]['variables']['apiHost']['default'])->not->toBe('')
        ->and($document['components']['securitySchemes']['bearer']['scheme'])->toBe('bearer')
        ->and($document['components']['schemas'])->toHaveKeys(['Problem', 'BatchItemResult'])
        ->and($document['components']['schemas']['BatchItemResult']['properties']['status']['enum'])->toBe(['created', 'existing', 'failed']);
});

it('answers every operation with the problem responses and resolvable references', function (): void {
    $document = app(OpenApiGenerator::class)->generate();
    $json = json_encode($document, JSON_THROW_ON_ERROR);

    preg_match_all('/"\$ref":"#\/components\/schemas\/(\w+)"/', $json, $matches);
    foreach (array_unique($matches[1]) as $name) {
        expect($document['components']['schemas'])->toHaveKey($name);
    }

    foreach ($document['paths'] as $path => $item) {
        foreach ($item as $method => $operation) {
            expect($operation['summary'] ?? '')->not->toBe('', "$method $path has no summary")
                ->and($operation['responses'])->toHaveKeys(['401', '403', '429'])
                ->and($operation['security'])->toBe([['bearer' => []]]);
        }
    }
});

it('serves the committed document behind the token stack', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    $this->getJson(apiUrl('openapi.json'))->assertUnauthorized();

    $response = $this->getJson(apiUrl('openapi.json'), apiHeaders($secret))->assertOk();

    expect($response->getContent())->toBe(file_get_contents(base_path('docs/api/openapi.json')));
});

it('keeps problem codes open and offers no dry run on a GET', function (): void {
    $document = app(OpenApiGenerator::class)->generate();

    expect($document['components']['schemas']['Problem']['properties']['code']['anyOf'])->toHaveCount(2)
        ->and($document['components']['schemas']['BatchItemResult']['properties']['problem']['properties']['code']['anyOf'][1]['pattern'])->toBe('^http_\d{3}$')
        ->and($document['paths']['/brands']['get']['responses']['400'] ?? null)->toBeNull()
        ->and($document['paths']['/me']['get']['responses'])->not->toHaveKey('400')
        ->and($document['paths']['/brands/{brand}/plans/{plan}/document']['get']['responses']['200']['content'])->toHaveKey('application/json');
});

it('checks a real answer against its declared shape', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);

    expectMatchesOpenApi($this->getJson(apiUrl('me'), apiHeaders($secret))->assertOk(), 'GET', '/me');
});
