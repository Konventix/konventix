<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Konventix\Messaging\Actions\SendTestMail;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Enums\DateFormat;
use Konventix\Platform\Enums\TimeFormat;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Models\Operator;
use Konventix\Platform\Operators\OperatorContext;
use Konventix\Platform\Operators\OperatorDateTimeFormat;

/**
 * The operator this instance runs as, in context the way the admin host puts
 * it there — the test suite seeds a brand (and with it an operator) for every
 * database-backed test, so "the only row there is" would be ambiguous here in
 * a way it never is in production.
 */
function operatorFormatting(string $dateFormat, string $timeFormat): void
{
    app(OperatorContext::class)->set(
        Operator::factory()->create(['date_format' => $dateFormat, 'time_format' => $timeFormat]),
    );
}

/**
 * One instance, one way of writing a date (#242).
 *
 * The setting is operator level rather than brand level: an invoice, a
 * dunning mail and a console table all name the same moment, and a brand-level
 * knob would let two of them disagree about how — with the operator, who is
 * the legal sender of all three, unable to say which is right.
 *
 * `Intl` renders it in the browser; this service renders it everywhere the
 * server writes a date a person reads — mails and the PDF documents. The
 * bookkeeping exports are deliberately not routed through it: DATEV and the
 * journal CSV have formats their *reader* fixes, not the operator.
 */
it('writes a date the way the operator asked for it', function (DateFormat $format, string $expected): void {
    operatorFormatting($format->value, '24h');

    expect(app(OperatorDateTimeFormat::class)->date(Carbon::parse('2026-09-08 14:05:00')))
        ->toBe($expected);
})->with([
    [DateFormat::DayMonthYear, '08.09.2026'],
    [DateFormat::MonthDayYear, '09/08/2026'],
    [DateFormat::YearMonthDay, '2026-09-08'],
]);

it('writes a time on the clock the operator asked for', function (TimeFormat $format, string $expected): void {
    operatorFormatting('DD.MM.YYYY', $format->value);

    expect(app(OperatorDateTimeFormat::class)->time(Carbon::parse('2026-09-08 14:05:00')))
        ->toBe($expected);
})->with([
    [TimeFormat::TwentyFourHour, '14:05'],
    [TimeFormat::TwelveHour, '2:05 PM'],
]);

it('joins the two for a timestamp', function (): void {
    operatorFormatting('MM/DD/YYYY', '12h');

    expect(app(OperatorDateTimeFormat::class)->dateTime(Carbon::parse('2026-09-08 14:05:00')))
        ->toBe('09/08/2026 2:05 PM');
});

it('falls back to the German convention when nothing has been chosen', function (): void {
    // Install-time reaches the formatter before a row is seeded, and a
    // hand-edited column can hold anything; a mail that renders "Invalid" is
    // worse than one that renders the default the operator would have picked.
    app(OperatorContext::class)->set(
        Operator::factory()->create(['date_format' => '', 'time_format' => '']),
    );

    expect(app(OperatorDateTimeFormat::class)->dateTime(Carbon::parse('2026-09-08 14:05:00')))
        ->toBe('08.09.2026 14:05');
});

it('converts to the clock the caller names, and to none when it names none', function (): void {
    // The brand timezone (#131/#5): the caller resolves it —
    // `Messaging\Sending\ResolveBrandTimezone`, which Platform may not import,
    // being the kernel — and hands it over. Without one the moment is printed
    // exactly as it arrived, which is what a `date` column wants: a day has no
    // clock, and shifting one by an offset is how a deadline lands on the
    // wrong date.
    operatorFormatting('DD.MM.YYYY', '24h');

    $instant = Carbon::parse('2026-09-08T22:30:00+00:00');

    expect(app(OperatorDateTimeFormat::class)->dateTime($instant, 'Europe/Berlin'))
        ->toBe('09.09.2026 00:30')
        ->and(app(OperatorDateTimeFormat::class)->date($instant, 'Europe/Berlin'))
        ->toBe('09.09.2026')
        ->and(app(OperatorDateTimeFormat::class)->dateTime($instant))
        ->toBe('08.09.2026 22:30');
});

it('leaves the caller’s own Carbon on the clock it was on', function (): void {
    // A mail prints several dates off the same model. Mutating the attribute
    // to convert it would change what the next line reads.
    operatorFormatting('DD.MM.YYYY', '24h');

    $instant = Carbon::parse('2026-09-08T22:30:00+00:00');

    app(OperatorDateTimeFormat::class)->dateTime($instant, 'Australia/Sydney');

    expect($instant->format('d.m.Y H:i'))->toBe('08.09.2026 22:30');
});

it('shares the operator’s format with every page', function (): void {
    $brand = $this->withBrand();
    $brand->operator->forceFill(['date_format' => 'MM/DD/YYYY', 'time_format' => '12h'])->save();

    $this->get('/')
        ->assertInertia(fn ($page) => $page
            ->where('dateTimeFormat.date', 'MM/DD/YYYY')
            ->where('dateTimeFormat.time', '12h'));
});

it('reaches the mails the server renders, not only the pages the browser does', function (): void {
    // The criterion behind the sweep: an operator who picks MM/DD/YYYY reads
    // it on the console *and* in the mail, because both ask the same service.
    // `SendTestMail` is the shortest path to a rendered payload; the invoice,
    // dunning and deadline mails go through the identical call.
    $brand = $this->withBrand();
    $brand->operator->forceFill(['date_format' => 'MM/DD/YYYY', 'time_format' => '12h'])->save();
    app(OperatorContext::class)->set($brand->operator);

    Mail::fake();

    app(SendTestMail::class)->handle($brand, 'operator@example.test');

    expect(MessageRecord::withoutBrandScope()->sole()->payload['date'])
        ->toBe(now()->format('m/d/Y'));
});

/**
 * ADR-0088 / D-PLT-19: "Automatic" hands the digits to the language. The
 * server asks Carbon, whose `L` and `LT` are the locale's own numeric date and
 * clock, under the window `Locales::within()` opens for the recipient.
 */
it('writes the digits in the language of the window when the operator chose automatic', function (string $locale, string $date, string $time): void {
    operatorFormatting('automatic', 'automatic');

    $at = Carbon::parse('2026-09-08 14:05:00');

    $written = app(Locales::class)->within($locale, fn (): array => [
        app(OperatorDateTimeFormat::class)->date($at),
        app(OperatorDateTimeFormat::class)->time($at),
        app(OperatorDateTimeFormat::class)->dateTime($at),
    ]);

    expect($written)->toBe([$date, $time, $date.' '.$time]);
})->with([
    'german' => ['de', '08.09.2026', '14:05'],
    'english' => ['en', '09/08/2026', '2:05 PM'],
]);

it('keeps a fixed pattern whatever language the window is in', function (): void {
    operatorFormatting('DD.MM.YYYY', '24h');

    $written = app(Locales::class)->within('en', fn (): string => app(OperatorDateTimeFormat::class)->dateTime(Carbon::parse('2026-09-08 14:05:00')));

    expect($written)->toBe('08.09.2026 14:05');
});

it('words a date in the language of the window, whatever the pattern is', function (string $pattern): void {
    operatorFormatting($pattern, '24h');

    $at = Carbon::parse('2026-11-20 18:00:00');
    $format = app(OperatorDateTimeFormat::class);

    expect(app(Locales::class)->within('en', fn (): string => $format->wordedDate($at)))->toBe('Nov 20, 2026')
        ->and(app(Locales::class)->within('de', fn (): string => $format->wordedDate($at)))->toBe('20. Nov 2026')
        ->and(app(Locales::class)->within('en', fn (): string => $format->wordedDateTime($at)))->toBe('Nov 20, 2026, 18:00');
})->with(['DD.MM.YYYY', 'MM/DD/YYYY', 'YYYY-MM-DD', 'automatic']);

it('words a range with the shared day said once', function (): void {
    operatorFormatting('DD.MM.YYYY', '24h');

    $format = app(OperatorDateTimeFormat::class);
    $evening = [Carbon::parse('2026-11-20 18:00:00'), Carbon::parse('2026-11-20 22:00:00')];
    $weekend = [Carbon::parse('2026-11-20 17:00:00'), Carbon::parse('2026-11-22 13:00:00')];

    $written = app(Locales::class)->within('en', fn (): array => [
        $format->wordedRange(...$evening),
        $format->wordedRange(...$weekend),
    ]);

    expect($written)->toBe([
        'Nov 20, 2026, 18:00 – 22:00',
        'Nov 20, 2026, 17:00 – Nov 22, 2026, 13:00',
    ]);
});

it('prints the digits it was handed when no zone is named, so a wall clock stays a wall clock', function (): void {
    // `.ai/rules/tickets.md`: an event's `starts_at` carries no offset (ADR-0027);
    // a zone passed to the formatter would shift it.
    operatorFormatting('DD.MM.YYYY', '24h');

    $wallClock = Carbon::parse('2026-11-20 18:00:00', 'UTC');

    expect(app(Locales::class)->within('en', fn (): string => app(OperatorDateTimeFormat::class)->wordedDateTime($wallClock)))
        ->toBe('Nov 20, 2026, 18:00');
});

it('starts a new operator on automatic and leaves an existing one on what it holds', function (): void {
    $created = Operator::query()->create(['name' => 'Fresh', 'legal_name' => 'Fresh e.V.', 'contact_email' => 'fresh@example.test'])->refresh();
    $chosen = Operator::factory()->create(['date_format' => 'MM/DD/YYYY', 'time_format' => '12h'])->refresh();

    expect($created->date_format)->toBe('automatic')
        ->and($created->time_format)->toBe('automatic')
        ->and($chosen->date_format)->toBe('MM/DD/YYYY')
        ->and($chosen->time_format)->toBe('12h');
});
