<?php

declare(strict_types=1);

namespace Konventix\Commerce\Bookkeeping;

use Carbon\CarbonInterface;
use Konventix\Commerce\Enums\PaymentMethod;

/**
 * The human-readable companion (ADR-0040): one line per document, UTF-8
 * with BOM (so spreadsheet software detects the encoding), semicolons —
 * for the operator to eyeball and for advisors who do not run DATEV.
 */
final class JournalCsvWriter
{
    /**
     * @param  list<JournalEntry>  $entries
     */
    public function build(array $entries): string
    {
        $lines = [implode(';', [
            'Belegart', 'Belegnummer', 'Datum', 'Marke', 'Käufer', 'Land',
            'USt-IdNr', 'Steuerbehandlung', 'Netto', 'Steuer', 'Brutto', 'Währung',
            'Zahlungsanbieter', 'Zahlungsart',
        ])];

        foreach ($entries as $entry) {
            $lines[] = implode(';', [
                $entry->isCreditNote() ? 'Gutschrift' : 'Rechnung',
                $this->field($entry->number),
                $entry->issuedOn->format('d.m.Y'),
                $this->field($entry->brandName),
                $this->field($entry->buyerName),
                $this->field($entry->countryCode ?? ''),
                $this->field($entry->vatId ?? ''),
                $entry->treatment->value,
                $this->decimal($entry->totalNet),
                $this->decimal($entry->totalTax),
                $this->decimal($entry->totalGross),
                $entry->currency,
                // ADR-0046: which provider settled the underlying order,
                // blank when it hasn't (yet) settled through one.
                $entry->provider ?? '',
                // #359: how it was booked (Überweisung, Bar, ...), blank
                // when no method was recorded.
                $this->methodLabel($entry->method),
            ]);
        }

        return "\u{FEFF}".implode("\r\n", $lines)."\r\n";
    }

    public function filename(CarbonInterface $from): string
    {
        return sprintf('Rechnungsjournal_%s.csv', $from->format('Y_m'));
    }

    private function methodLabel(?string $method): string
    {
        $booked = $method === null ? null : PaymentMethod::tryFrom($method);

        return $booked === null ? '' : $booked->label();
    }

    private function field(string $value): string
    {
        return '"'.str_replace('"', '""', $value).'"';
    }

    private function decimal(string $amount): string
    {
        return str_replace('.', ',', $amount);
    }
}
