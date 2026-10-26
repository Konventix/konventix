<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\PublicStorageLink;
use Closure;
use Database\Seeders\Demo\DemoAdmissionSeeder;
use Database\Seeders\Demo\DemoCommerceSeeder;
use Database\Seeders\Demo\DemoCompetitionSeeder;
use Database\Seeders\Demo\DemoComplianceSeeder;
use Database\Seeders\Demo\DemoContentSeeder;
use Database\Seeders\Demo\DemoEventSeeder;
use Database\Seeders\Demo\DemoFaqSeeder;
use Database\Seeders\Demo\DemoGallerySeeder;
use Database\Seeders\Demo\DemoGameOpsSeeder;
use Database\Seeders\Demo\DemoMediaSeeder;
use Database\Seeders\Demo\DemoMessagingSeeder;
use Database\Seeders\Demo\DemoPlatformSeeder;
use Database\Seeders\Demo\DemoRegistrationSeeder;
use Database\Seeders\Demo\DemoResourcesSeeder;
use Database\Seeders\Demo\DemoRushSeeder;
use Database\Seeders\Demo\DemoSponsoringSeeder;
use Database\Seeders\Demo\DemoStaffingSeeder;
use Database\Seeders\Demo\DemoStaticPageSeeder;
use Database\Seeders\Demo\DemoUserSeeder;
use Database\Seeders\Demo\EventArchetype;
use Database\Seeders\Demo\Showcase\Persona;
use Database\Seeders\Demo\Showcase\ShowcaseOptions;
use Database\Seeders\Demo\Showcase\ShowcasePurgeResult;
use Database\Seeders\Demo\Showcase\ShowcaseRefused;
use Database\Seeders\Demo\Showcase\ShowcaseReport;
use Database\Seeders\Demo\Showcase\ShowcaseSchedulerGuard;
use Database\Seeders\Demo\Showcase\ShowcaseSeeder;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event as EventDispatcher;
use Illuminate\Support\Str;
use Konventix\Compliance\Database\Seeders\OperatorLegalTextsSeeder;
use Konventix\Event\Models\Event;
use Konventix\Identity\Models\User;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Operator;
use Konventix\Resources\Models\Plan;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\error;
use function Laravel\Prompts\info;
use function Laravel\Prompts\intro;
use function Laravel\Prompts\note;
use function Laravel\Prompts\outro;
use function Laravel\Prompts\progress;

use Laravel\Prompts\Prompt;

use function Laravel\Prompts\table;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

use Spatie\Permission\PermissionRegistrar;

/**
 * Seeds a realistic demo dataset covering every module that has a domain
 * behind it. `--default` takes the medium baseline (3 brands, ~100 users,
 * 2 events per brand) without asking; without it, Laravel Prompts walks
 * through the dimensions interactively.
 *
 * This command is the composition root and nothing else. Cross-module
 * composition is sanctioned here and only here (like `DatabaseSeeder`) —
 * modules may not import each other's models (ADR-0004), the host may — so
 * each module's slice lives in its own class under
 * `database/seeders/Demo/` and this file decides the order they run in.
 *
 * That order is not arbitrary:
 *
 * 1. Module activation before anything else, because a listener behind a
 *    Pennant gate does nothing for a brand the feature is off for (ADR-0003).
 * 2. Accounts before events: every account emits `UserRegistered`, and three
 *    modules build their read model of people from it alone.
 * 3. Media before events, because badge templates reference it by ULID.
 * 4. Resource types before registrations, so a confirmed exhibitor's booth
 *    claim has something to be fulfilled against.
 * 5. Registrations before admission, staffing and competition, all of which
 *    hang off people who actually hold one.
 *
 * Each brand is seeded as one of two archetypes (`EventArchetype`) — a LAN
 * party or a trade fair, the two shapes the definition of done names. Only
 * configuration differs between them; if a slice below ever needs a branch
 * of its own, that is a modelling failure to fix in the module rather than
 * here.
 *
 * Everything runs through the production Actions rather than writing rows,
 * so the demo data is the output of the same code paths a real event uses.
 *
 * `--showcase` seeds the showcase brand "Konventix Demo" instead (decision
 * log Round 19, `Database\Seeders\Demo\Showcase\ShowcaseSeeder`): additive,
 * idempotent and safe on a real instance such as staging. On its own it runs
 * nothing of the above — no `db:seed`, no operator legal texts, theme
 * catalogue, favorites or footer, no archetype brands, no backfills over
 * every brand — and it refuses production outright. With `--default` it
 * runs after the default set, for a local instance holding both.
 *
 * `--showcase --reset` removes the showcase brand, its events, its accounts
 * and everything that belongs to them first, then seeds it again (D-DEMO-07,
 * `ShowcasePurge`). Both refuse while a scheduler is alive on the instance
 * (D-DEMO-08, `ShowcaseSchedulerGuard`) unless `--ignore-scheduler`.
 */
class SeedDemoDataCommand extends Command
{
    use ConfirmableTrait;

    protected $signature = 'konventix:seed
        {--default : Seed the default demo set without asking questions}
        {--fresh : Wipe and re-migrate the database first}
        {--rush : Also seed the rush fixture (ADR-0047 point 6) — a brand, a capacity-capped ticket and 1,200 members for tests/Load/ticket-rush.js. Additive; skips the interactive archetype prompts on its own}
        {--showcase : Seed the showcase brand "Konventix Demo" (decision log Round 19). On its own it seeds nothing else and is safe on a real instance; with --default, both}
        {--host='.ShowcaseOptions::DEFAULT_HOST.' : The showcase brand\'s primary host}
        {--operator= : The ULID of the operator the showcase brand belongs to; needed only when there are several}
        {--reset-persona-password : Give the seven showcase personas a new shared password}
        {--reset : With --showcase: first remove the showcase brand, its events, its accounts and everything that belongs to them, then seed it again (D-DEMO-07)}
        {--ignore-scheduler : With --showcase: run although a scheduler is alive on this instance (D-DEMO-08)}';

    protected $description = 'Seed demo data across every module — interactive unless --default';

    private DemoPlatformSeeder $platform;

    private DemoUserSeeder $users;

    private DemoMediaSeeder $media;

    private DemoEventSeeder $events;

    private DemoRegistrationSeeder $registrations;

    private DemoCommerceSeeder $commerce;

    private DemoRushSeeder $rush;

    private DemoAdmissionSeeder $admission;

    private DemoResourcesSeeder $resources;

    private DemoStaffingSeeder $staffing;

    private DemoSponsoringSeeder $sponsoring;

    private DemoGallerySeeder $gallery;

    private DemoFaqSeeder $faq;

    private DemoGameOpsSeeder $gameOps;

    private DemoCompetitionSeeder $competition;

    private DemoContentSeeder $content;

    private DemoComplianceSeeder $compliance;

    private DemoMessagingSeeder $messaging;

    private DemoStaticPageSeeder $staticPages;

    private BrandContext $brandContext;

    /**
     * The brand currently being seeded, re-pinned after every queued job (see
     * `keepBrandPinnedAcrossJobs()`).
     */
    private ?Brand $currentBrand = null;

    public function handle(): int
    {
        $refusal = $this->showcaseRefusal();

        if ($refusal !== null) {
            error($refusal);

            return self::FAILURE;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        intro('Konventix demo seed');

        $this->resolveSeeders();
        $this->keepBrandPinnedAcrossJobs();

        if ($this->option('showcase') && ! $this->option('default')) {
            // Only a local checkout serves media off the `public/storage`
            // symlink; an image's filesystem is not the place to make one.
            if (app()->environment('local')) {
                $this->linkPublicStorage();
            }

            return $this->seedShowcase();
        }

        if ($this->option('fresh') && ! $this->wipeDatabase()) {
            return self::FAILURE;
        }

        // Baseline: capabilities, dev brand, operator + admin login.
        Artisan::call('db:seed', ['--force' => true], $this->output);

        // The operator's own AGB and Widerrufsbelehrung, as placeholders
        // (#76). Operator-wide rather than per brand, so it belongs here and
        // not in the per-brand loop below: without them the public checkouts
        // have nothing to put in front of a payer and render no consent
        // control at all (#2). Idempotent per slug.
        app(OperatorLegalTextsSeeder::class)->run();

        $this->linkPublicStorage();

        $operator = Operator::query()->firstWhere('name', 'Konventix Dev Operator');
        $admin = User::query()->firstWhere('email', 'admin@konventix.test');

        $brands = collect();

        // `--rush` on its own is a fixture step, not an interactive demo
        // walk — it skips `dimensions()`'s prompts and the archetype brand
        // loop entirely rather than forcing a user who only wants the rush
        // brand through "how many brands besides the dev brand?".
        if ($this->option('default') || ! $this->option('rush')) {
            [$brandCount, $usersPerBrand, $eventsPerBrand, $registrationsPerEvent] = $this->dimensions();

            $brands = $this->seedBrands($brandCount, $operator);

            /** @var list<array{Brand, Event}> $sponsoredCompetitionEvents */
            $sponsoredCompetitionEvents = [];

            foreach ($brands->values() as $index => $brand) {
                $competitionEvent = $this->seedBrand(
                    $brand,
                    $index,
                    EventArchetype::forBrandSlug($brand->slug, $index),
                    $usersPerBrand,
                    $eventsPerBrand,
                    $registrationsPerEvent,
                    $admin,
                    $operator,
                );

                if ($competitionEvent !== null) {
                    $sponsoredCompetitionEvents[] = [$brand, $competitionEvent];
                }
            }

            // Sponsoring's copy of the competitions (competition sponsors and
            // prizes design §3): the demo seeds tournaments by factory, which
            // announces nothing, so the backfill fills the read model the way
            // an operator does after the rollout. Once for every brand, after
            // the loop; idempotent.
            if ($sponsoredCompetitionEvents !== []) {
                Artisan::call('competition:announce-competitions');
                // The seat plan's team and status overlays (F3d) read
                // Resources' copy of the entries; restate them as they stand
                // after the brackets were played, the way an operator
                // backfills after the rollout.
                Artisan::call('competition:announce-entrants');

                foreach ($sponsoredCompetitionEvents as [$brand, $competitionEvent]) {
                    $this->inBrand($brand, fn () => $this->sponsoring->selectForCompetitions($competitionEvent));
                }
            }
        }

        if ($this->option('rush')) {
            $brands->push($this->seedRush($operator));
        }

        // The theme catalogue is operator-wide too (ADR-0074).
        $this->platform->seedThemeCatalogue($brands);

        // Console favorites are not brand-owned (ADR-0029), so they are
        // seeded once, after every brand exists to point at.
        $this->platform->seedFavorites($admin);

        // The footer is operator-wide too (ADR-0001): one legal entity
        // answers for every brand it runs.
        if ($operator !== null) {
            $this->platform->seedFooter($operator);
        }

        $this->currentBrand = null;
        $this->brandContext->forget();
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);

        if ($this->option('showcase') && $this->seedShowcase() !== self::SUCCESS) {
            return self::FAILURE;
        }

        $this->reclaimPromptOutput();

        outro(sprintf(
            'Done. Log in as admin@konventix.test / password on http://%s — brands: %s',
            Operator::query()->value('admin_host') ?? 'admin.localhost',
            $brands->map(fn (Brand $brand): string => $brand->domains()->value('host') ?? $brand->slug)->implode(', '),
        ));

        return self::SUCCESS;
    }

    /**
     * Resolved when the command runs, not when it is constructed. A console
     * command object is built during kernel bootstrap, and a slice that
     * captured a scoped service at that moment — `DiskResolver` memoizes the
     * filesystems it builds — would keep serving the pre-bootstrap one for the
     * whole run, past any later swap (a test's faked disk, for instance).
     */
    private function resolveSeeders(): void
    {
        $this->platform = app(DemoPlatformSeeder::class);
        $this->users = app(DemoUserSeeder::class);
        $this->media = app(DemoMediaSeeder::class);
        $this->events = app(DemoEventSeeder::class);
        $this->registrations = app(DemoRegistrationSeeder::class);
        $this->commerce = app(DemoCommerceSeeder::class);
        $this->rush = app(DemoRushSeeder::class);
        $this->admission = app(DemoAdmissionSeeder::class);
        $this->resources = app(DemoResourcesSeeder::class);
        $this->staffing = app(DemoStaffingSeeder::class);
        $this->sponsoring = app(DemoSponsoringSeeder::class);
        $this->gallery = app(DemoGallerySeeder::class);
        $this->faq = app(DemoFaqSeeder::class);
        $this->gameOps = app(DemoGameOpsSeeder::class);
        $this->competition = app(DemoCompetitionSeeder::class);
        $this->content = app(DemoContentSeeder::class);
        $this->compliance = app(DemoComplianceSeeder::class);
        $this->messaging = app(DemoMessagingSeeder::class);
        $this->staticPages = app(DemoStaticPageSeeder::class);
        $this->brandContext = app(BrandContext::class);
    }

    /**
     * Why `--showcase` may not run as asked, or null. Checked before
     * `confirmToProceed()`, which would only prompt in production (D-DEMO-05:
     * the showcase never runs there, whatever the answer), and before
     * anything is written — with `--default` too, so a live scheduler stops
     * the run before the default set is seeded (D-DEMO-08).
     */
    private function showcaseRefusal(): ?string
    {
        if (! $this->option('showcase')) {
            return $this->option('reset') || $this->option('ignore-scheduler')
                ? '--reset and --ignore-scheduler belong to --showcase.'
                : null;
        }

        if (app()->environment('production')) {
            return 'konventix:seed --showcase refuses to run in production (D-DEMO-05). Seed staging or a local instance.';
        }

        if (! $this->option('default') && ($this->option('fresh') || $this->option('rush'))) {
            return '--showcase runs on its own or together with --default; --fresh and --rush need --default.';
        }

        if (! $this->option('ignore-scheduler')) {
            try {
                app(ShowcaseSchedulerGuard::class)->refuseWhileRunning();
            } catch (ShowcaseRefused $refused) {
                return $refused->getMessage();
            }
        }

        return null;
    }

    /**
     * The showcase run (`ShowcaseSeeder`) with this command's `inBrand()`,
     * so `keepBrandPinnedAcrossJobs()` re-pins the demo brand after every
     * synchronous job exactly as it does for the archetype brands.
     */
    private function seedShowcase(): int
    {
        $this->reclaimPromptOutput();

        $options = new ShowcaseOptions(
            host: (string) $this->option('host'),
            operatorId: is_string($this->option('operator')) && $this->option('operator') !== '' ? $this->option('operator') : null,
            resetPersonaPassword: (bool) $this->option('reset-persona-password'),
            reset: (bool) $this->option('reset'),
            ignoreScheduler: (bool) $this->option('ignore-scheduler'),
        );
        $seeder = app(ShowcaseSeeder::class);

        try {
            if ($options->reset) {
                info('Resetting the showcase brand…');

                $this->printPurge($seeder->reset($options), $options);
            }

            info('Seeding the showcase brand…');

            $report = $seeder->run(
                $options,
                inBrand: $this->inBrand(...),
                note: fn (string $line) => $this->line('  '.$line),
            );
        } catch (ShowcaseRefused $refused) {
            error($refused->getMessage());

            return self::FAILURE;
        } finally {
            $this->currentBrand = null;
            $this->brandContext->forget();
            app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        }

        $this->reclaimPromptOutput();
        $this->printShowcaseReport($report);

        return self::SUCCESS;
    }

    /**
     * What `--reset` removed: rows per table, accounts, files, and who
     * outside the showcase held a role on the brand that is gone now.
     */
    private function printPurge(?ShowcasePurgeResult $purged, ShowcaseOptions $options): void
    {
        if ($purged === null) {
            note("There is no demo brand on {$options->host} yet; nothing to remove.");

            return;
        }

        table(['Table', 'Rows removed'], array_map(
            fn (string $table, int $rows): array => [$table, number_format($rows)],
            array_keys($purged->rows),
            $purged->rows,
        ));

        info(sprintf(
            'Removed the brand %s (%s): %s rows in %d tables, %d showcase accounts, %d files, in %.1f s.',
            $purged->brandName,
            $purged->brandId,
            number_format($purged->totalRows()),
            count($purged->rows),
            $purged->accounts,
            $purged->files,
            $purged->seconds,
        ));

        if ($purged->keptDocuments > 0) {
            note("{$purged->keptDocuments} invoice and credit-note PDFs stay on their disk, as for any deleted brand (ADR-0031).");
        }

        if ($purged->rolesLost !== []) {
            warning('These accounts outside the showcase held roles on the removed brand; grant them again on the new one: '.implode(', ', $purged->rolesLost).'.');
        }
    }

    /**
     * Points Laravel Prompts back at this command's output. Prompts keeps
     * its output in a static, and every command that runs sets it to its own:
     * `DatabaseSeeder` calls `Artisan::call('permissions:sync')` without an
     * output, so from then on every `info()`, `table()` and `outro()` of this
     * run went into that call's discarded buffer — the showcase's persona
     * password, shown only once, included.
     */
    private function reclaimPromptOutput(): void
    {
        Prompt::setOutput($this->output);
    }

    /**
     * The end of a showcase run: the brand's address, its events with their
     * stages, the persona logins and — once — their password.
     */
    private function printShowcaseReport(ShowcaseReport $report): void
    {
        if ($report->nothingToDo()) {
            info('Nothing to do: the demo brand, its events, the personas and the members all exist.');
        }

        info("{$report->brand->name}: {$report->url}");

        table(
            ['Event', 'Slug', 'State', 'Starts', ''],
            array_map(fn (Event $event): array => [
                $event->name,
                $event->slug,
                $event->state->value,
                $event->starts_at->format('d.m.Y H:i'),
                in_array($event->slug, $report->createdEventSlugs, true) ? 'new' : (in_array($event->slug, $report->concludedEventSlugs, true) ? 'concluded now' : ''),
            ], $report->events),
        );

        table(
            ['Login', 'Name', 'Role', 'For'],
            array_map(fn (Persona $persona): array => [
                $persona->email(),
                $persona->displayName(),
                $persona->roleName() ?? '—',
                $persona->purpose(),
            ], Persona::cases()),
        );

        if ($report->personaPassword === null) {
            note('The personas exist; their password is unchanged. --reset-persona-password issues a new one.');

            return;
        }

        $who = count($report->passwordPersonas) === count(Persona::cases())
            ? 'all seven personas'
            : implode(', ', array_map(fn (Persona $persona): string => $persona->email(), $report->passwordPersonas));

        warning("Persona password for {$who} (shown only now): {$report->personaPassword}");
    }

    /**
     * Seeded media is served straight off the `public/storage` symlink, and a
     * checkout that never ran `storage:link` has none — every image then 403s
     * rather than 404s, because the `local` disk's signed `storage/{path}`
     * route answers instead and rejects the unsigned request. Guarded on the
     * link's absence: `storage:link` reports an existing link as an error,
     * which would look like a failure on every re-run.
     */
    private function linkPublicStorage(): void
    {
        // Relative, so the link resolves both inside the container and on the
        // host that mounts the project directory. PublicStorageLink tolerates
        // a parallel seed linking it first.
        PublicStorageLink::ensure(
            public_path('storage'),
            fn (): int => Artisan::call('storage:link', ['--relative' => true], $this->output),
        );
    }

    private function wipeDatabase(): bool
    {
        if (! $this->option('default') && ! confirm('Wipe the database and re-migrate?', default: false)) {
            return false;
        }

        Artisan::call('migrate:fresh', ['--force' => true], $this->output);

        return true;
    }

    /**
     * @return array{int, int, int, int}
     */
    private function dimensions(): array
    {
        if ($this->option('default')) {
            return [3, 100, 2, 15];
        }

        $ask = fn (string $label, int $default): int => max(0, (int) text(
            label: $label,
            default: (string) $default,
            validate: fn (string $value): ?string => ctype_digit($value) ? null : 'Enter a whole number.',
        ));

        return [
            max(1, $ask('How many brands (besides the dev brand)?', 3)),
            $ask('How many users per brand?', 100),
            $ask('How many events per brand?', 2),
            $ask('How many registrations per event?', 15),
        ];
    }

    /**
     * @return Collection<int, Brand>
     */
    private function seedBrands(int $count, ?Operator $operator): Collection
    {
        $names = ['SXLan', 'Xpertise', 'Nordcon', 'Playa', 'Brickfest', 'Synthwave', 'Quizzity', 'Meeple'];

        return collect(range(1, $count))->map(function (int $index) use ($names, $operator): Brand {
            $name = $names[$index - 1] ?? 'Brand '.$index;
            $slug = Str::slug($name);

            // Settling money needs a legal seller identity: OperatorSettings
            // refuses invoice issuance for a brand without an operator — and
            // since slice 15b the database refuses the brand outright, so the
            // operator is set before the insert rather than associated after.
            // Through the relation, because `operator_id` is deliberately not
            // mass-assignable.
            $brand = Brand::query()->firstOrNew(['slug' => $slug]);

            if (! $brand->exists) {
                $brand->fill(['name' => $name, 'theme_tokens' => []]);
                $brand->operator()->associate($operator);
                $brand->save();
            }

            $brand->domains()->firstOrCreate(
                ['host' => $slug.'.localhost'],
                ['is_primary' => true],
            );

            return $brand;
        });
    }

    private function seedBrand(
        Brand $brand,
        int $index,
        EventArchetype $archetype,
        int $users,
        int $events,
        int $registrationsPerEvent,
        ?User $admin,
        ?Operator $operator,
    ): ?Event {
        info("Seeding {$brand->name} ({$archetype->label()})…");

        // First: theme and module activation. A gated module's listeners
        // short-circuit for a brand the feature is off for, so switching them
        // on afterwards would leave every projection behind them empty.
        $this->inBrand($brand, fn () => $this->platform->handle($brand, $archetype));

        $members = $this->inBrand($brand, fn (): Collection => $this->seedUsers($brand, $users));

        $this->inBrand($brand, fn () => $this->platform->seedRoles($brand, $members));

        $media = $this->inBrand($brand, fn (): array => $this->media->handle($brand));

        $this->inBrand($brand, fn () => $this->admission->seedSigningKey($brand));
        $this->inBrand($brand, fn () => $this->commerce->seedSettlementAccounts());
        $this->inBrand($brand, fn () => $this->commerce->seedBookkeepingSettings($operator));

        // The first brand runs its own SMTP relay, the rest fall back to the
        // application mailer (ADR-0028) — both paths visible in one seed.
        $this->inBrand($brand, fn () => $this->messaging->handle($brand, $members, withOwnTransport: $index === 0));

        $seededEvents = $this->inBrand($brand, fn (): Collection => $this->events->handle($brand, $events, $archetype));

        foreach ($seededEvents as $event) {
            $this->seedEvent($brand, $event, $archetype, $members, $registrationsPerEvent, $media, $admin);
        }

        $firstEvent = $seededEvents->first();

        $this->inBrand($brand, fn () => $this->commerce->seedShop($brand, $archetype, $firstEvent));

        $this->inBrand($brand, fn () => $this->compliance->handle($brand, $members));

        // F5c: after the compliance seed, which prefers members who pay an
        // order as the subjects its pages are walked as — the drinks order
        // must not displace a Supporter payer from those.
        $this->inBrand($brand, fn () => $this->commerce->seedPickupOrder($brand, $firstEvent, $members));
        $this->inBrand($brand, fn () => $this->content->handle($brand, $firstEvent, $members, $archetype));
        $this->inBrand($brand, fn () => $this->staticPages->handle($brand, $firstEvent, $media));

        // Sponsors only where the archetype runs the module (ADR-0003), the
        // way tournaments are seeded only for a LAN.
        if (in_array('sponsoring', $archetype->activeModules(), true)) {
            $this->inBrand($brand, fn () => $this->sponsoring->handle($brand, $media));
            $this->inBrand($brand, fn () => $this->sponsoring->selectFor($firstEvent));
        }

        if (in_array('gallery', $archetype->activeModules(), true)) {
            $this->inBrand($brand, fn () => $this->gallery->handle($brand, $firstEvent));
        }

        if (in_array('faq', $archetype->activeModules(), true)) {
            $this->inBrand($brand, fn () => $this->faq->handle($brand));
        }

        if (in_array('game-ops', $archetype->activeModules(), true)) {
            $this->inBrand($brand, fn () => $this->gameOps->handle($brand));
        }

        // The event whose competitions `selectForCompetitions()` gives sponsors
        // once the backfill has run (the caller, after the brand loop).
        return in_array('sponsoring', $archetype->activeModules(), true) && $archetype->runsCompetition()
            ? $firstEvent
            : null;
    }

    /**
     * Runs one slice with the brand asserted in context.
     *
     * Re-asserted before *every* slice rather than once per brand, and that is
     * the whole reason this helper exists: any slice may dispatch a queued job
     * — a thumbnail, an invoice document, a notification fan-out — and on a
     * sync queue `PropagatesBrandContextToQueue` clears the context the moment
     * that job finishes. It has to: a long-lived worker may not leak one job's
     * brand into the next. The next brand-owned create would then fail for
     * want of a brand, and which slice happens to dispatch a job is not
     * something the caller should have to know.
     *
     * The permission team id rides along for the same reason (ADR-0013).
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $slice
     * @return TReturn
     */
    private function inBrand(Brand $brand, Closure $slice): mixed
    {
        $this->currentBrand = $brand;

        $this->pinBrand($brand);

        return $slice();
    }

    /**
     * A seeding run is a console process, not a queue worker — but on a `sync`
     * queue it looks like one to `PropagatesBrandContextToQueue`, which clears
     * the brand context the moment a job finishes so a long-lived worker never
     * leaks one job's brand into the next. Correct for a worker; fatal here,
     * because the seed is still mid-brand and the next brand-owned create
     * would have nothing to be stamped with.
     *
     * So the seed restores what it is doing after each job. This listener is
     * registered after Platform's, therefore runs after it, and re-pins the
     * brand the seed is currently working on. Nothing else in the process
     * dispatches jobs, and the listener dies with the command.
     */
    private function keepBrandPinnedAcrossJobs(): void
    {
        EventDispatcher::listen(JobProcessed::class, function (): void {
            if ($this->currentBrand !== null) {
                $this->pinBrand($this->currentBrand);
            }
        });
    }

    /**
     * The brand for scoping (ADR-0010) and its permission team id (ADR-0013),
     * which travel together everywhere.
     */
    private function pinBrand(Brand $brand): void
    {
        $this->brandContext->set($brand);
        app(PermissionRegistrar::class)->setPermissionsTeamId($brand->getKey());
    }

    /**
     * @param  Collection<int, User>  $members
     * @param  array<string, MediaItem>  $media
     */
    private function seedEvent(
        Brand $brand,
        Event $event,
        EventArchetype $archetype,
        Collection $members,
        int $registrationsPerEvent,
        array $media,
        ?User $admin,
    ): void {
        // Before registrations: a confirmed exhibitor's booth claim fails
        // soft when the resource type does not exist yet, and the exhibitor
        // would silently end up with no booth.
        $catalogue = $this->inBrand($brand, fn (): array => $this->resources->seedCatalogue($event, $archetype));
        $boothType = $catalogue[$archetype->claimedResourceTypeName()];

        // The console's plan screens (`admin.plans.edit`/`.download`/
        // `.occupancy`) otherwise have nothing seeded to open — independent
        // of the catalogue and the registrations below, so it can be seeded
        // as soon as the event's window exists.
        $plan = $this->inBrand($brand, fn (): Plan => $this->resources->seedPlan($event));

        // F5b (D-COM-25): a LAN sells drinks to collect at the event, and
        // that needs the event's one pickup point on its published plan.
        // #612 (ADR-0090): and a row of seats on it for the demo row ticket,
        // which takes it at its checkout in the registrations below.
        $rowSeatType = null;

        if ($archetype === EventArchetype::Lan) {
            $this->inBrand($brand, fn () => $this->resources->seedPickupPoint($plan));
            $rowSeatType = $catalogue[$archetype->floorPlanResourceTypeName()];
            $this->inBrand($brand, fn () => $this->resources->seedClanRow($plan, $rowSeatType));
        }

        $confirmed = $this->inBrand($brand, fn (): Collection => $this->registrations->handle(
            $event,
            $members,
            $registrationsPerEvent,
            $boothType,
            $admin,
            $archetype,
            $rowSeatType,
        ));

        $this->inBrand($brand, fn () => $this->commerce->handle($brand, $event, $members, $registrationsPerEvent));

        $this->inBrand($brand, fn () => $this->admission->handle($event, $media, $members));
        $this->inBrand($brand, fn () => $this->staffing->handle($event, $members, $archetype));

        // A trade fair runs no tournaments, and the module is off for it
        // (ADR-0003) — seeding one anyway would produce rows behind a closed
        // gate that no screen in the console can reach.
        if ($archetype->runsCompetition()) {
            $this->inBrand($brand, fn () => $this->competition->handle($event, $confirmed));
        }

        $this->inBrand($brand, fn () => $this->resources->seedFloorPlanBookings(
            $event,
            $confirmed->pluck('id'),
            $archetype,
        ));

        // Last: Commerce's own priced type (above) confirms its registrants
        // after this event's plain catalogue does, so a genuine seat claim
        // for every confirmed registrant — not only one registration type's
        // — needs the full picture rather than the `$confirmed` snapshot
        // taken before Commerce ran.
        $this->inBrand($brand, fn () => $this->resources->seedSeatClaims($event, $archetype));

        // After the competition slice, which decides who may enter on the
        // tickets people hold: the clan's captain takes a ticket, agrees to be
        // named and picks a seat, so the public plan's seat card has a handle.
        if ($archetype === EventArchetype::Lan) {
            $this->inBrand($brand, fn () => $this->resources->seedNamedClanSeat($event));
        }
    }

    /**
     * The rush fixture (`--rush`, ADR-0047 point 6): its own brand, found or
     * created without a brand context pinned yet — `DemoRushSeeder::brand()`
     * mirrors `seedBrands()`'s own operator-scoped creation — then every
     * brand-owned row inside it seeded with that brand pinned, the same
     * `inBrand()` discipline every other slice in this command follows.
     */
    private function seedRush(?Operator $operator): Brand
    {
        $brand = $this->rush->brand($operator);

        info("Seeding {$brand->name} (rush fixture)…");

        $this->inBrand($brand, fn () => $this->rush->handle($brand));

        return $brand;
    }

    /**
     * The console half of user seeding. The bar lives here rather than in the
     * seeder — a seeder that printed progress bars could not be called from
     * anywhere but a command — and is sized from what the brand is actually
     * missing, so a re-run that creates nobody shows no bar at all.
     *
     * @return Collection<int, User>
     */
    private function seedUsers(Brand $brand, int $target): Collection
    {
        $pending = $this->users->pendingCount($target);

        if ($pending === 0) {
            return $this->users->handle($brand, $target);
        }

        $bar = progress(label: "Users for {$brand->name}", steps: $pending);
        $bar->start();

        $members = $this->users->handle($brand, $target, fn () => $bar->advance());

        $bar->finish();

        return $members;
    }
}
