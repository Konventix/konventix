<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\Demo\LoadTestFixture;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Konventix\Platform\Models\Brand;

use function Laravel\Prompts\progress;

/**
 * The console half of the 0.24.0 load test (Task 13, spec §8): `prepare`
 * builds the fixture `tests/Load/ticket-rush.js` runs against, `reset`
 * puts it back between tiers, `report` says whether a tier sold more than
 * there was. What each step touches is `LoadTestFixture`'s docblock; the
 * order a tier runs them in is `tests/Load/README.md`.
 *
 * It never runs in production — it deletes orders. Anywhere else it still
 * only touches a brand whose slug starts with `loadtest`, and inside it only
 * the load-test users' rows.
 */
final class LoadTestCommand extends Command
{
    protected $signature = 'konventix:load-test
        {action : prepare, reset or report}
        {--brand=loadtest : Slug of the load-test brand (must start with "loadtest")}
        {--domain= : Host to create the brand on when it does not exist yet, e.g. loadtest.dev.konventix.de}
        {--users=10000 : prepare: how many users loadtest+N@example.test to have}
        {--password= : prepare: their password (default: the LOAD_TEST_PASSWORD environment variable)}
        {--admit-per-interval=250 : prepare: waiting-room admissions per 5-second batch}
        {--quota=2000 : reset: ticket quota capacity}
        {--stock=2000 : reset: shop item stock}
        {--json : report: print the result as JSON}';

    protected $description = 'Prepare, reset and check the load-test brand the k6 ticket rush runs against (never in production).';

    public function handle(LoadTestFixture $fixture): int
    {
        if (app()->isProduction()) {
            $this->components->error('The load test never runs in production: reset deletes orders.');

            return self::FAILURE;
        }

        $action = (string) $this->argument('action');

        if (! in_array($action, ['prepare', 'reset', 'report'], true)) {
            $this->components->error("Unknown action {$action}; use prepare, reset or report.");

            return self::FAILURE;
        }

        try {
            $domain = $this->option('domain');
            $brand = $fixture->brand((string) $this->option('brand'), is_string($domain) ? $domain : null);

            return match ($action) {
                'prepare' => $this->prepare($fixture, $brand),
                'reset' => $this->reset($fixture, $brand),
                'report' => $this->report($fixture, $brand),
            };
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function prepare(LoadTestFixture $fixture, Brand $brand): int
    {
        $option = $this->option('password');
        $password = is_string($option) && $option !== '' ? $option : (string) getenv('LOAD_TEST_PASSWORD');

        if (strlen($password) < 12) {
            $this->components->error('Pass --password (or set LOAD_TEST_PASSWORD) with at least 12 characters: the brand answers on a public host.');

            return self::FAILURE;
        }

        $users = max(1, (int) $this->option('users'));
        $bar = progress(label: "Load-test users for {$brand->slug}", steps: $users);
        $bar->start();

        $result = $fixture->prepare($brand, $users, $password, max(1, (int) $this->option('admit-per-interval')), fn () => $bar->advance());

        $bar->finish();

        $this->components->info("Prepared {$brand->slug}: {$result['usersCreated']} users created, {$result['consentsGranted']} consents granted.");
        $this->line('Environment for tests/Load/k8s/render.sh:');
        $this->line('BASE_URL=https://'.($result['host'] ?? '<host>'));
        $this->line("EVENT_SLUG={$result['eventSlug']}");
        $this->line("EVENT_ID={$result['eventId']}");
        $this->line("TYPE_ID={$result['typeId']}");
        $this->line("PRODUCT_SLUG={$result['productSlug']}");
        $this->line("USER_COUNT={$users}");
        $this->components->warn('Run `konventix:load-test reset` before the first tier: it sets the quota and the stock.');

        return self::SUCCESS;
    }

    private function reset(LoadTestFixture $fixture, Brand $brand): int
    {
        $quota = max(1, (int) $this->option('quota'));
        $stock = max(1, (int) $this->option('stock'));

        $counts = $fixture->reset($brand, $quota, $stock);

        $this->components->info("Reset {$brand->slug}: quota {$quota}, stock {$stock}, nothing consumed.");
        $this->components->twoColumnDetail('Orders deleted', (string) $counts['orders']);
        $this->components->twoColumnDetail('Invoices deleted', (string) $counts['invoices']);
        $this->components->twoColumnDetail('Payments deleted', (string) $counts['payments']);
        $this->components->twoColumnDetail('Carts deleted', (string) $counts['carts']);
        $this->components->twoColumnDetail('Registrations deleted', (string) $counts['registrations']);
        $this->components->twoColumnDetail('Waitlist entries deleted', (string) $counts['waitlist']);
        $this->components->twoColumnDetail('Waiting-room keys forgotten', (string) $counts['waitingRoomKeys']);

        return self::SUCCESS;
    }

    /**
     * Exit code 1 when either the quota or the stock was oversold, so a
     * script can stop the tier sequence on it.
     */
    private function report(LoadTestFixture $fixture, Brand $brand): int
    {
        $report = $fixture->report($brand);

        if ($this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            foreach (['quota' => 'Ticket quota', 'stock' => 'Shop stock'] as $key => $label) {
                $row = $report[$key];
                $this->components->twoColumnDetail(
                    $label,
                    "capacity {$row['capacity']}, consumed {$row['consumed']}, held by rows {$row['held']}"
                        .($row['oversold'] ? ' — OVERSOLD' : '')
                        .($row['drift'] ? ' — counter and rows disagree' : ''),
                );
            }

            $this->components->twoColumnDetail('Waitlisted', (string) $report['quota']['waitlisted']);

            foreach ($report['orders'] as $status => $total) {
                $this->components->twoColumnDetail("Orders {$status}", (string) $total);
            }

            foreach ($report['payments'] as $provider => $total) {
                $this->components->twoColumnDetail("Payments via {$provider}", (string) $total);
            }
        }

        if ($report['oversold']) {
            $this->components->error('Oversold.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
