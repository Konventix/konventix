<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Konventix\Platform\Http\Concerns\ResolvesApiActor;

/**
 * #735: one way for a `/v1` controller to name the caller. A token is its own
 * actor (no user id), a person is the user; a NOT NULL user column refuses a token.
 */
final class ApiActorProbe
{
    use ResolvesApiActor;

    public function show(): array
    {
        return ['user' => $this->actorUserId(), 'token' => $this->calledByToken()];
    }

    public function require(): array
    {
        return ['user' => $this->requireActorUserId()];
    }
}

it('names no user for an API token and says a token called', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->get('probe-actor', [ApiActorProbe::class, 'show']);

    $this->getJson(apiUrl('probe-actor'), apiHeaders($secret))
        ->assertOk()->assertJsonPath('user', null)->assertJsonPath('token', true);
});

it('refuses a token where a person is required', function (): void {
    [, , $secret] = apiTokenFor(['platform.view-brands']);
    Route::middleware('api-v1')->prefix('v1')->get('probe-actor-required', [ApiActorProbe::class, 'require']);

    $this->getJson(apiUrl('probe-actor-required'), apiHeaders($secret))->assertForbidden();
});
