<?php

declare(strict_types=1);

namespace Konventix\Platform\Operators;

use Carbon\CarbonInterface;
use Konventix\Platform\Brands\BrandContext;
use Konventix\Platform\Caching\BrandCache;
use Konventix\Platform\Caching\RequestMemo;
use Konventix\Platform\Enums\DateFormat;
use Konventix\Platform\Enums\TimeFormat;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;

/**
 * The one place the server writes a date a person reads (#242).
 *
 * `resources/js/lib/datetime.ts` does the same job in the browser from the
 * same shared setting; this side covers what the browser never sees — the
 * mails and the PDF documents. Modules reach it the way they already reach
 * `OperatorSettings`: a Platform service handing back plain strings, so
 * nothing has to import the `Operator` model across a boundary (ADR-0004).
 *
 * It decides the *shape* of a date, and converts the clock only when asked
 * to. A mail renders an instant on the *brand's* clock (#131/#5): the caller
 * resolves that zone — `Messaging\Sending\ResolveBrandTimezone`, which
 * Platform may not import, being the kernel — and passes it in. A value from a
 * `date` column (an invoice's `issued_on`, a repayment deadline) is a day and
 * has no clock to convert: those callers pass nothing, deliberately, because
 * shifting a day by an offset is how a deadline lands on the wrong date.
 *
 * Two kinds of output, mirroring the browser (ADR-0088, D-PLT-19):
 *
 * - **Numeric** (`date()`, `time()`, `dateTime()`) — the operator's pattern, or
 *   with `automatic` the digits of the language the code is running under
 *   (Carbon's `L` and `LT`). Invoices, credit notes, deadlines and every
 *   other number-and-separator date go through these.
 * - **Worded** (`wordedDate()`, `wordedDateTime()`, `wordedRange()`) — month
 *   names in the language the code is running under, whatever the pattern:
 *   the date of an event on a ticket (D-PLT-22). The language is the one
 *   `Locales::within()` set (Carbon's locale), so a caller formats inside the
 *   recipient's window; outside one it is the request's or the worker's.
 *
 * Deliberately not a singleton: under Octane a cached operator row would
 * outlive the change that edited it. Memoised per request in `RequestMemo`, under the cache
 * versions; the instance holds nothing, so it may be injected anywhere.
 */
final class OperatorDateTimeFormat
{
    public function date(CarbonInterface $at, ?string $zone = null): string
    {
        $moment = $this->on($at, $zone);
        $pattern = $this->dateFormat()->phpFormat();

        // `automatic` has no pattern of its own: `L` is the ambient locale's
        // numeric date (`08.09.2026`, `09/08/2026`).
        return $pattern === null ? $moment->isoFormat('L') : $moment->format($pattern);
    }

    public function time(CarbonInterface $at, ?string $zone = null): string
    {
        $moment = $this->on($at, $zone);
        $pattern = $this->timeFormat()->phpFormat();

        return $pattern === null ? $moment->isoFormat('LT') : $moment->format($pattern);
    }

    public function dateTime(CarbonInterface $at, ?string $zone = null): string
    {
        $moment = $this->on($at, $zone);

        return $this->date($moment).' '.$this->time($moment);
    }

    /**
     * A date in words of the ambient language — `Nov 20, 2026`, `20. Nov 2026`
     * — whatever numeric pattern the operator chose. Carbon's `ll` is the
     * locale's own medium date, so the word order is the language's and not a
     * pattern this class would have to keep per locale.
     */
    public function wordedDate(CarbonInterface $at, ?string $zone = null): string
    {
        return $this->on($at, $zone)->isoFormat('ll');
    }

    /**
     * `wordedDate()` and the time on the operator's clock.
     */
    public function wordedDateTime(CarbonInterface $at, ?string $zone = null): string
    {
        $moment = $this->on($at, $zone);

        return $this->wordedDate($moment).', '.$this->time($moment);
    }

    /**
     * Two moments as one range, the shared day said once: `Nov 20, 2026,
     * 18:00 – 22:00`, or both ends in full when the days differ — what
     * `Intl.DateTimeFormat#formatRange` does in the browser.
     *
     * Hand it an event's wall clock as stored and name no zone: it prints the
     * digits it was given, which is the point of ADR-0027 (see
     * `.ai/rules/tickets.md` — a zone here would convert them).
     */
    public function wordedRange(CarbonInterface $startsAt, CarbonInterface $endsAt, ?string $zone = null): string
    {
        $from = $this->on($startsAt, $zone);
        $to = $this->on($endsAt, $zone);

        if ($from->isSameDay($to)) {
            return $this->wordedDate($from).', '.$this->time($from).' – '.$this->time($to);
        }

        return $this->wordedDateTime($from).' – '.$this->wordedDateTime($to);
    }

    /**
     * The same moment on the named clock, or exactly as handed over when no
     * clock was named. Copied rather than mutated: the caller's Carbon is
     * usually a model attribute, and a `setTimezone()` on it would change what
     * the *next* line of the same mail prints.
     */
    private function on(CarbonInterface $at, ?string $zone): CarbonInterface
    {
        return $zone === null ? $at : $at->copy()->setTimezone($zone);
    }

    public function dateFormat(): DateFormat
    {
        return DateFormat::tryFrom((string) $this->settings()['date_format'])
            ?? DateFormat::DayMonthYear;
    }

    public function timeFormat(): TimeFormat
    {
        return TimeFormat::tryFrom((string) $this->settings()['time_format'])
            ?? TimeFormat::TwentyFourHour;
    }

    /**
     * The operator this request runs as, the one behind the brand it
     * resolved, else the only operator there is.
     *
     * The three steps are the three places the answer can come from: the
     * admin host resolves an operator, a brand host resolves a brand that
     * belongs to one, and a queued mail has neither host nor request. There
     * is exactly one operator row per instance by construction (ADR-0001), so
     * the last step is not a guess — it is the same row the console edits.
     * Before install has seeded one, both settings fall back to the German
     * convention the instance already prints on its invoices.
     *
     * @return array{date_format: string|null, time_format: string|null}
     */
    private function settings(): array
    {
        $operator = app(OperatorContext::class)->current();

        if ($operator instanceof Operator) {
            return [
                'date_format' => $operator->date_format,
                'time_format' => $operator->time_format,
            ];
        }

        $brand = app(BrandContext::class)->current();
        $cache = app(BrandCache::class);

        // The versions are in the key, so an operator edit in this request
        // (its brands and the global version are bumped) is seen by it.
        $memoKey = 'operator-format:'.($brand?->getKey() ?? 'none').':'.$cache->globalVersion().':'.($brand === null ? 0 : $cache->version($brand->getKey()));

        /** @var array{date_format: string|null, time_format: string|null} */
        return app(RequestMemo::class)->remember($memoKey, fn (): array => $this->resolve($brand));
    }

    /**
     * @return array{date_format: string|null, time_format: string|null}
     */
    private function resolve(?Brand $brand): array
    {
        // A brand host: the brand's operator, from the per-brand cache
        // rather than the operator row (0.24.0 §4a).
        if ($brand !== null && $brand->operator_id !== null) {
            $preferences = app(BrandOperatorPreferences::class)->forBrand($brand);

            // Both null only when the operator row is gone: fall through to
            // the instance's operator, as before.
            if ($preferences['date_format'] !== null || $preferences['time_format'] !== null) {
                return ['date_format' => $preferences['date_format'], 'time_format' => $preferences['time_format']];
            }
        }

        // Both columns in one row, cached under the global version (any
        // operator change bumps it, `InvalidateBrandCache`).
        /** @var array{date_format: string|null, time_format: string|null} */
        return app(BrandCache::class)->rememberGlobal('operator-format-first', static function (): array {
            $row = Operator::query()->orderBy('created_at')->first(['date_format', 'time_format']);

            return ['date_format' => $row?->date_format, 'time_format' => $row?->time_format];
        });
    }
}
