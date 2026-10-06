<?php

declare(strict_types=1);

namespace Konventix\GameOps\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\GameOps\Actions\SaveConnection;
use Konventix\GameOps\Actions\TestConnection;
use Konventix\GameOps\Data\ConnectionBrandData;
use Konventix\GameOps\Data\ConnectionCardData;
use Konventix\GameOps\Data\ConnectionInput;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Queries\ConnectionsQuery;
use Konventix\GameOps\Servers\TemplateCatalog;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelection;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: each brand's Spawnpoint and TMT2 connection (design §11
 * "Connections", D-GOP-07). One record per brand and kind, so the selection
 * preselects (the selected brand comes first) instead of filtering — the
 * mail settings' shape (D-SEL-01).
 *
 * Dispatcher-only (D-GOP-15). Secrets are write-only: the cards say whether
 * each is set, never what it is.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
final class ConnectionAdminController
{
    use ScopesToOperator;

    public function index(ActionDispatcher $dispatcher, ConsoleScope $scope, ConsoleSelection $selection): Response
    {
        $brandIds = $this->operatorBrandIds();
        $rows = $dispatcher->query(ConnectionsQuery::class, $brandIds)->get();

        abort_if($brandIds === [], 404);

        $byBrandAndKind = $rows->keyBy(static fn (GameOpsConnection $connection): string => $connection->brand_id.'|'.$connection->kind->value);

        $brands = $selection->selectedFirst($scope->brands())
            ->filter(static fn (Brand $brand): bool => in_array((string) $brand->getKey(), $brandIds, true))
            ->map(static fn (Brand $brand): ConnectionBrandData => new ConnectionBrandData(
                id: (string) $brand->getKey(),
                name: $brand->name,
                cards: array_map(
                    static fn (ConnectionKind $kind): ConnectionCardData => ConnectionCardData::ofConnection(
                        (string) $brand->getKey(),
                        $brand->name,
                        $kind,
                        $byBrandAndKind->get($brand->getKey().'|'.$kind->value),
                    ),
                    ConnectionKind::cases(),
                ),
            ))
            ->values();

        $spawnpointBrandIds = $rows
            ->filter(static fn (GameOpsConnection $connection): bool => $connection->kind === ConnectionKind::Spawnpoint)
            ->map(static fn (GameOpsConnection $connection): string => $connection->brand_id)
            ->values()
            ->all();

        return Inertia::render('admin/game-ops/connections/Index', [
            'brands' => ConnectionBrandData::collect($brands->all()),
            'selectedBrandId' => $selection->brandId(),
            // The kinds "Test connection" supports; the page shows the button
            // on a stored card of one of them.
            'testable' => TestConnection::testableKinds(),
            // Spawnpoint's templates per brand, asked after the page is up
            // (an external call, cached ten minutes). Null: not connected or
            // not answering; the card says so.
            'templates' => Inertia::optional(static function () use ($spawnpointBrandIds): array {
                $catalog = app(TemplateCatalog::class);

                return array_combine($spawnpointBrandIds, array_map($catalog->forBrand(...), $spawnpointBrandIds));
            }),
        ]);
    }

    public function update(Request $request, string $brand, string $kind, ActionDispatcher $dispatcher): RedirectResponse
    {
        $connectionKind = ConnectionKind::tryFrom($kind);

        abort_if($connectionKind === null, 404);

        // The brand first, the payload second: validating first would let a
        // sibling brand answer a validation redirect instead of 404 (#370).
        $this->ensureOperatorOwnsBrand($brand);

        $dispatcher->dispatch(SaveConnection::class, $brand, $connectionKind, ConnectionInput::validateAndCreate($request->all()));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Connection saved.')]);

        return to_route('admin.game-ops.connections.index');
    }

    /**
     * "Test connection" (spec §11): the stored connection of one brand and
     * kind, tested against what is stored. The brand first (404 outside the
     * scope, the "module not enabled" page for a visible brand with GameOps
     * off), then the dispatcher-only read and write (D-GOP-15).
     */
    public function test(string $brand, string $kind, ActionDispatcher $dispatcher): RedirectResponse
    {
        $connectionKind = ConnectionKind::tryFrom($kind);

        abort_if($connectionKind === null || ! in_array($connectionKind->value, TestConnection::testableKinds(), true), 404);

        $this->ensureOperatorOwnsBrand($brand);

        /** @var GameOpsConnection $connection */
        $connection = $dispatcher->query(ConnectionsQuery::class, [$brand])
            ->where('kind', $connectionKind->value)
            ->firstOrFail();

        $result = $dispatcher->dispatch(TestConnection::class, $connection);

        Inertia::flash('toast', ['type' => $result->ok ? 'success' : 'error', 'message' => $result->message]);

        return to_route('admin.game-ops.connections.index');
    }
}
