<?php

declare(strict_types=1);

namespace Database\Seeders\Demo\Showcase;

use Database\Seeders\Demo\DemoMediaSeeder;
use Illuminate\Support\Collection;
use Konventix\Event\Actions\CreateVenue;
use Konventix\Event\Actions\SaveLppsBrandSettings;
use Konventix\Event\Data\LppsBrandSettingsData;
use Konventix\Event\Data\VenueData;
use Konventix\Event\Models\LppsBrandSettings;
use Konventix\Event\Models\Venue;
use Konventix\Platform\Actions\CreateBrand;
use Konventix\Platform\Actions\UpdateBrand;
use Konventix\Platform\Actions\UpdateBrandModules;
use Konventix\Platform\Actions\UpdateBrandTheme;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Data\BrandData;
use Konventix\Platform\Data\BrandThemeData;
use Konventix\Platform\Data\UpdateBrandData;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\BrandDomain;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Modules\ModuleGate;
use Laravel\Pennant\Feature;

/**
 * The showcase brand itself (D-DEMO-01): found or created on the operator,
 * themed, its modules on, its media library and marks, its two venues.
 *
 * The safety rules live here, checked before anything is written
 * (D-DEMO-06): the brand is the one with the slug `demo`, created by this
 * seed or an existing one whose primary host is `--host` on the same
 * operator; any other `demo` brand, a host another brand answers on, no
 * operator or an ambiguous one is a {@see ShowcaseRefused}.
 *
 * Writes go through the Platform and Event Actions as
 * `platform:showcase-seed` / `event:showcase-seed`. `CreateBrand` raises
 * `BrandCreated`, which mints the entrance signing key (Admission, #287),
 * and materializes the default roles (ADR-0045).
 */
final class ShowcaseBrandSeeder
{
    public const string SLUG = 'demo';

    public const string NAME = 'Konventix Demo';

    /** The main hall: every event but the Turniertag. */
    public const string MAIN_VENUE = 'Demo-Halle';

    /** The second venue, for the picker and the Turniertag. */
    public const string SECOND_VENUE = 'Demo-Turnhalle';

    /**
     * Gateable modules the showcase leaves off: Newsletter is still a
     * scaffold, Extensibility is the operator-level token API with nothing
     * brand-scoped to show (STORY.md "Brand").
     *
     * @var list<string>
     */
    public const array MODULES_OFF = ['newsletter', 'extensibility'];

    /**
     * An accent of its own — teal, where SXLAN is blue — so the demo brand is
     * recognisable at a glance; about 5.4:1 against the white `on-accent`.
     */
    public const string ACCENT = 'hsl(173 80% 26%)';

    public function __construct(
        private readonly ActionDispatcher $dispatcher,
        private readonly ModuleGate $gate,
        private readonly DemoMediaSeeder $media,
    ) {}

    /**
     * The operator the brand belongs to: `--operator`, or the sole one.
     */
    public function operator(?string $operatorId): Operator
    {
        if ($operatorId !== null) {
            return Operator::query()->find($operatorId)
                ?? throw new ShowcaseRefused("No operator has the id {$operatorId}.");
        }

        $operators = Operator::query()->orderBy('created_at')->orderBy('id')->get();

        if ($operators->isEmpty()) {
            throw new ShowcaseRefused('No operator exists. Install the instance first (konventix:install); the showcase never creates one.');
        }

        if ($operators->count() > 1) {
            throw new ShowcaseRefused(sprintf(
                '%d operators exist; pass --operator=<ulid> to say which one the demo brand belongs to: %s.',
                $operators->count(),
                $operators->map(fn (Operator $operator): string => "{$operator->getKey()} ({$operator->name})")->implode(', '),
            ));
        }

        /** @var Operator */
        return $operators->first();
    }

    /**
     * The existing showcase brand, or null when there is none yet. Refuses a
     * `demo` brand this seed may not touch, and a host it may not take.
     */
    public function existing(Operator $operator, string $host): ?Brand
    {
        $brand = Brand::query()->firstWhere('slug', self::SLUG);

        if ($brand === null) {
            $this->guardHostIsFree($operator, $host);

            return null;
        }

        $primary = $brand->domains()->where('is_primary', true)->value('host');

        if ($primary !== $host) {
            throw new ShowcaseRefused(sprintf(
                'A brand with the slug "%s" already exists and answers on %s, not on %s. The showcase only seeds a demo brand on the host it was given; pass --host=%s if that brand is the showcase.',
                self::SLUG,
                $primary ?? 'no host',
                $host,
                $primary ?? '<host>',
            ));
        }

        if ((string) $brand->operator_id !== (string) $operator->getKey()) {
            throw new ShowcaseRefused(sprintf('The "%s" brand belongs to another operator than %s.', self::SLUG, $operator->getKey()));
        }

        return $brand;
    }

    /**
     * Refreshed, so the columns the database defaults (currency, the mark
     * ids) are loaded for the strict model.
     */
    public function create(Operator $operator, string $host): Brand
    {
        /** @var Brand $brand */
        $brand = $this->platform()->dispatch(CreateBrand::class, $operator, new BrandData(
            name: self::NAME,
            slug: self::SLUG,
            hosts: [$host],
        ));

        return $brand->refresh();
    }

    /**
     * Theme, modules, media library and marks; run inside the brand. A
     * brand created in this run gets the full module map; on a re-run only
     * modules that are still off and wanted are switched on, so a module
     * that arrived with a newer release joins in without the run undoing an
     * operator's other choices.
     *
     * @return array<string, MediaItem>
     */
    public function configure(Brand $brand, bool $created): array
    {
        if ($brand->theme_tokens === []) {
            $this->platform()->dispatch(UpdateBrandTheme::class, $brand, new BrandThemeData(tokens: [
                'accent' => self::ACCENT,
                'on-accent' => 'hsl(0 0% 100%)',
            ]));
        }

        $this->activateModules($brand, $created);
        $this->switchOnLanDirectory($brand);

        $media = $this->media->handle($brand);

        if ($brand->refresh()->logo_media_id === null) {
            $this->wearMarks($brand, $media['logo']);
        }

        return $media;
    }

    /**
     * The two venues of STORY.md, with coordinates so "Open on map" works
     * (D-EVT-18). Found by name; run inside the brand.
     *
     * @return Collection<int, Venue> main venue first
     */
    public function venues(Brand $brand): Collection
    {
        return collect($this->venueDefinitions())->map(function (VenueData $data) use ($brand): Venue {
            $existing = Venue::query()->firstWhere('name', $data->name);

            if ($existing !== null) {
                return $existing;
            }

            /** @var Venue */
            return $this->dispatcher->as(Actor::system('event:showcase-seed'))
                ->dispatch(CreateVenue::class, $brand->getKey(), $data);
        })->values();
    }

    /**
     * @return list<VenueData>
     */
    private function venueDefinitions(): array
    {
        return [
            new VenueData(
                name: self::MAIN_VENUE,
                addressLine1: 'Hafenstraße 12',
                addressLine2: null,
                postalCode: '18439',
                city: 'Stralsund',
                countryCode: 'DE',
                latitude: 54.3152,
                longitude: 13.0974,
                accessNotes: 'Einlass über das Haupttor an der Hafenstraße. Aufbau und Anlieferung über die Rampe an der Rückseite der Halle.',
                description: 'Die Halle am Hafen, in der jede Demo-LAN stattfindet: eine große Spielfläche, Bühne, Infopoint und Kaffeebar.',
                publicTransport: 'Bus 1 und 2 bis „Hafen“, von dort fünf Minuten zu Fuß.',
            ),
            new VenueData(
                name: self::SECOND_VENUE,
                addressLine1: 'Schulweg 3',
                addressLine2: null,
                postalCode: '17489',
                city: 'Greifswald',
                countryCode: 'DE',
                latitude: 54.0887,
                longitude: 13.3815,
                accessNotes: 'Eingang über den Schulhof. In der Halle bitte nur mit sauberen Hallenschuhen.',
                description: 'Die Turnhalle für Turniertage und kleinere Treffen.',
            ),
        ];
    }

    /**
     * The demo brand publishes its LAN Party Publishing document (D-PUB-02,
     * #757), so a staging instance shows one at
     * `/.well-known/lan-party.json`. Only while the brand has no LPPS
     * settings at all: an operator who switched it off keeps their choice.
     * The community links are left out, as the demo has no Steam group or
     * Discord server.
     */
    private function switchOnLanDirectory(Brand $brand): void
    {
        if (LppsBrandSettings::withoutBrandScope()->where('brand_id', $brand->getKey())->exists()) {
            return;
        }

        $this->dispatcher->as(Actor::system('event:showcase-seed'))
            ->dispatch(SaveLppsBrandSettings::class, $brand, new LppsBrandSettingsData(enabled: true));
    }

    private function activateModules(Brand $brand, bool $created): void
    {
        $modules = [];

        foreach ($this->gate->gateableModuleNames() as $module) {
            $wanted = ! in_array($module, self::MODULES_OFF, true);

            if ($created) {
                $modules[$module] = $wanted;
            } elseif ($wanted && ! Feature::for($brand)->active($this->gate->featureName($module))) {
                $modules[$module] = true;
            }
        }

        if ($modules !== []) {
            $this->platform()->dispatch(UpdateBrandModules::class, $brand, $modules);
        }
    }

    /**
     * The logo as logo and favicon, and German as the brand's language, in
     * one `UpdateBrand`. Only on a brand that wears no logo yet, and with
     * every host it already answers on (primary first), so a host an
     * operator added stays.
     */
    private function wearMarks(Brand $brand, MediaItem $logo): void
    {
        $hosts = $brand->domains()->orderByDesc('is_primary')->orderBy('host')->pluck('host')->all();

        $this->platform()->dispatch(UpdateBrand::class, $brand, new UpdateBrandData(
            name: $brand->name,
            slug: $brand->slug,
            currency: $brand->currency,
            hosts: $hosts,
            logoMediaId: $logo->getKey(),
            logoDarkMediaId: null,
            faviconMediaId: $logo->getKey(),
            locale: $brand->locale ?? 'de',
        ));
    }

    private function guardHostIsFree(Operator $operator, string $host): void
    {
        $taken = BrandDomain::query()->where('host', $host)->first();

        if ($taken !== null) {
            throw new ShowcaseRefused(sprintf(
                'The host %s already belongs to another brand (%s); pass another --host for the demo brand.',
                $host,
                (string) $taken->brand_id,
            ));
        }

        if (in_array($host, array_filter([$operator->admin_host, $operator->api_host]), true)) {
            throw new ShowcaseRefused("The host {$host} is the operator's own console or API host; pass another --host for the demo brand.");
        }
    }

    private function platform(): ActionDispatcher
    {
        return $this->dispatcher->as(Actor::system('platform:showcase-seed'));
    }
}
