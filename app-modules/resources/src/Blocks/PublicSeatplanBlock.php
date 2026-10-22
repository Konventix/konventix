<?php

declare(strict_types=1);

namespace Konventix\Resources\Blocks;

use Konventix\Platform\Blocks\BlockEditorTarget;
use Konventix\Platform\Blocks\BlockType;
use Konventix\Platform\Blocks\HasBlockEditor;
use Konventix\Platform\Blocks\ProvidesEditorContext;
use Konventix\Platform\Blocks\ResolvesBlockProps;
use Konventix\Platform\Blocks\ViewerIndependent;
use Konventix\Resources\Data\PublicSeatplanBlockData;
use Konventix\Resources\Data\PublicSeatplanEditorOptionsData;
use Konventix\Resources\Data\PublicSeatplanEditorPlanData;
use Konventix\Resources\Data\PublicSeatplanResolvedData;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceEventWindow;
use Konventix\Resources\Support\PublicSeatplanReader;
use Spatie\LaravelData\Data;

/**
 * Resources' static-page block (D-RES-07): one published plan of one event on
 * any page the editor composes — the read-only seat plan with free, occupied
 * and blocked places, the categories' colours, an accessible list of every
 * place, and for a signed-in ticket holder their own seat and the way to the
 * booking picker.
 *
 * Resources owns it because Resources owns the plan and its occupancy; the
 * module's SPEC used to hand "public brand pages that embed a seat plan" to
 * Platform and Content, which D-RES-07 corrects. Platform sees only a
 * `BlockType` (ADR-0003), and the stored payload is the event's ULID, the
 * plan's ULID and three switches.
 *
 * One plan per block: several floors are several blocks. The block's props
 * are tiny — the plan has up to ~2000 elements, so geometry and occupancy are
 * fetched by the browser from two cached endpoints (`PublicSeatplanController`)
 * and never travel as an SSR prop.
 *
 * It owes the listing rule `/shop` owes, because a static page is addressed
 * by no event: a plan that is not published, or whose event is a draft,
 * unlisted or archived, resolves to `found: false` and renders nothing
 * (`PublicSeatplanReader::openPlan()`, over this module's own projection of
 * Event's listing state — ADR-0004).
 *
 * Viewer-independent (D-PLT-15): the props are the plan's name and three
 * addresses, the same for everyone. The viewer's own seat is a client fetch
 * from the authenticated `mineUrl`, so the shared rendering never holds it.
 * No `LimitsCacheTtl`: nothing flips on the clock, and a published or
 * withdrawn plan reaches the page within the composition's cache window, the
 * same as for `tickets-for-event`.
 */
final class PublicSeatplanBlock implements BlockType, HasBlockEditor, ProvidesEditorContext, ResolvesBlockProps, ViewerIndependent
{
    public function key(): string
    {
        return 'public-seatplan';
    }

    public function module(): string
    {
        return 'resources';
    }

    public function component(): string
    {
        return 'resources/blocks/PublicSeatplanBlock';
    }

    public function dataClass(): string
    {
        return PublicSeatplanBlockData::class;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolve(array $data): array
    {
        $payload = PublicSeatplanBlockData::from($data);

        // `BelongsToBrand`'s global scope restricts both reads to the current
        // brand, so a stale or cross-brand ULID resolves to null rather than
        // to another brand's plan.
        $plan = app(PublicSeatplanReader::class)->openPlan($payload->eventId, $payload->planId);

        if ($plan === null) {
            return PublicSeatplanResolvedData::notFound()->toArray();
        }

        return PublicSeatplanResolvedData::ofPlan($plan, $payload)->toArray();
    }

    public function label(): string
    {
        return __('Public seat plan');
    }

    public function editorComponent(): string
    {
        return 'resources/blocks/editors/PublicSeatplanEditor';
    }

    /**
     * @return array<string, mixed>
     */
    public function defaultData(): array
    {
        return [
            'eventId' => '',
            'planId' => '',
            'showLegend' => true,
            'showStations' => true,
            'showAnnotations' => true,
        ];
    }

    /**
     * The brand's published plans, with whether each one's event may be named
     * on a public page yet. Read through this module's own models under the
     * composition's brand (ADR-0004); nothing to offer on an operator-wide
     * footer column, which accepts no module block anyway.
     */
    public function editorContext(BlockEditorTarget $target): ?Data
    {
        if ($target->brandId === null) {
            return null;
        }

        $listed = array_flip(array_map(
            strval(...),
            ResourceEventWindow::query()->listedPublicly()->pluck('event_id')->all(),
        ));

        return new PublicSeatplanEditorOptionsData(
            plans: array_values(Plan::query()
                ->whereNotNull('published_at')
                ->orderBy('name')
                ->get(['id', 'event_id', 'name', 'floor_label'])
                ->map(static fn (Plan $plan): PublicSeatplanEditorPlanData => new PublicSeatplanEditorPlanData(
                    id: $plan->id,
                    eventId: $plan->event_id,
                    name: $plan->name,
                    floorLabel: $plan->floor_label,
                    eventListed: isset($listed[$plan->event_id]),
                ))
                ->all()),
        );
    }
}
