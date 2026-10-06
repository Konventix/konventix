<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use Konventix\Event\Models\Event;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * A brand's sponsor (event sponsors design §3): "Hexatech", wearing the
 * `sponsor-hexatech` image `DemoMediaSeeder` already puts in every brand's
 * library, created through the real Action so the logo is measured and its
 * usage recorded. "Northwind" stays unreferenced on purpose — the library's
 * deletable case.
 *
 * Only for an archetype that runs Sponsoring (the LAN); idempotent per
 * brand.
 */
final class DemoSponsoringSeeder
{
    public function __construct(
        private readonly ActionDispatcher $dispatcher,
    ) {}

    /**
     * @param  array<string, MediaItem>  $media  keyed by definition key
     */
    public function handle(Brand $brand, array $media): void
    {
        $logo = $media['sponsor-hexatech'] ?? null;

        if ($logo === null || Sponsor::query()->exists()) {
            return;
        }

        $this->system()->dispatch(CreateSponsor::class, (string) $brand->getKey(), SponsorInput::from([
            'name' => 'Hexatech',
            'url' => 'https://hexatech.example',
            'logoMediaId' => (string) $logo->getKey(),
            'logoDarkMediaId' => null,
            'description' => "Hexatech builds the switches this LAN runs on.\n\nFind them at the network desk.",
            'active' => true,
        ]));
    }

    /**
     * The converted Actions authorize (ADR-0015): the seed writes as a named
     * system actor, which passes the row rule and shows in the audit trail.
     */
    private function system(): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system('sponsoring:demo-seed'));
    }

    /**
     * The brand's sponsors chosen for its first event, so the event page,
     * the hub card and Event › Sponsors have something to show. Idempotent:
     * an event that already has a selection keeps it.
     */
    public function selectFor(?Event $event): void
    {
        if ($event === null) {
            return;
        }

        $summary = EventSummary::query()->where('event_id', $event->getKey())->first();

        if ($summary === null || EventSponsor::query()->where('event_id', $event->getKey())->exists()) {
            return;
        }

        $this->system()->dispatch(SyncEventSponsors::class, $summary, array_values(Sponsor::query()->orderBy('name')->pluck('id')->map(strval(...))->all()));
    }
}
