<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Competition;

use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Event\Models\Event;
use Konventix\Sponsoring\Actions\CreateSponsor;
use Konventix\Sponsoring\Actions\SyncCompetitionSponsors;
use Konventix\Sponsoring\Actions\SyncEventSponsors;
use Konventix\Sponsoring\Data\SponsorInput;
use Konventix\Sponsoring\Models\CompetitionSponsor;
use Konventix\Sponsoring\Models\CompetitionSummary;
use Konventix\Sponsoring\Models\EventSponsor;
use Konventix\Sponsoring\Models\EventSummary;
use Konventix\Sponsoring\Models\Sponsor;

/**
 * The demo brand's four sponsors (STORY.md "Sponsors", interface table:
 * **Hexatech**, **Northwind Energy**, **Byteforge**, **Pixelwerk**) and who
 * presents which event and competition.
 *
 * Pixelwerk is inactive: a former sponsor. It is still chosen for the two
 * past editions, which is D-SPO-04 in use — an ended event keeps showing
 * the sponsors it had, active or not, while the running and coming events
 * show active ones only (`Support\VisibleSponsors`).
 *
 * Everything goes through Sponsoring's Actions as `sponsoring:showcase-seed`;
 * the selections need Sponsoring's own read models of the event and the
 * competition (`EventCreated`, `CompetitionCreated`), which the live events
 * fill — no backfill. Idempotent: a sponsor by name, an event's or a
 * competition's selection once it has one.
 */
final class ShowcaseSponsors
{
    public const string HEXATECH = 'Hexatech';

    public const string NORTHWIND = 'Northwind Energy';

    public const string BYTEFORGE = 'Byteforge';

    public const string PIXELWERK = 'Pixelwerk';

    public function __construct(private readonly ShowcaseSponsorLogos $logos) {}

    public function setUp(ShowcaseContext $context): void
    {
        $brandId = (string) $context->brand()->getKey();
        $media = $context->media();

        foreach ($this->definitions() as $name => [$slug, $url, $colour, $active, $description, $lightKey]) {
            if (Sponsor::query()->where('name', $name)->exists()) {
                continue;
            }

            $light = ($lightKey !== null ? ($media[$lightKey] ?? null) : null)
                ?? $this->logos->logo($brandId, $slug, $name, $colour, dark: false);
            $dark = $this->logos->logo($brandId, $slug, $name, $colour, dark: true);

            $context->as('sponsoring')->dispatch(CreateSponsor::class, $brandId, SponsorInput::from([
                'name' => $name,
                'url' => $url,
                'logoMediaId' => (string) $light->getKey(),
                'logoDarkMediaId' => (string) $dark->getKey(),
                'description' => $description,
                'active' => $active,
            ]));
        }
    }

    /**
     * The event's sponsor wall, per stage. Skipped for the draft, and for
     * an event that already has a selection.
     */
    public function selectForEvent(ShowcaseContext $context, Event $event, ShowcaseStage $stage): void
    {
        $names = match ($stage) {
            ShowcaseStage::Archived => [self::HEXATECH, self::PIXELWERK],
            ShowcaseStage::Concluded => [self::HEXATECH, self::NORTHWIND, self::BYTEFORGE, self::PIXELWERK],
            ShowcaseStage::Live, ShowcaseStage::Presale => [self::HEXATECH, self::NORTHWIND, self::BYTEFORGE],
            ShowcaseStage::Announced => [self::HEXATECH, self::NORTHWIND],
            ShowcaseStage::Cancelled => [self::BYTEFORGE],
            ShowcaseStage::Planning => [],
        };

        $summary = EventSummary::query()->where('event_id', $event->getKey())->first();

        if ($names === [] || $summary === null || EventSponsor::query()->where('event_id', $event->getKey())->exists()) {
            if ($names !== [] && $summary === null) {
                $context->note("competition: event sponsors of {$event->slug} skipped, Sponsoring's event summary missing");
            }

            return;
        }

        $context->as('sponsoring')->dispatch(SyncEventSponsors::class, $summary, $this->ids($names));
    }

    /**
     * A competition's "Sponsored by" row.
     *
     * @param  list<string>  $names
     */
    public function selectForCompetition(ShowcaseContext $context, string $competitionId, array $names): void
    {
        $summary = CompetitionSummary::query()->where('competition_id', $competitionId)->first();

        if ($summary === null || CompetitionSponsor::query()->where('competition_id', $competitionId)->exists()) {
            return;
        }

        $context->as('sponsoring')->dispatch(SyncCompetitionSponsors::class, $summary, $this->ids($names));
    }

    /** The sponsor's ULID by name, or null when it is not there. */
    public function id(string $name): ?string
    {
        $id = Sponsor::query()->where('name', $name)->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function ids(array $names): array
    {
        return array_values(array_filter(array_map($this->id(...), $names)));
    }

    /**
     * Name => slug, website, colour, active, description, the light logo's
     * `DemoMediaSeeder` key where it has one.
     *
     * @return array<string, array{string, string, array{int, int, int}, bool, string, string|null}>
     */
    private function definitions(): array
    {
        return [
            self::HEXATECH => [
                'hexatech',
                'https://hexatech.example',
                [37, 99, 235],
                true,
                "Hexatech baut die Switches, auf denen die Demo-LAN läuft.\n\nDu findest das Team am Technik-Tisch neben der Bühne.",
                'sponsor-hexatech',
            ],
            self::NORTHWIND => [
                'northwind',
                'https://northwind-energy.example',
                [16, 185, 129],
                true,
                'Northwind Energy liefert den Ökostrom für Halle, Bühne und jeden einzelnen Platz.',
                'sponsor-northwind',
            ],
            self::BYTEFORGE => [
                'byteforge',
                'https://byteforge.example',
                [234, 88, 12],
                true,
                'Byteforge stellt die Turnierrechner und die Headsets für das CS2-Finale.',
                null,
            ],
            self::PIXELWERK => [
                'pixelwerk',
                'https://pixelwerk.example',
                [217, 70, 239],
                false,
                'Pixelwerk hat die ersten Demo-LANs mit Monitoren unterstützt. Ehemaliger Sponsor.',
                null,
            ],
        ];
    }
}
