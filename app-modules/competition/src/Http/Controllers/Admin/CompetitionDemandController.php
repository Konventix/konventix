<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Competition\Actions\ExportCompetitionEntrants;
use Konventix\Competition\Console\DemandOverviewReader;
use Konventix\Competition\Data\CompetitionDemandRowData;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Queries\CompetitionsAdminQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Exports\ExcelCsv;
use Konventix\Platform\Operators\ConsoleEventSources;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Operator console: how much demand an event's tournaments have drawn
 * (D-CMP-45). Pre-signup is a binding entry, and the organizers decide
 * about halls, servers and brackets long before the doors open, so this is
 * the one page that says, per competition, how many entries stand and how
 * many are still short, how many people that is, how many would play, how
 * full the limit is and when signup closes. Beside it, one CSV per
 * competition for the people who plan outside the console.
 *
 * Both are behind `competition.view-competitions`, the capability that
 * already shows the field of a competition on its entrants panel: the
 * competitions are read through `CompetitionsAdminQuery`, which asks it
 * first (403), and the event is then checked against the console's events
 * (404 for another operator's, the module-off page for a brand that runs no
 * tournaments). The export is recorded in the audit trail before the stream
 * starts (`ExportCompetitionEntrants`). Console copy is English.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
final class CompetitionDemandController
{
    use ScopesToOperator;

    public function index(string $event, ConsoleEventSources $sources, ActionDispatcher $dispatcher, DemandOverviewReader $reader): Response
    {
        $known = $this->knownEvent($dispatcher, $sources, $event);

        $competitions = $dispatcher->query(CompetitionsAdminQuery::class, [$known['brandId']])
            ->where('event_id', $event)
            ->orderBy('starts_at')
            ->orderBy('name')
            ->get();

        return Inertia::render('admin/competitions/Demand', [
            'event' => ['id' => $known['id'], 'name' => $known['name']],
            ...$this->overviewProps($reader->overview($competitions)),
        ]);
    }

    /**
     * The CSV of one competition's field, every player of every entry that
     * holds a slot. Streamed in one pass: a competition has hundreds of
     * players at most.
     */
    public function export(string $competition, ActionDispatcher $dispatcher, DemandOverviewReader $reader): StreamedResponse
    {
        $model = $this->competitionRow($dispatcher, $competition);
        $rows = $reader->exportRows($model);

        $dispatcher->dispatch(ExportCompetitionEntrants::class, $model, ['rows' => count($rows)]);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            ExcelCsv::begin($out);
            ExcelCsv::put($out, [
                __('Team'), __('Entry'), __('Role'), __('Name'), __('Username'), __('Ticket'),
            ]);

            foreach ($rows as $row) {
                ExcelCsv::put($out, [
                    ExcelCsv::cell($row['team']),
                    $row['state'],
                    $row['role'],
                    ExcelCsv::cell($row['name']),
                    ExcelCsv::cell($row['handle']),
                    ExcelCsv::cell($row['ticket']),
                ]);
            }

            fclose($out);
        }, $this->fileName($model), ['Content-Type' => 'text/csv']);
    }

    /**
     * The event's row from the console's own list, or 404; a brand in scope
     * with Competition off answers the "module not enabled" page. The
     * capability is asked before this by the Query the caller runs next, so
     * the order is the addendum's (§8 #1, #2) either way: an account without
     * `view-competitions` reads 403 for any event id, real or not.
     *
     * @return array{id: string, name: string, brandId: string}
     */
    private function knownEvent(ActionDispatcher $dispatcher, ConsoleEventSources $sources, string $event): array
    {
        // Asked for its capability only; nothing is read from this builder.
        $dispatcher->query(CompetitionsAdminQuery::class, []);

        $known = collect($sources->eventsFor(null))->firstWhere('id', $event);

        abort_if($known === null || ! app(ConsoleScope::class)->allows($known['brandId']), 404);

        $this->ensureOperatorOwns($known['brandId']);

        return $known;
    }

    /**
     * @param  array{rows: list<CompetitionDemandRowData>, players: int, interested: int}  $overview
     * @return array{competitions: list<CompetitionDemandRowData>, totals: array{players: int, interested: int}}
     */
    private function overviewProps(array $overview): array
    {
        return [
            'competitions' => $overview['rows'],
            'totals' => ['players' => $overview['players'], 'interested' => $overview['interested']],
        ];
    }

    private function fileName(Competition $competition): string
    {
        return 'entrants-'.Str::slug($competition->slug !== '' ? $competition->slug : $competition->name).'.csv';
    }
}
