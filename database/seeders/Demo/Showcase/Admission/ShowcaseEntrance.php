<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase\Admission;

use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseContext;
use Database\Seeders\Demo\Showcase\ShowcaseEvent;
use Database\Seeders\Demo\Showcase\ShowcaseStage;
use Konventix\Admission\Actions\CreateEntranceDevice;
use Konventix\Admission\Actions\EnsureEntranceSigningKey;
use Konventix\Admission\Actions\RevokeEntranceDevice;
use Konventix\Admission\Actions\SaveCheckpoint;
use Konventix\Admission\Actions\SaveEventDoorChecks;
use Konventix\Admission\Data\BadgeLayoutData;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Enums\StationType;
use Konventix\Admission\Models\BadgeTemplate;
use Konventix\Admission\Models\Checkpoint;
use Konventix\Admission\Models\EntranceDevice;
use Konventix\Admission\Models\EntranceEventProfile;
use Konventix\Admission\Models\EventStation;
use Konventix\Admission\Models\EventSummary;
use Konventix\Admission\Support\IssuedDevice;
use Konventix\Platform\Media\MediaLibrary;

/**
 * The entrance side of every showcase event (Admission, SC-A2): the brand's
 * signing key, the badge templates, the doors with their station on the plan,
 * the paired tablets and the event-wide door checks.
 *
 * The doors stand at the stations the Floor slice draws on each plan
 * ("Einlass", "Infopoint", "Abholung"), read from Admission's own station
 * read model (`admission_event_stations`, fed by Resources' `StationChanged`);
 * a door whose station is missing is saved without one and the run says so.
 * "Turnierleitung" and "Kaffeebar" are not doors: nobody is scanned there.
 *
 * Tablets are paired through `CreateEntranceDevice` in the name of Hanna
 * (Entrance Staff, the door lead of the story), valid until the day after the
 * event; the plaintext token is dropped as the console drops it after showing
 * it once. Past editions pair theirs under the travelled clock, so their
 * tablets have long expired, as at a real past event.
 *
 * Badge templates have no Action (the console has no badge editor yet), so
 * they are written as the model with explicit attributes, and their artwork is
 * recorded in the media library like `DemoAdmissionSeeder` does, so the
 * library refuses to delete what a badge prints (ADR-0035).
 *
 * @phpstan-type Door array{name: string, station: array{StationType, string}|null, pickup: bool, tablets: list<string>, revoked: list<string>}
 */
final class ShowcaseEntrance
{
    /** The fallback template of every event (`role` null, D-ADM-05). */
    public const string BADGE_TEMPLATE = 'Standard-Badge';

    /** The crew's template at the editions with a crew on duty. */
    public const string CREW_BADGE_TEMPLATE = 'Crew-Badge';

    /** The brand accent (`ShowcaseBrandSeeder::ACCENT`, hsl 173 80% 26%) as hex. */
    private const string ACCENT_HEX = '#0d776b';

    private const string CREW_ACCENT_HEX = '#b45309';

    public const string MAIN_DOOR = 'Haupteingang';

    public const string INFOPOINT_DOOR = 'Infopoint';

    public const string PICKUP_DOOR = 'Abholung';

    public const string CREW_DOOR = 'Crew-Eingang';

    public const string GYM_DOOR = 'Eingang Turnhalle';

    public const string WRISTBAND_CHECK = 'Bändchen angelegt';

    public const string BAG_CHECK = 'Taschenkontrolle';

    public function __construct(private readonly MediaLibrary $media) {}

    /**
     * The brand's key that signs every KVX1 code (ADR-0033). `BrandCreated`
     * already minted one for a brand this seed created; on an older brand
     * this is the deploy path's backfill. On the real clock, because a key
     * activated in a travelled past would sign codes the doors refuse today.
     */
    public function ensureSigningKey(ShowcaseContext $context): void
    {
        $context->clock()->real(fn () => $context->as('admission')->dispatch(
            EnsureEntranceSigningKey::class,
            $context->brand()->getKey(),
        ));
    }

    public function prepare(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $summary = EventSummary::query()->where('event_id', $showcase->event->getKey())->first();

        if ($summary === null) {
            $context->note("admission: {$showcase->event->slug} has no event summary yet; doors skipped.");

            return;
        }

        $this->badgeTemplates($showcase, $context);

        foreach (self::doors($showcase->stage) as $door) {
            $checkpoint = $this->door($showcase, $summary, $door, $context);
            $this->pairTablets($showcase, $summary, $checkpoint, $door, $context);
        }

        $this->doorChecks($showcase, $summary, $context);
    }

    /**
     * The doors of each stage: name, the station type and name it stands at
     * (null for a door that is not on the plan), whether its tablets hand over
     * pre-orders (ADR-0087 point 6), the tablets paired there and the ones
     * paired and revoked again.
     *
     * @return list<Door>
     */
    private static function doors(ShowcaseStage $stage): array
    {
        $einlass = [StationType::Checkin, 'Einlass'];
        $abholung = [StationType::Pickup, 'Abholung'];

        return match ($stage) {
            ShowcaseStage::Live => [
                self::doorAt(self::MAIN_DOOR, $einlass, false, ['Einlass-Tablet 1', 'Einlass-Tablet 2'], ['Altes Einlass-Tablet']),
                self::doorAt(self::INFOPOINT_DOOR, [StationType::Infopoint, 'Infopoint'], false, ['Infopoint-Tablet']),
                self::doorAt(self::PICKUP_DOOR, $abholung, true, ['Abhol-Tablet']),
                self::doorAt(self::CREW_DOOR, null, false, ['Crew-Tablet']),
            ],
            ShowcaseStage::Presale => [
                self::doorAt(self::MAIN_DOOR, $einlass, false, ['Einlass-Tablet 1']),
                self::doorAt(self::PICKUP_DOOR, $abholung, true, ['Abhol-Tablet']),
            ],
            ShowcaseStage::Concluded => [self::doorAt(self::MAIN_DOOR, $einlass, false, ['Einlass-Tablet 1', 'Einlass-Tablet 2'])],
            ShowcaseStage::Archived => [self::doorAt(self::MAIN_DOOR, $einlass, false, ['Einlass-Tablet 1'])],
            ShowcaseStage::Planning => [self::doorAt(self::MAIN_DOOR, $einlass, false, [])],
            ShowcaseStage::Cancelled => [self::doorAt(self::GYM_DOOR, $einlass, false, [])],
            ShowcaseStage::Announced => [],
        };
    }

    /**
     * @param  array{StationType, string}|null  $station
     * @param  list<string>  $tablets
     * @param  list<string>  $revoked
     * @return Door
     */
    private static function doorAt(string $name, ?array $station, bool $pickup, array $tablets, array $revoked = []): array
    {
        return ['name' => $name, 'station' => $station, 'pickup' => $pickup, 'tablets' => $tablets, 'revoked' => $revoked];
    }

    /**
     * The event-wide checks the door asks (D-ENT-05): a wristband at the first
     * entry everywhere the doors open, a bag check at every entry on the
     * practice event.
     *
     * @return list<array{label: string, scope: string}>
     */
    private static function doorChecksFor(ShowcaseStage $stage): array
    {
        $wristband = ['label' => self::WRISTBAND_CHECK, 'scope' => 'first_entry'];

        return match ($stage) {
            ShowcaseStage::Live, ShowcaseStage::Concluded => [$wristband],
            ShowcaseStage::Presale => [$wristband, ['label' => self::BAG_CHECK, 'scope' => 'every_entry']],
            default => [],
        };
    }

    /**
     * The event's fallback badge, and a crew badge where a crew works the
     * doors. No Action exists for a badge template (see the class docblock).
     */
    private function badgeTemplates(ShowcaseEvent $showcase, ShowcaseContext $context): void
    {
        $media = $context->media();
        $event = $showcase->event;
        $templates = [[self::BADGE_TEMPLATE, null, self::ACCENT_HEX, $event->name]];

        if (in_array($showcase->stage, [ShowcaseStage::Live, ShowcaseStage::Presale, ShowcaseStage::Concluded], true)) {
            $templates[] = [self::CREW_BADGE_TEMPLATE, 'crew', self::CREW_ACCENT_HEX, 'Crew · '.$event->name];
        }

        foreach ($templates as [$name, $role, $accent, $footer]) {
            $exists = BadgeTemplate::query()
                ->where('event_id', $event->getKey())
                ->where(fn ($query) => $role === null ? $query->whereNull('role') : $query->where('role', $role))
                ->exists();

            if ($exists) {
                continue;
            }

            $template = new BadgeTemplate([
                'event_id' => $event->getKey(),
                'name' => $name,
                'role' => $role,
                'layout' => new BadgeLayoutData(
                    size: BadgeLayoutData::SIZE_A6,
                    orientation: 'portrait',
                    logoMediaId: ($media['logo'] ?? null)?->getKey(),
                    backgroundMediaId: ($media['badge-background'] ?? null)?->getKey(),
                    accentColor: $accent,
                    showRole: true,
                    showQrCode: true,
                    footerText: $footer,
                ),
            ]);
            // brand_id from the event, not only the ambient brand (ADR-0010).
            $template->forceFill(['brand_id' => $event->brand_id])->save();

            foreach ($template->layout->mediaIds() as $mediaId) {
                $this->media->recordUsage($mediaId, 'admission', 'badge_template', $template->getKey());
            }
        }
    }

    /**
     * @param  Door  $door
     */
    private function door(ShowcaseEvent $showcase, EventSummary $summary, array $door, ShowcaseContext $context): Checkpoint
    {
        $existing = Checkpoint::query()
            ->where('event_id', $summary->event_id)
            ->where('kind', CheckpointKind::Door->value)
            ->where('name', $door['name'])
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $stationId = null;

        if ($door['station'] !== null) {
            [$type, $name] = $door['station'];
            $stationId = $this->stationId($summary->event_id, $type, $name);

            // The Planung's plan is not published: its stations are not "on
            // the plan" yet, and a door can only be bound to one that is.
            if ($stationId === null && $showcase->stage !== ShowcaseStage::Planning) {
                $context->note("admission: {$showcase->event->slug} door {$door['name']} without a station, Floor's station {$name} missing.");
            }
        }

        /** @var Checkpoint */
        return $context->as('admission')->dispatch(
            SaveCheckpoint::class,
            $summary,
            null,
            $door['name'],
            $door['pickup'],
            $stationId,
        );
    }

    /**
     * The station of that type on the event's published plan, the one with
     * the story's name first.
     */
    private function stationId(string $eventId, StationType $type, string $name): ?string
    {
        $stations = EventStation::query()
            ->where('event_id', $eventId)
            ->where('type', $type->value)
            ->offered()
            ->orderBy('name')
            ->get();

        return ($stations->firstWhere('name', $name) ?? $stations->first())?->getKey();
    }

    /**
     * @param  Door  $door
     */
    private function pairTablets(ShowcaseEvent $showcase, EventSummary $summary, Checkpoint $checkpoint, array $door, ShowcaseContext $context): void
    {
        $hanna = $context->persona(Persona::Hanna)->getKey();
        $expiresAt = $showcase->endsAt()->addDay();
        $labels = [...$door['tablets'], ...$door['revoked']];

        foreach ($labels as $label) {
            $paired = EntranceDevice::query()
                ->where('checkpoint_id', $checkpoint->getKey())
                ->where('label', $label)
                ->exists();

            if ($paired) {
                continue;
            }

            /** @var IssuedDevice $issued */
            $issued = $context->as('admission')->dispatch(
                CreateEntranceDevice::class,
                $summary,
                $label,
                $checkpoint->getKey(),
                $expiresAt,
                $hanna,
            );

            if (in_array($label, $door['revoked'], true)) {
                $context->as('admission')->dispatch(RevokeEntranceDevice::class, $issued->device, $hanna);
            }
        }
    }

    private function doorChecks(ShowcaseEvent $showcase, EventSummary $summary, ShowcaseContext $context): void
    {
        $checks = self::doorChecksFor($showcase->stage);

        if ($checks === []) {
            return;
        }

        $saved = EntranceEventProfile::query()->where('event_id', $summary->event_id)->first()?->eventDoorChecks() ?? [];

        if ($saved !== []) {
            return;
        }

        $context->as('admission')->dispatch(SaveEventDoorChecks::class, $summary, $checks);
    }
}
