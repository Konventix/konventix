<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia;
use Konventix\Competition\Blocks\CompetitionListBlock;
use Konventix\Competition\Blocks\CompetitionParticipantsBlock;
use Konventix\Competition\Blocks\CompetitionSignupCountdownBlock;
use Konventix\Competition\Blocks\CompetitionWidgetBlock;
use Konventix\Competition\Models\Competition;
use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Enums\BlockEditorSurface;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\StaticPage;

/**
 * The editors of the four Competition blocks get their choices from the
 * editor-context hook (D-PLT-15), not by fetching them: the page brand's
 * events that have competitions and its competitions, drafts included, with
 * whether each would be shown today.
 */
it('hands every Competition block editor the brand\'s events and competitions on the page editor', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    $eventId = competitionListedEvent($brand->getKey(), 'SXLan 2027');
    $unlistedEvent = competitionListedEvent($brand->getKey(), 'Invite Only', visibility: 'unlisted');
    // An event without competitions is not offered.
    competitionListedEvent($brand->getKey(), 'No Tournaments Yet');
    $main = Competition::factory()->forEvent($eventId)->create(['name' => 'Main Cup', 'slug' => 'main-cup']);
    $draft = Competition::factory()->forEvent($eventId)->unpublished()->create(['name' => 'Another Draft', 'slug' => 'draft']);
    $hidden = Competition::factory()->forEvent($unlistedEvent)->create(['name' => 'Hidden Cup', 'slug' => 'hidden-cup']);
    $other = Brand::factory()->create(['operator_id' => $brand->operator_id, 'slug' => 'cmp-options-other']);
    $this->withBrand($other);
    $this->activateModule('competition', $other);
    Competition::factory()->forEvent(competitionListedEvent($other->getKey(), 'Foreign Event'))->create(['name' => 'Foreign Cup', 'slug' => 'foreign-cup']);
    $this->withBrand($brand);
    $page = StaticPage::factory()->create(['title' => 'Turniere', 'slug' => 'turniere']);
    [$operator, $editor] = competitionOperator(['platform.access-admin', 'platform.view-static-pages', 'platform.manage-static-pages']);

    $this->actingAs($editor)
        ->get("http://{$operator->admin_host}/admin/pages/{$page->getKey()}/edit")
        ->assertOk()
        ->assertInertia(function (AssertableInertia $response) use ($main, $draft, $hidden, $eventId, $unlistedEvent): void {
            $response->where('types', fn ($types): bool => collect($types)->pluck('key')->intersect(['competition-list', 'competition-widget', 'competition-participants', 'competition-signup-countdown'])->count() === 4);

            foreach (['competition-list', 'competition-widget', 'competition-participants', 'competition-signup-countdown'] as $key) {
                $response->where("context.options.{$key}", [
                    // Events that have competitions, by name; the foreign brand's is not there.
                    'events' => [
                        ['id' => $unlistedEvent, 'name' => 'Invite Only', 'listed' => false, 'competitions' => 1],
                        ['id' => $eventId, 'name' => 'SXLan 2027', 'listed' => true, 'competitions' => 2],
                    ],
                    'competitions' => [
                        ['id' => $draft->id, 'name' => 'Another Draft', 'eventId' => $eventId, 'eventName' => 'SXLan 2027', 'status' => 'draft', 'listed' => true],
                        ['id' => $hidden->id, 'name' => 'Hidden Cup', 'eventId' => $unlistedEvent, 'eventName' => 'Invite Only', 'status' => 'published', 'listed' => false],
                        ['id' => $main->id, 'name' => 'Main Cup', 'eventId' => $eventId, 'eventName' => 'SXLan 2027', 'status' => 'published', 'listed' => true],
                    ],
                ]);
            }
        });
});

it('offers a person who only views pages no options, and reports nothing', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);
    Competition::factory()->forEvent(competitionListedEvent($brand->getKey()))->create();
    $page = StaticPage::factory()->create(['title' => 'Turniere', 'slug' => 'turniere']);
    [$operator, $viewer] = competitionOperator(['platform.access-admin', 'platform.view-static-pages']);
    Exceptions::fake();

    $this->actingAs($viewer)
        ->get("http://{$operator->admin_host}/admin/pages/{$page->getKey()}/edit")
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $response) => $response
            ->missing('context.options.competition-list')
            ->missing('context.options.competition-widget')
            ->missing('context.options.competition-participants')
            ->missing('context.options.competition-signup-countdown'));

    Exceptions::assertNothingReported();
});

it('offers nothing to a footer column or an operator-wide composition', function (): void {
    $brand = $this->withBrand();
    $this->activateModule('competition', $brand);

    foreach ([new CompetitionListBlock, new CompetitionWidgetBlock, new CompetitionParticipantsBlock, new CompetitionSignupCountdownBlock] as $block) {
        expect($block->editorContext(new BlockEditorTarget($brand->getKey(), BlockEditorSurface::FooterColumn)))->toBeNull()
            ->and($block->editorContext(new BlockEditorTarget(null, BlockEditorSurface::Page)))->toBeNull();
    }
});
