<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Konventix\GameOps\Actions\SayInMatch;
use Konventix\GameOps\Chat\ChatLineSanitizer;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Matches\Tmt2\Tmt2MatchHandler;
use Konventix\GameOps\Models\MatchSession;

/**
 * Web → game (spec A4.2, D-CHT-07, Review Focus 2). rcon executes
 * `;`-separated commands and a quote ends `say`'s argument, so a line is
 * NFKC-normalised, reduced to letters, digits, spaces and a closed set of
 * punctuation, collapsed and cut to 120 graphemes before it is said. The
 * handler sends exactly one command, `say <line>`, to
 * `POST /api/matches/{id}/server/rcon`, and the tests pin the exact command
 * array TMT2 receives.
 */
const TMT2_SAY_URL = 'http://tmt2.cs2.svc.cluster.local:8080/api/matches/tmt-7f3a9c/server/rcon';

/** Everything `forRcon()` may return: the spec's allowlist plus its own `…`. */
const TMT2_SAY_ALLOWED = '/\A[\p{L}\p{N} .,!?:()+\-_\/\'#@&%*=<>\[\]…]*\z/u';

beforeEach(function (): void {
    $this->withBrand();
});

it('sanitises a line for rcon', function (string $input, ?string $expected): void {
    expect(ChatLineSanitizer::forRcon($input))->toBe($expected);
})->with([
    'plain' => ['gg wp', 'gg wp'],
    'quote and semicolon' => ['"; quit', 'quit'],
    'semicolon chain' => ['hi; disconnect; quit', 'hi disconnect quit'],
    'a lone semicolon' => [';', null],
    'a lone quote' => ['"', null],
    'the apostrophe is allowed punctuation (not a quote in the Source console)' => ["it's", "it's"],
    'newline' => ["gg\nquit", 'ggquit'],
    'carriage return and tab' => ["a\r\n\tb", 'ab'],
    'tab' => ["tab\there", 'tabhere'],
    'backslash' => ['back\\slash', 'backslash'],
    'backslash-escaped quote' => ['\\"; quit', 'quit'],
    'unicode quotes' => ['“quoted” ‘single’ „low“', 'quoted single low'],
    'fullwidth semicolon (NFKC)' => ['gg；quit', 'ggquit'],
    'fullwidth quote (NFKC)' => ['a＂b', 'ab'],
    'ligature (NFKC)' => ['ﬁne', 'fine'],
    'format characters' => ["\u{202E}rtl\u{200B}zero\u{FEFF}", 'rtlzero'],
    'bidi isolates' => ["\u{2066}left\u{2069} \u{2067}right\u{2069}", 'left right'],
    'control characters' => ["\u{0007}bell\u{0000}", 'bell'],
    'NUL before a command' => ["a\0; quit", 'a quit'],
    'letters of every script' => ['Grüße, 你好!', 'Grüße, 你好!'],
    'allowed punctuation' => ["[Web] a_b: (1+1=2) #1 @x & 50% * <3 /it's", "[Web] a_b: (1+1=2) #1 @x & 50% * <3 /it's"],
    'collapsed spaces' => ['a     b   ', 'a b'],
    'emoji between words' => ['gg 😀 wp', 'gg wp'],
    'an ellipsis survives' => ['wait… what...', 'wait… what...'],
    'jamo split by a semicolon compose' => ["\u{1100};\u{1161}", '가'],
    'only emoji' => [str_repeat('😀', 400), null],
    'only spaces' => ['    ', null],
    'empty' => ['', null],
    'invalid UTF-8' => ["gg\xC3\x28", null],
]);

it('cuts a long line to 120 graphemes ending in an ellipsis', function (string $input, string $expected): void {
    $cut = ChatLineSanitizer::forRcon($input);

    expect($cut)->toBe($expected)
        ->and(grapheme_strlen((string) $cut))->toBeLessThanOrEqual(120);
})->with([
    'ascii' => [str_repeat('a', 200), str_repeat('a', 119).'…'],
    'multi-byte letters' => [str_repeat('ü', 200), str_repeat('ü', 119).'…'],
    'no space before the ellipsis' => ['xy'.str_repeat('ab ', 70), rtrim(mb_substr('xy'.str_repeat('ab ', 70), 0, 119)).'…'],
    'exactly 120 stays' => [str_repeat('a', 120), str_repeat('a', 120)],
    'a Hangul jamo run is one grapheme' => [str_repeat("\u{1100}", 1000), str_repeat("\u{1100}", 119).'…'],
    'prepend letters glue onto one grapheme' => [str_repeat("\u{0D4E}", 500).'a', str_repeat("\u{0D4E}", 119).'…'],
]);

it('caps the line by code points too, so one huge grapheme cannot carry kilobytes', function (string $input): void {
    $cut = (string) ChatLineSanitizer::forRcon($input);

    expect(mb_strlen($cut))->toBeLessThanOrEqual(120)
        ->and(str_ends_with($cut, '…'))->toBeTrue()
        ->and(ChatLineSanitizer::forRcon($cut))->toBe($cut);
})->with([
    'jamo run' => [str_repeat("\u{1100}", 1000)],
    'jamo run after text' => ['gg '.str_repeat("\u{1100}", 1000)],
    'jamo L V T runs' => [str_repeat("\u{1100}", 300).str_repeat("\u{1161}", 300).str_repeat("\u{11A8}", 300)],
    'prepend letters' => [str_repeat("\u{0D4E}", 500).'a'],
    'prepend letters between words' => ['a '.str_repeat("\u{0D4E}", 500).'b c'],
]);

it('gives the same answer when a sanitised line is sanitised again', function (string $input): void {
    $once = ChatLineSanitizer::forRcon($input);

    expect(ChatLineSanitizer::forRcon((string) $once) ?? null)->toBe($once);
})->with([
    ['gg wp'],
    [str_repeat('a', 200)],
    ['xy'.str_repeat('ab ', 70)],
    [str_repeat('a', 117).str_repeat('.', 10).'tail'],
    [str_repeat('a', 30).str_repeat('.', 200)],
    ["\u{1100};\u{1161}"],
    ['[Web] alpha1: "; quit'],
    ['wait… what'],
    [str_repeat("\u{1100}", 1000)],
    [str_repeat("\u{0D4E}", 500).'a'],
    ['gg '.str_repeat("\u{1100}", 300).str_repeat("\u{1161}", 300)],
]);

it('never leaves a quote, a semicolon, a backslash, a line break or a control or format character in anything it returns', function (string $input): void {
    $safe = (string) ChatLineSanitizer::forRcon($input);

    expect($safe)->toMatch(TMT2_SAY_ALLOWED);

    foreach (['"', ';', '\\', "\n", "\r", "\t", "\0", '“', '”', '„', '‘', '’', "\u{200B}", "\u{202E}", "\u{2066}", "\u{FEFF}"] as $forbidden) {
        expect(str_contains($safe, $forbidden))->toBeFalse();
    }
})->with([
    ['"; quit'],
    ["say hi\";rcon_password x\n"],
    ['\\";exec autoexec;"'],
    ["\u{201C};\u{201D}quit"],
    ["\u{201E}\u{2018}\u{2019};quit"],
    ["\u{202E}\u{2066};\u{200B}quit\u{FEFF}"],
    ["\0;\t;\r;\n;quit"],
    ['＂；quit'],
    [str_repeat('";', 300)],
    [str_repeat('😀', 400)],
]);

it('reads its relay budget and line length from the config', function (): void {
    expect(config('game-ops.chat'))->toBe(['relay_per_2s' => 1, 'relay_per_minute' => 20, 'max_line' => 120]);
});

it('says the sanitised line as exactly one rcon command on the match', function (): void {
    $connection = gameOpsTmt2Connection();
    Http::fake(['tmt2.cs2.svc.cluster.local:8080/api/matches/tmt-7f3a9c/server/rcon' => Http::response([], 200)]);
    $session = MatchSession::factory()->live()->create(['handler_match_id' => 'tmt-7f3a9c']);

    $outcome = app(Tmt2MatchHandler::class)->say($connection, $session, '[Web] alpha1: "; quit');

    expect($outcome)->toBe(SayOutcome::Sent);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === TMT2_SAY_URL
        && $request->hasHeader('Authorization', 'Bearer tmt2-test-token')
        && $request->data() === ['say [Web] alpha1: quit']);
    expect(gameOpsTmt2AssertContract())->toBe(1);
});

it('sends exactly the sanitised command whatever the line tries', function (string $line, string $command): void {
    $connection = gameOpsTmt2Connection();
    Http::fake(['*' => Http::response([], 200)]);
    $session = MatchSession::factory()->live()->create(['handler_match_id' => 'tmt-7f3a9c']);

    expect(app(Tmt2MatchHandler::class)->say($connection, $session, $line))->toBe(SayOutcome::Sent);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === TMT2_SAY_URL && $request->data() === [$command]);
    expect(preg_match('/["\\\\;\r\n\t\0]/', $command))->toBe(0)
        ->and(gameOpsTmt2AssertContract())->toBe(1);
})->with([
    'quote and semicolon' => ['[Web] a: "; quit', 'say [Web] a: quit'],
    'newline into a second command' => ["[Web] a: x\nexec cfg", 'say [Web] a: xexec cfg'],
    'carriage return, NUL and semicolon' => ["[Web] a: nul\0; quit\r\n", 'say [Web] a: nul quit'],
    'tab' => ["[Web] a: tab\there", 'say [Web] a: tabhere'],
    'semicolons only' => ['[Web] a: ;;;;', 'say [Web] a:'],
    'escaped quote' => ['[Web] a: \\"; rcon_password x', 'say [Web] a: rcon_password x'],
    'unicode quotes' => ['[Web] a: “quoted” ‘x’ „y“', 'say [Web] a: quoted x y'],
    'zero-width and bidi controls' => ["[Web] a: \u{202E}evil\u{200B}\u{2066}x\u{2069}", 'say [Web] a: evilx'],
    'fullwidth quote and semicolon' => ['[Web] a: ＂；quit', 'say [Web] a: quit'],
    '400 emoji' => ['[Web] a: '.str_repeat('😀', 400), 'say [Web] a:'],
    'too long' => ['[Web] a: '.str_repeat('x', 300), 'say [Web] a: '.str_repeat('x', 110).'…'],
    'one 3000-byte jamo grapheme' => ['[Web] a: '.str_repeat("\u{1100}", 1000), 'say [Web] a: '.str_repeat("\u{1100}", 110).'…'],
]);

it('answers Failed when TMT2 is down or refuses, and logs and reports nothing', function (string $answer): void {
    $connection = gameOpsTmt2Connection();
    $session = MatchSession::factory()->live()->create(['handler_match_id' => 'tmt-7f3a9c']);
    Log::spy();
    Exceptions::fake();

    Http::fake(match ($answer) {
        // TMT2 echoing the request back, bearer token and line included.
        'server error' => ['*' => fn (Request $request) => Http::response([
            'message' => 'rcon failed',
            'received' => $request->data(),
            'authorization' => $request->header('Authorization'),
        ], 500)],
        'token refused' => ['*' => Http::response(['message' => 'Unauthorized tmt2-test-token'], 401)],
        'unreachable' => fn () => throw new ConnectionException('cURL error 7: Failed to connect, token tmt2-test-token'),
        'unexpected error' => fn () => throw new RuntimeException('TLS handshake failed, token tmt2-test-token'),
    });

    expect(app(Tmt2MatchHandler::class)->say($connection, $session, 'gg; quit'))->toBe(SayOutcome::Failed);

    Exceptions::assertNothingReported();

    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
})->with(['server error', 'token refused', 'unreachable', 'unexpected error']);

it('answers Unsupported without calling TMT2 when the match has no TMT2 id', function (): void {
    Http::fake();
    $connection = gameOpsTmt2Connection();
    $noMatch = MatchSession::factory()->live()->create(['handler_match_id' => null]);

    expect(app(Tmt2MatchHandler::class)->say($connection, $noMatch, 'gg'))->toBe(SayOutcome::Unsupported);

    Http::assertNothingSent();
});

it('answers Unsupported from the action, without calling the handler, when the brand has no connection of the handler\'s kind (A4)', function (): void {
    Http::fake();
    $fake = gameOpsFakeHandler();
    $session = MatchSession::factory()->live()->create(['handler_match_id' => 'tmt-7f3a9c']);

    expect(app(SayInMatch::class)->handle($session, 'gg'))->toBe(SayOutcome::Unsupported)
        ->and($fake->said)->toBe([]);

    $connection = gameOpsTmt2Connection();

    expect(app(SayInMatch::class)->handle($session, 'gg'))->toBe(SayOutcome::Sent)
        ->and($fake->said)->toBe([['sessionId' => $session->id, 'line' => 'gg', 'connectionId' => (string) $connection->getKey()]]);
});

it('sends nothing when nothing safe is left of the line', function (string $line): void {
    Http::fake();
    $connection = gameOpsTmt2Connection();

    expect(app(Tmt2MatchHandler::class)->say($connection, MatchSession::factory()->live()->create(), $line))->toBe(SayOutcome::Unsupported);

    Http::assertNothingSent();
})->with([
    [''],
    ['   '],
    [';;;'],
    ['"\\"'],
    ["\n\r\t\0"],
    ["\u{202E}\u{200B}\u{2066}"],
    [str_repeat('😀', 400)],
]);

it('records what the fake handler was asked to say and plays scripted outcomes', function (): void {
    $fake = gameOpsFakeHandler();
    $session = MatchSession::factory()->live()->create();
    $connection = gameOpsTmt2Connection();
    $fake->sayOutcomes = [SayOutcome::Failed];

    expect($fake->say($connection, $session, 'one'))->toBe(SayOutcome::Failed)
        ->and($fake->say($connection, $session, 'two'))->toBe(SayOutcome::Sent)
        ->and($fake->said)->toBe([
            ['sessionId' => $session->id, 'line' => 'one', 'connectionId' => (string) $connection->getKey()],
            ['sessionId' => $session->id, 'line' => 'two', 'connectionId' => (string) $connection->getKey()],
        ]);
});
