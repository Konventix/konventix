<?php

declare(strict_types=1);

use Konventix\Platform\Hub\HubCard;
use Konventix\Platform\Hub\HubLink;
use Konventix\Platform\Navigation\NavigationItem;
use Konventix\Platform\Navigation\NavigationRegistry;

/**
 * Step 5 (R66, umbrella §4.3): every console entry is shown by the Query of
 * its page — the capability the old `permission:` string named — and no
 * entry carries a permission string any more.
 */
function navigationContractEntries(): array
{
    return (new ReflectionProperty(NavigationRegistry::class, 'items'))->getValue(app(NavigationRegistry::class));
}

it('shows each switched entry by its page Query, with the capability its permission named', function (string $module, string $url, string $query, string $capability): void {
    $entry = collect(navigationContractEntries())->first(fn (NavigationItem $item): bool => $item->module === $module && $item->url === $url);

    expect($entry)->not->toBeNull("{$module} {$url} is not registered")
        ->and($entry->query)->toBe($query)
        ->and($query::capability()->value)->toBe($capability);
})->with([
    ['commerce', '/admin/products', 'Konventix\Commerce\Queries\ProductsQuery', 'commerce.view-products'],
    ['commerce', '/admin/orders', 'Konventix\Commerce\Queries\OrdersQuery', 'commerce.view-orders'],
    ['commerce', '/admin/settlement-accounts', 'Konventix\Commerce\Queries\SettlementAccountsQuery', 'commerce.manage-settlement-account'],
    ['commerce', '/admin/bookkeeping', 'Konventix\Commerce\Queries\BookkeepingSettingsQuery', 'commerce.export-bookkeeping'],
    ['commerce', '/admin/coupons', 'Konventix\Commerce\Queries\CouponsQuery', 'commerce.manage-coupons'],
    ['community', '/admin/community/profiles', 'Konventix\Community\Queries\HiddenProfilesQuery', 'platform.moderate-interactions'],
    ['content', '/admin/content', 'Konventix\Content\Queries\EntriesQuery', 'content.view-entries'],
    ['gallery', '/admin/galleries', 'Konventix\Gallery\Queries\GalleriesQuery', 'gallery.manage-galleries'],
    ['game-ops', '/admin/game-ops/games', 'Konventix\GameOps\Queries\GamesQuery', 'game-ops.manage-catalogue'],
    ['game-ops', '/admin/game-ops/connections', 'Konventix\GameOps\Queries\ConnectionsQuery', 'game-ops.manage-connections'],
    ['game-ops', '/admin/game-ops/sessions', 'Konventix\GameOps\Queries\SessionsQuery', 'game-ops.view-sessions'],
    ['game-ops', '/admin/game-ops/servers', 'Konventix\GameOps\Queries\StaticServersQuery', 'game-ops.manage-servers'],
    ['sponsoring', '/admin/sponsors', 'Konventix\Sponsoring\Queries\SponsorsQuery', 'sponsoring.manage-sponsors'],
    ['support', '/admin/support-requests', 'Konventix\Support\Queries\SupportRequestsQuery', 'support.view-requests'],
    ['support', '/admin/support/escalation', 'Konventix\Support\Queries\EscalationSettingsQuery', 'support.manage-escalation'],
    ['messaging', '/admin/notifications/chains', 'Konventix\Messaging\Queries\NoticeChainSettingsQuery', 'messaging.manage-notice-chains'],
]);

it('gates every console entry by a Query, a visibility rule, or nothing at all — never a permission string', function (): void {
    foreach ([NavigationItem::class, HubCard::class, HubLink::class] as $class) {
        expect(property_exists($class, 'permission'))->toBeFalse("{$class} still declares a permission");
    }
});
