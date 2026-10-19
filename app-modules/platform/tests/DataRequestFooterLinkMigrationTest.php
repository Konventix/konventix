<?php

declare(strict_types=1);

use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\Operator;

/**
 * #532: the data migration that links the public data-request form from
 * every operator's footer — once, after the existing rows, and never twice.
 */
function runDataRequestFooterMigration(): void
{
    $migration = require base_path('app-modules/platform/database/migrations/2026_10_19_120000_add_data_request_footer_link.php');

    $migration->up();
}

it('adds one operator-wide data-request link after the existing rows', function (): void {
    $operator = Operator::factory()->create();
    FooterLink::factory()->create(['operator_id' => $operator->getKey(), 'position' => 4, 'label' => 'Impressum']);

    runDataRequestFooterMigration();

    $link = FooterLink::query()->where('operator_id', $operator->getKey())->where('url', '/privacy/request')->sole();

    expect($link->label)->toBe('Meine Daten anfragen')
        ->and($link->brand_id)->toBeNull()
        ->and($link->position)->toBe(5)
        ->and($link->opens_in_new_tab)->toBeFalse();
});

it('leaves an operator that already links the form alone and is safe to run twice', function (): void {
    $linked = Operator::factory()->create();
    FooterLink::factory()->create(['operator_id' => $linked->getKey(), 'url' => '/privacy/request', 'label' => 'Datenanfrage']);
    $other = Operator::factory()->create();

    runDataRequestFooterMigration();
    runDataRequestFooterMigration();

    expect(FooterLink::query()->where('operator_id', $linked->getKey())->where('url', '/privacy/request')->pluck('label')->all())->toBe(['Datenanfrage'])
        ->and(FooterLink::query()->where('operator_id', $other->getKey())->where('url', '/privacy/request')->count())->toBe(1);
});

it('shows the new link in the footer of a brand whose footer was already cached', function (): void {
    $brand = $this->withBrand();

    $this->get('/')->assertOk();

    runDataRequestFooterMigration();

    $this->get('/')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where(
            'footer.links',
            fn ($links): bool => collect($links)->contains(fn ($link): bool => $link['url'] === '/privacy/request'),
        ));

    expect($brand->operator_id)->not->toBeNull();
});
