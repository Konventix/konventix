<?php

declare(strict_types=1);

namespace Konventix\Commerce\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Konventix\Commerce\Actions\SaveBookkeepingSettings;
use Konventix\Commerce\Bookkeeping\CollectDocumentJournal;
use Konventix\Commerce\Bookkeeping\DatevBuchungsstapelWriter;
use Konventix\Commerce\Bookkeeping\JournalCsvWriter;
use Konventix\Commerce\Data\CommerceBookkeepingSettingsData;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Commerce\Queries\BookkeepingSettingsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Operators\OperatorContext;

/**
 * The monthly hand-over to the tax advisor through the token API (#744,
 * ADR-0040): the console's `BookkeepingExportController` over the same Query
 * (`BookkeepingSettingsQuery`, `commerce.export-bookkeeping`) and the same
 * writers. Operator level: the taxpayer is the operator and the export spans
 * all its brands, so a brand-scoped token cannot hold the capability.
 *
 * The two downloads are the financial export of the whole operator and name
 * every buyer: personal-data reads, API only, no MCP tool.
 */
final class BookkeepingApiController
{
    #[Endpoint(summary: 'The operator\'s bookkeeping export settings: DATEV numbers and ledger accounts')]
    #[Returns(data: CommerceBookkeepingSettingsData::class)]
    public function settings(ActionDispatcher $dispatcher, OperatorContext $operator): JsonResponse
    {
        return response()->json(['data' => CommerceBookkeepingSettingsData::ofModel($this->settingsOf($dispatcher, $operator))->toArray()]);
    }

    #[Endpoint(summary: 'Replace the operator\'s bookkeeping export settings', errors: ['validation_failed'], request: CommerceBookkeepingSettingsData::class)]
    #[Returns(data: CommerceBookkeepingSettingsData::class)]
    public function update(Request $request, ActionDispatcher $dispatcher, OperatorContext $operator): JsonResponse
    {
        // The Query alone is the capability check: 403 before validation.
        $dispatcher->query(BookkeepingSettingsQuery::class, (string) $operator->id());
        $data = CommerceBookkeepingSettingsData::validateAndCreate($request->all());

        $dispatcher->dispatch(SaveBookkeepingSettings::class, (string) $operator->id(), $data->toAttributes());

        return $this->settings($dispatcher, $operator);
    }

    #[Endpoint(summary: 'Download the DATEV Buchungsstapel of a month', errors: ['validation_failed'], query: ['year' => 'int!', 'month' => 'int!'], file: 'text/csv')]
    public function datev(Request $request, ActionDispatcher $dispatcher, OperatorContext $operator, CollectDocumentJournal $collect, DatevBuchungsstapelWriter $writer): Response
    {
        $settings = $this->settingsOf($dispatcher, $operator);
        [$from, $to] = $this->period($request);

        return $this->download(
            $writer->build($settings, $collect->collect((string) $operator->id(), $from, $to, $settings), $from, $to, now()),
            $writer->filename($from),
            'text/csv; charset=windows-1252',
        );
    }

    #[Endpoint(summary: 'Download the document journal (invoices and credit notes) of a month', errors: ['validation_failed'], query: ['year' => 'int!', 'month' => 'int!'], file: 'text/csv')]
    public function journal(Request $request, ActionDispatcher $dispatcher, OperatorContext $operator, CollectDocumentJournal $collect, JournalCsvWriter $writer): Response
    {
        $settings = $this->settingsOf($dispatcher, $operator);
        [$from, $to] = $this->period($request);

        return $this->download($writer->build($collect->collect((string) $operator->id(), $from, $to, $settings)), $writer->filename($from), 'text/csv; charset=utf-8');
    }

    /**
     * The saved settings, or the defaulted unsaved instance, so exporting works
     * before anyone saved them. Asking is the capability check: a token without
     * `commerce.export-bookkeeping` is refused (403) before the request is looked at.
     */
    private function settingsOf(ActionDispatcher $dispatcher, OperatorContext $operator): BookkeepingSettings
    {
        $operatorId = (string) $operator->id();

        /** @var BookkeepingSettings $settings */
        $settings = $dispatcher->query(BookkeepingSettingsQuery::class, $operatorId)->firstOrNew(['operator_id' => $operatorId]);

        return $settings;
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function period(Request $request): array
    {
        $data = $request->validate([
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['required', 'integer', 'min:1', 'max:12'],
        ]);

        $from = Carbon::create((int) $data['year'], (int) $data['month'], 1)->startOfDay();

        return [$from, $from->copy()->endOfMonth()->endOfDay()];
    }

    private function download(string $content, string $filename, string $contentType): Response
    {
        return response($content, 200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
