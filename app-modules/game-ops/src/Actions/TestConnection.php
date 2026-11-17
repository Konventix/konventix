<?php

declare(strict_types=1);

namespace Konventix\GameOps\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
use Konventix\GameOps\Actions\Concerns\AuthorizesBrandRows;
use Konventix\GameOps\Data\ConnectionTestData;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Enums\Permission;
use Konventix\GameOps\Matches\MatchHandlerResolver;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Servers\ProviderMisconfigured;
use Konventix\GameOps\Servers\ProviderRejected;
use Konventix\GameOps\Servers\ProviderUnavailable;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointClient;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointDriver;
use Konventix\GameOps\Servers\Spawnpoint\SpawnpointToken;
use Konventix\GameOps\Servers\TemplateCatalog;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use RuntimeException;

/**
 * "Test connection" on the console (spec §11). For Spawnpoint: drop the
 * cached token and the cached templates, fetch a fresh token from
 * Authentik and list `/v1/templates`, so a rotated or wrong secret shows
 * now and not at the next match. The outcome and the time are stored on
 * the row. The row check is `AuthorizesBrandRows` (the connection's brand
 * in the console scope with GameOps on), as on `SaveConnection`.
 *
 * `testableKinds()` is the one list of kinds this Action can test; the
 * route constraint and the console's `testable` prop both read it, so a
 * kind joins the console by joining here: a match handler's connection kind
 * is tested through the handler's own `probe()` (A4, #782).
 *
 * The external calls run outside any transaction; the one write after
 * them is a single-row update.
 */
final class TestConnection implements AuthorizesRows, AuthorizingAction
{
    use AuthorizesBrandRows;

    public function __construct(
        private readonly SpawnpointToken $tokens,
        private readonly SpawnpointClient $client,
        private readonly MatchHandlerResolver $handlers,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageConnections;
    }

    /**
     * @return list<string> `ConnectionKind` values
     */
    public static function testableKinds(): array
    {
        return [
            ConnectionKind::Spawnpoint->value,
            ...array_map(static fn (ConnectionKind $kind): string => $kind->value, app(MatchHandlerResolver::class)->connectionKinds()),
        ];
    }

    public function handle(GameOpsConnection $connection): ConnectionTestData
    {
        [$outcome, $message] = match ($connection->kind) {
            ConnectionKind::Spawnpoint => $this->spawnpoint($connection),
            default => $this->handler($connection),
        };

        $testedAt = CarbonImmutable::now();
        $connection->forceFill(['last_tested_at' => $testedAt, 'last_test_outcome' => $outcome])->save();

        return new ConnectionTestData($outcome === 'ok', $outcome, $message, $testedAt->toIso8601String());
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function spawnpoint(GameOpsConnection $connection): array
    {
        $this->tokens->forget($connection);
        cache()->forget(SpawnpointDriver::templatesCacheKey($connection));
        cache()->forget(TemplateCatalog::outageCacheKey($connection));

        try {
            $items = (array) $this->client->send($connection, 'test', 'GET', '/v1/templates')->json('items', []);

            return ['ok', __('Connected. Spawnpoint offers :count templates.', ['count' => count($items)])];
        } catch (ProviderMisconfigured $e) {
            return ['misconfigured', $e->getMessage()];
        } catch (ProviderUnavailable $e) {
            return ['unreachable', $e->getMessage()];
        } catch (ProviderRejected|RuntimeException $e) {
            return ['error', $e instanceof ProviderRejected ? $e->getMessage() : __('Spawnpoint gave an answer GameOps does not understand.')];
        }
    }

    /**
     * A match handler's probe (TMT2: the token against `GET /api/matches`).
     * The message names what to fix; it never repeats the token or the URL's credentials.
     * `handle()` records the outcome on the row.
     *
     * @return array{0: string, 1: string}
     */
    private function handler(GameOpsConnection $connection): array
    {
        $handler = $this->handlers->forConnection($connection->kind);

        if ($handler === null) {
            return ['error', __('No match handler uses this connection.')];
        }

        // The probe's words, in the vocabulary `ConnectionTestData` documents
        // (the card renders only those).
        return match ($handler->probe($connection)) {
            'ok' => ['ok', __('TMT2 answered and accepted the token.')],
            'unauthorized' => ['misconfigured', __('TMT2 refused the token.')],
            'unreachable' => ['unreachable', __('TMT2 did not answer at this address.')],
            default => ['error', __('TMT2 answered with an error.')],
        };
    }
}
