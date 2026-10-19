<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Platform\Models\Brand;

/**
 * Addendum §5 #3 (Task 5): the token API finds the event window, the plan and
 * the category through Queries that carry the route's capability, so a token
 * without it gets 403 for an id that does not exist — and 404 once it holds
 * it. ResourcesApiTest pins the rest of the contract unchanged.
 *
 * Helper prefixed `apiAuth`: Pest helpers are process-global
 * (.ai/rules/tests.md).
 */
function apiAuthSecret(array $permissions): string
{
    [$operator, , $secret] = apiTokenFor($permissions);
    Brand::factory()->create(['operator_id' => $operator->getKey(), 'slug' => 'sxlan']);

    return $secret;
}

it('answers 403 without the route capability and 404 with it for an id that does not exist', function (string $method, string $path, array $permissions, int $status): void {
    $secret = apiAuthSecret($permissions);
    $ulid = (string) Str::ulid();

    $this->json($method, apiUrl('brands/sxlan/'.str_replace('{id}', $ulid, $path)), [], apiHeaders($secret))->assertStatus($status);
})->with([
    'plans.store without manage-plans' => ['POST', 'events/{id}/plans', ['resources.view-resources'], 403],
    'plans.store with manage-plans' => ['POST', 'events/{id}/plans', ['resources.manage-plans'], 404],
    'plans.publish without manage-plans' => ['POST', 'plans/{id}:publish', ['resources.view-resources'], 403],
    'plans.publish with manage-plans' => ['POST', 'plans/{id}:publish', ['resources.manage-plans'], 404],
    'plans.document without view-resources' => ['GET', 'plans/{id}/document', ['resources.manage-plans'], 403],
    'plans.document with view-resources' => ['GET', 'plans/{id}/document', ['resources.view-resources'], 404],
    'resource-types.store without manage-resource-types' => ['POST', 'events/{id}/resource-types', ['resources.view-resources'], 403],
    'resource-types.store with manage-resource-types' => ['POST', 'events/{id}/resource-types', ['resources.manage-resource-types'], 404],
    'resource-types.index without view-resources' => ['GET', 'events/{id}/resource-types', ['resources.manage-resource-types'], 403],
    'resource-types.index with view-resources' => ['GET', 'events/{id}/resource-types', ['resources.view-resources'], 404],
]);
