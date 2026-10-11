<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Konventix\GameOps\Matches\HandlerRejected;
use Konventix\GameOps\Matches\MatchSide;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;
use Konventix\GameOps\Matches\Tmt2\Tmt2Text;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;

/**
 * The map pool is filtered on our side (#430-5): a name that filters down to
 * nothing is no map, and the pool size check runs on what is sent.
 */
beforeEach(function (): void {
    $this->withBrand();
});

/** @param  list<string>  $pool */
function tmt2TextConfigure(array $pool, int $bestOf): string
{
    return app(Tmt2MatchHandler::class)->configure(
        gameOpsTmt2Connection(),
        new MatchSpec(
            sessionId: '01JSESSION0000000000000000',
            sides: [
                new MatchSide('01JENTRANTA000000000000000', 'Alpha', ['76561198000000001']),
                new MatchSide('01JENTRANTB000000000000000', 'Bravo', ['76561198000000002']),
            ],
            bestOf: $bestOf,
            mapPool: $pool,
        ),
        new ServerEndpoint('10.99.142.111', 27015, 27020),
        new ServerCredentials('rcon-secret-4711', 'sxlan-4711'),
        new WebhookTarget('http://konventix-web.konventix.svc.cluster.local:8000/hook', ['X-Konventix-Session-Token' => 't']),
    );
}

it('strips a map name to a path-ish token and may leave it empty', function (): void {
    expect(Tmt2Text::mapName('de_dust2"; quit'))->toBe('de_dust2quit')
        ->and(Tmt2Text::mapName('Дом ;"'))->toBe('');
});

it('drops a map that filters down to nothing and rechecks the pool size', function (): void {
    Http::fake();

    // Three names, one of them nothing but unsafe characters: only two maps
    // are left, which cannot play a best of three.
    expect(fn () => tmt2TextConfigure(['de_dust2', ';;;', 'de_nuke'], 3))
        ->toThrow(HandlerRejected::class);

    Http::assertNothingSent();
});

it('sends only the maps that survived the filter', function (): void {
    Http::fake([
        'tmt2.cs2.svc.cluster.local:8080/api/matches?*' => Http::response([], 200),
        'tmt2.cs2.svc.cluster.local:8080/api/matches' => Http::response(['id' => 'tmt-1'], 201),
    ]);

    expect(tmt2TextConfigure(['de_dust2', '"', 'de_nuke', 'de_mirage'], 1))->toBe('tmt-1');

    Http::assertSent(fn (Request $request): bool => $request->method() !== 'POST'
        || $request->data()['mapPool'] === ['de_dust2', 'de_nuke', 'de_mirage']);
});
