<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Admin;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Commerce\Actions\SaveBookkeepingSettings;
use Konventix\Commerce\Bookkeeping\CollectDocumentJournal;
use Konventix\Commerce\Bookkeeping\DatevBuchungsstapelWriter;
use Konventix\Commerce\Bookkeeping\JournalCsvWriter;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Commerce\Queries\BookkeepingSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\SelectionClass;

/**
 * Operator console: the monthly hand-over to the tax advisor (ADR-0040).
 * Route middleware already requires the admin host, auth and
 * `platform.access-admin`; everything here additionally requires
 * `commerce.export-bookkeeping`. The operator — the taxpayer, D-COM-05 —
 * comes from the admin host's context; the export spans all of its brands.
 *
 * Dispatcher-only (ADR-0015): every method opens with `BookkeepingSettingsQuery`
 * — the capability check and the settings the export uses — and the settings
 * form saves through `SaveBookkeepingSettings`. The journal is assembled by
 * `CollectDocumentJournal` for the operator id this controller took from the
 * host, a read service rather than a Query because it spans invoices, credit
 * notes, order lines and payments.
 */
#[ConsoleSelectionClass(SelectionClass::OperatorLevel)]
class BookkeepingExportController
{
    public function index(ActionDispatcher $dispatcher, OperatorContext $operator): Response
    {
        $settings = $this->settingsOf($dispatcher, $operator);

        return Inertia::render('admin/bookkeeping/Index', [
            'settings' => [
                'consultantNumber' => $settings->consultant_number,
                'clientNumber' => $settings->client_number,
                'glAccountLength' => $settings->gl_account_length,
                'debtorAccount' => $settings->debtor_account,
                'revenueStandard' => $settings->revenue_standard,
                'revenueReduced' => $settings->revenue_reduced,
                'revenueReverseCharge' => $settings->revenue_reverse_charge,
                'revenueSmallBusiness' => $settings->revenue_small_business,
            ],
        ]);
    }

    public function saveSettings(Request $request, ActionDispatcher $dispatcher, OperatorContext $operator): RedirectResponse
    {
        // The Query alone is the capability check; nothing is read.
        $dispatcher->query(BookkeepingSettingsQuery::class, (string) $operator->id());

        $data = $request->validate([
            'consultant_number' => ['nullable', 'integer', 'min:1', 'max:9999999'],
            'client_number' => ['nullable', 'integer', 'min:1', 'max:99999'],
            'gl_account_length' => ['required', 'integer', 'min:4', 'max:8'],
            'debtor_account' => ['required', 'string', 'max:9', 'regex:/^\d+$/'],
            'revenue_standard' => ['required', 'string', 'max:9', 'regex:/^\d+$/'],
            'revenue_reduced' => ['required', 'string', 'max:9', 'regex:/^\d+$/'],
            'revenue_reverse_charge' => ['required', 'string', 'max:9', 'regex:/^\d+$/'],
            'revenue_small_business' => ['required', 'string', 'max:9', 'regex:/^\d+$/'],
        ]);

        $dispatcher->dispatch(SaveBookkeepingSettings::class, (string) $operator->id(), $data);

        return redirect()
            ->route('admin.bookkeeping.index')
            ->with('success', __('Bookkeeping settings saved.'));
    }

    public function downloadDatev(
        Request $request,
        ActionDispatcher $dispatcher,
        OperatorContext $operator,
        CollectDocumentJournal $collect,
        DatevBuchungsstapelWriter $writer,
    ): HttpResponse {
        $settings = $this->settingsOf($dispatcher, $operator);

        [$from, $to] = $this->period($request);

        $content = $writer->build(
            $settings,
            $collect->collect((string) $operator->id(), $from, $to, $settings),
            $from,
            $to,
            now(),
        );

        return $this->download($content, $writer->filename($from), 'text/csv; charset=windows-1252');
    }

    public function downloadJournal(
        Request $request,
        ActionDispatcher $dispatcher,
        OperatorContext $operator,
        CollectDocumentJournal $collect,
        JournalCsvWriter $writer,
    ): HttpResponse {
        $settings = $this->settingsOf($dispatcher, $operator);

        [$from, $to] = $this->period($request);

        $content = $writer->build(
            $collect->collect((string) $operator->id(), $from, $to, $settings),
        );

        return $this->download($content, $writer->filename($from), 'text/csv; charset=utf-8');
    }

    /**
     * The operator's saved settings, or the defaulted unsaved instance when
     * nothing was configured, so exporting works before anyone opens the
     * form. Asking is the capability check: a person without
     * `commerce.export-bookkeeping` is refused (403) before the request body
     * is looked at.
     */
    private function settingsOf(ActionDispatcher $dispatcher, OperatorContext $operator): BookkeepingSettings
    {
        $operatorId = (string) $operator->id();

        // The Query's builder already holds `operator_id = $operatorId`; with
        // no row yet, `firstOrNew()` answers the unsaved defaults the page shows.
        /** @var BookkeepingSettings $settings */
        $settings = $dispatcher->query(BookkeepingSettingsQuery::class, $operatorId)->firstOrNew(['operator_id' => $operatorId]);

        return $settings;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $from = Carbon::create($data['year'], $data['month'], 1)->startOfDay();

        return [$from, $from->copy()->endOfMonth()->endOfDay()];
    }

    private function download(string $content, string $filename, string $contentType): HttpResponse
    {
        return response($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
