<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/*
|--------------------------------------------------------------------------
| One way to put a timestamp on screen
|--------------------------------------------------------------------------
|
| `resources/js/lib/datetime.ts` reads the viewing person's own zone
| (`users.timezone`, #243) and the operator's date and time format (#242). A
| page that builds its own `Intl.DateTimeFormat` or reaches for
| `toLocaleString()` reads neither, and nothing about the page says so — which
| is how the console's "Placed" column and /my/orders came to print the same
| instant two different ways.
|
| A grep is a blunt rule. A blunt rule is what a sweep needs to stay swept.
|
*/

/**
 * Project root. Unit tests do not boot the framework, so `base_path()` is not
 * available here.
 */
function frontendPath(string $to = ''): string
{
    return rtrim(dirname(__DIR__, 2).'/'.$to, '/');
}

/**
 * Every hand-written Vue and TypeScript source the host and the modules ship.
 *
 * @return array<string, string> relative path => contents
 */
function frontendSources(): array
{
    $finder = (new Finder)
        ->files()
        ->name('*.ts')
        ->name('*.vue')
        ->in([frontendPath('resources/js')])
        ->append(
            (new Finder)
                ->files()
                ->name('*.ts')
                ->name('*.vue')
                ->in(glob(frontendPath('app-modules/*/resources/js'), GLOB_ONLYDIR) ?: []),
        );

    $sources = [];

    foreach ($finder as $file) {
        $sources[str_replace(frontendPath().'/', '', $file->getRealPath())] = $file->getContents();
    }

    return $sources;
}

it('routes every timestamp on screen through the shared helper', function (): void {
    // The helper itself is the one place an `Intl.DateTimeFormat` is built,
    // and its own tests name the API they pin.
    $allowed = [
        'resources/js/lib/datetime.ts',
        'resources/js/lib/datetime.test.ts',
        // The door shows the device's own clock; it cannot import the app helper.
        'resources/js/entrance/lib/clock.ts',
    ];

    $offenders = [];

    foreach (frontendSources() as $path => $contents) {
        if (in_array($path, $allowed, true)) {
            continue;
        }

        if (preg_match('/\bnew Intl\.DateTimeFormat\b|\.toLocale(Date|Time)?String\(/', $contents) === 1) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

/**
 * Every `{{ … }}` and `v-text` in a template, as the expression inside it.
 *
 * @return list<string>
 */
function templateRenderings(string $markup): array
{
    preg_match_all('/\{\{(.+?)\}\}|v-text="([^"]+)"/s', $markup, $matches, PREG_SET_ORDER);

    return array_map(
        static fn (array $match): string => trim($match[2] ?? $match[1]),
        $matches,
    );
}

it('renders no timestamp straight out of a prop', function (): void {
    // Review finding 2: the first rule above only ever saw two call patterns,
    // and roughly fourteen timestamps were being interpolated raw — a
    // `toDateTimeString()` from a controller printed as `2026-09-08 14:05:00`,
    // honouring neither the reader's zone (#243) nor the operator's format
    // (#242). A grep for the *call* could not see them; a grep for the *name*
    // can, because the codebase names its instants and dates consistently.
    //
    // A value that is deliberately raw — a machine attribute, never an event
    // time (ADR-0088: those go through `formatEventDateTime()`/
    // `formatEventRange()`, and the guard below refuses "wall clock" as a
    // reason) — says so with a `datetime-raw: <expression>` comment in the
    // same file, which is a list the next sweep starts from rather than a
    // grep it has to invent again.
    //
    // Two blind spots, named so the next reader does not mistake green for
    // proof: a raw instant handed to a *prop or attribute*
    // (`:when="order.placedAt"`) is not a rendering and is not matched, and
    // one `datetime-raw:` marker whitelists every occurrence of that
    // expression in its file rather than the one line it sits beside.
    $dateish = '/\b[a-z]\w*(At|On|Date|Time|Deadline|Since|Until)\b/';

    $offenders = [];

    foreach (frontendSources() as $path => $contents) {
        // `datetime-raw: <expression> — why`, in an HTML comment beside the
        // value. Everything from the em dash on is the reason, for a reader
        // rather than for this test.
        preg_match_all('/datetime-raw:\s*(.+)/', $contents, $markers);
        $allowed = array_map(
            static fn (string $marker): string => trim(explode('—', str_replace('-->', '', $marker))[0]),
            $markers[1],
        );

        // Table columns live in a `columns.ts`, not in a template, and read
        // their value off `row.original`. Same rule, different syntax. Only
        // a file that names `row.original.` can match, and the leading
        // `.{0,120}` makes the pattern backtrack 120 characters at every
        // offset of every other file — the generated Wayfinder routes
        // included — which was 20 of this file's 21 seconds (#585).
        $cells = [];

        if (str_contains($contents, 'row.original.')) {
            preg_match_all(
                // Not a *test* on the value — `x !== null ? … : …` asks whether
                // there is one to render, and the rendering itself is matched
                // separately.
                '/(.{0,120})(row\.original\.\w*(?:At|On|Date|Time|Deadline|Since|Until))\b(?!\s*(?:===|!==|==|!=|\?\.|&&|\|\|))/s',
                $contents,
                $cells,
                PREG_SET_ORDER,
            );
        }

        foreach ($cells as $cell) {
            // Wrapped in a `format…()` call, possibly across a line break.
            if (preg_match('/\bformat[A-Za-z]*\s*\(\s*$/', $cell[1]) === 1) {
                continue;
            }

            // The `datetime-raw:` marker lines themselves, and the values
            // they name.
            if (preg_match('/datetime-raw:[^\n]*$/', $cell[1]) === 1
                || in_array($cell[2], $allowed, true)) {
                continue;
            }

            // `<time datetime="…">` and its `h('time', { datetime })` twin:
            // that attribute is machine-readable ISO 8601 by definition and
            // must not be localised — the text inside the element is what a
            // person reads, and that is checked like any other rendering.
            if (preg_match('/datetime["\']?\s*[:=]\s*$/', $cell[1]) === 1) {
                continue;
            }

            $offenders[] = $path.': '.trim(preg_replace('/\s+/', ' ', $cell[0]));
        }

        foreach (templateRenderings($contents) as $expression) {
            if (preg_match($dateish, $expression) !== 1) {
                continue;
            }

            // Wrapped in a `format…()` call, which is the whole point — the
            // shared helpers and the page-local wrappers around them all
            // carry the prefix, which is why it is the naming convention.
            if (preg_match('/\bformat[A-Za-z]*\s*\(/', $expression) === 1) {
                continue;
            }

            if (in_array(preg_replace('/\s+/', ' ', $expression), $allowed, true)) {
                continue;
            }

            $offenders[] = $path.': '.preg_replace('/\s+/', ' ', $expression);
        }
    }

    expect($offenders)->toBe([]);
});

/**
 * The reasons every `datetime-raw:` marker in a source gives, comment
 * delimiters stripped. A marker is `datetime-raw: <expression> — why`; the
 * why may run on over several lines of the same comment.
 *
 * @return list<string>
 */
function datetimeRawReasons(string $contents): array
{
    preg_match_all('/datetime-raw:(.*?)(?:-->|\*\/|\n\s*\n|\z)/s', $contents, $matches, PREG_OFFSET_CAPTURE);

    $reasons = [];

    foreach ($matches[0] as $index => [, $offset]) {
        $reason = $matches[1][$index][0];
        $lineStart = strrpos(substr($contents, 0, $offset), "\n");
        $before = substr($contents, $lineStart === false ? 0 : $lineStart, $offset - ($lineStart === false ? 0 : $lineStart));

        // A `//` comment ends with its line; the others run to their closer.
        if (str_contains($before, '//')) {
            $reason = explode("\n", $reason)[0];
        }

        $reasons[] = trim(preg_replace('/\s+/', ' ', $reason) ?? $reason);
    }

    return $reasons;
}

it('does not take "wall clock" as a reason to print a time raw', function (): void {
    // ADR-0088: an event's time is an instant plus the event's zone, and the
    // browser words it with `formatEventDateTime()` / `formatEventRange()` on
    // the event's own clock — in the reader's language, with the zone named
    // for a reader whose clock differs. "It is the organizer's wall clock" was
    // the reason ten markers gave for printing the digits as sent, which is
    // exactly what showed an English reader a German date (B1, 0.33.0). What
    // is left to mark is a machine attribute, never an event time.
    $offenders = [];

    foreach (frontendSources() as $path => $contents) {
        foreach (datetimeRawReasons($contents) as $reason) {
            if (preg_match('/wall[\s-]?clock|ADR-0027/i', $reason) === 1) {
                $offenders[] = $path.': '.$reason;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('knows a wall-clock reason when it meets one', function (): void {
    // A guard that cannot fail passes forever: prove the reader above finds a
    // reason in each of the comment shapes the markers came in.
    $html = "<!--\n    datetime-raw: event.startsAt\n    An event time is the organizer's wall clock (ADR-0027).\n-->";
    $inline = '<!-- datetime-raw: props.eventWhen — the organizer\'s wall clock, formatted on the server -->';
    $script = "// datetime-raw: invite.expiresAt — formatted on the server\nconst x = 'ADR-0027';";

    expect(datetimeRawReasons($html))->toHaveCount(1)
        ->and(datetimeRawReasons($html)[0])->toContain('wall clock')
        ->and(datetimeRawReasons($inline)[0])->toContain('wall clock')
        ->and(datetimeRawReasons($script)[0])->toContain('formatted on the server')
        ->and(datetimeRawReasons($script)[0])->not->toContain('ADR-0027');
});

it('is looking at the tree it thinks it is', function (): void {
    // A guard that silently searches nothing passes forever.
    $sources = frontendSources();

    expect(count($sources))->toBeGreaterThan(200)
        ->and($sources)->toHaveKey('resources/js/lib/datetime.ts');
});

/*
|--------------------------------------------------------------------------
| An instant leaves a Data class with its offset (#208, #217, #238)
|--------------------------------------------------------------------------
|
| The pages above format an instant in the reader's zone, and they can only
| do that when the server sent one. `->format('Y-m-d H:i')` on a UTC Carbon
| drops the offset: the browser reads the digits as its own clock and the
| console shows 21:55 where Berlin's clock said 23:55 — the bug #208 fixed for
| registrations and #238 for the delivery log and the orders, and the one the
| rest of the modules' Data classes was waiting to grow back. The frontend
| guard cannot see it (the string it renders is not named like a timestamp
| the day someone calls it `label`), so the Data class is where this is
| stopped. `.ai/rules/data.md` has the rule.
|
*/

/**
 * Every Data class source with its comments cut out, so a docblock that talks
 * about `format('Y-m-d H:i')` — as `MyRegistrationData` does, to say why it
 * no longer calls it — is not mistaken for a call.
 *
 * @return array<string, string> relative path => code
 */
function dataClassCode(): array
{
    $finder = (new Finder)
        ->files()
        ->name('*.php')
        ->in(glob(frontendPath('app-modules/*/src/Data'), GLOB_ONLYDIR) ?: []);

    $sources = [];

    foreach ($finder as $file) {
        $code = '';

        foreach (token_get_all($file->getContents()) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= $token[1];

                continue;
            }

            $code .= $token;
        }

        $sources[str_replace(frontendPath().'/', '', $file->getRealPath())] = $code;
    }

    ksort($sources);

    return $sources;
}

/**
 * The calls in one Data class source that print a time of day without saying
 * which zone it is in.
 *
 * Two shapes: a `->format()`/`->translatedFormat()` whose literal pattern has
 * an hour (`H`, `G`, `h`, `g`) and no zone or instant token (`e`, `O`, `P`,
 * `p`, `T`, `c`, `r`, `U`), and the Carbon shortcuts that are the same thing
 * spelled differently (`toDateTimeString()` and its kin). A date alone
 * (`format('Y-m-d')`, `toDateString()`) is a calendar day and is fine.
 *
 * A blind spot, named so a green run is not read as proof: a pattern held in
 * a constant or a variable (`->format(self::STAMP)`) has no literal to read,
 * and `(string) $carbon` casts through Carbon's own zone-less default.
 *
 * @return list<string>
 */
function zonelessInstantCalls(string $code): array
{
    $offenders = [];

    preg_match_all('/->(?:format|translatedFormat)\(\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $code, $formats, PREG_SET_ORDER);

    foreach ($formats as $format) {
        // `\H` is a literal "H", not an hour.
        $pattern = preg_replace('/\\\\./', '', $format[2]) ?? $format[2];

        if (preg_match('/[HGhg]/', $pattern) === 1 && preg_match('/[eOPpTcrU]/', $pattern) !== 1) {
            $offenders[] = $format[0].')';
        }
    }

    preg_match_all('/->(?:toDateTimeString|toDateTimeLocalString|toDateTimeStringWithMicro|toTimeString|toDayDateTimeString)\(/', $code, $shortcuts);

    return [...$offenders, ...$shortcuts[0]];
}

/**
 * The Data classes that deliberately send an event's wall clock rather than
 * an instant, and why. A reader's zone is the wrong one for these, so they do
 * not carry an offset; every other class sends `toIso8601String()` (ADR-0027,
 * ADR-0088).
 */
const WALL_CLOCK_DATA_CLASSES = [
    // The event form's own fields: `starts_at`/`ends_at` are stored as the
    // organizer typed them, and `startsAtInstant()` does the conversion
    // (ADR-0027).
    'app-modules/event/src/Data/EventData.php' => 'the event form edits the organizer\'s wall clock (ADR-0027)',
    // A programme grid places an item in a row of the *event's* day; the cell
    // moves the instant to the event's zone first and prints `H:i`.
    'app-modules/agenda/src/Data/ProgrammeCellData.php' => 'a grid cell is printed on the event\'s own clock (`setTimezone($timezone)`)',
];

it('sends an instant out of a Data class with its offset, not as zone-less digits', function (): void {
    $offenders = [];

    foreach (dataClassCode() as $path => $code) {
        if (array_key_exists($path, WALL_CLOCK_DATA_CLASSES)) {
            continue;
        }

        foreach (zonelessInstantCalls($code) as $call) {
            $offenders[] = $path.': '.$call;
        }
    }

    // Send `toIso8601String()` and let `formatDateTime()` do the zone; a
    // calendar day is `toDateString()`. See `.ai/rules/data.md`.
    expect($offenders)->toBe([]);
});

it('keeps the wall-clock list to the Data classes that still need it', function (): void {
    $sources = dataClassCode();

    foreach (array_keys(WALL_CLOCK_DATA_CLASSES) as $path) {
        expect($sources)->toHaveKey($path)
            ->and(zonelessInstantCalls($sources[$path]))->not->toBe([]);
    }
});

it('knows a zone-less instant when it meets one', function (): void {
    // A guard that cannot fail passes forever: prove the reader above finds
    // each shape the pattern came in, and leaves alone the ones it must.
    expect(zonelessInstantCalls('$at->format(\'Y-m-d H:i\')'))->toHaveCount(1)
        ->and(zonelessInstantCalls('$at->format("d.m.Y H:i:s")'))->toHaveCount(1)
        ->and(zonelessInstantCalls('$at->format(\'g:i A\')'))->toHaveCount(1)
        ->and(zonelessInstantCalls('$at->translatedFormat(\'j. F Y, H:i\')'))->toHaveCount(1)
        ->and(zonelessInstantCalls('$at->toDateTimeString()'))->toHaveCount(1)
        ->and(zonelessInstantCalls('$at->toDateTimeLocalString()'))->toHaveCount(1)
        ->and(zonelessInstantCalls('$at->toTimeString()'))->toHaveCount(1)
        // The same call with a zone or an instant in the pattern is fine.
        ->and(zonelessInstantCalls('$at->format(\'Y-m-d H:i P\')'))->toBe([])
        ->and(zonelessInstantCalls('$at->format(\'Y-m-d\TH:i:sP\')'))->toBe([])
        ->and(zonelessInstantCalls('$at->format(\'c\')'))->toBe([])
        ->and(zonelessInstantCalls('$at->format(\'U\')'))->toBe([])
        // A calendar day has no hour to lose its zone with.
        ->and(zonelessInstantCalls('$at->format(\'Y-m-d\')'))->toBe([])
        ->and(zonelessInstantCalls('$at->format(\'F Y\')'))->toBe([])
        ->and(zonelessInstantCalls('$at->toDateString()'))->toBe([])
        ->and(zonelessInstantCalls('$at->toIso8601String()'))->toBe([])
        // An escaped letter is text, not an hour.
        ->and(zonelessInstantCalls('$at->format(\'Y-m-d \H\o\u\r\s\')'))->toBe([]);
});

it('is looking at the Data classes it thinks it is', function (): void {
    // A guard that silently searches nothing passes forever.
    $sources = dataClassCode();

    expect(count($sources))->toBeGreaterThan(300)
        ->and($sources)->toHaveKey('app-modules/messaging/src/Data/MessageLogRowData.php')
        ->and($sources['app-modules/event/src/Data/EventData.php'])->not->toContain('ADR-0027');
});
