<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Konventix\Identity\Models\User;
use Konventix\Platform\Search\FullText;
use Konventix\Platform\Search\Snippet;

/**
 * The excerpt of a long text (#677, D-SRC-05): plain text around the first hit,
 * no markup, accent-insensitive; and the term shapes full-text queries without
 * ever reaching `to_tsquery` syntax raw.
 */
it('cuts a short passage around the hit and ends it with an ellipsis where it was cut', function (): void {
    $text = str_repeat('Alpha beta gamma delta. ', 20).'The pineapple arrives on Friday. '.str_repeat('Omega sigma tau. ', 20);

    $snippet = Snippet::around($text, 'pineapple');

    expect($snippet)->toContain('The pineapple arrives on Friday.')
        ->and($snippet)->toStartWith('…')->toEndWith('…')
        ->and(mb_strlen($snippet))->toBeLessThan(180)
        ->and(Snippet::around('Short pineapple text', 'pineapple'))->toBe('Short pineapple text');
});

it('drops Markdown and HTML markup and shows the text as text', function (): void {
    $markdown = "# Title\n\nBring **bold** and _soft_ things, a [link](https://example.org/path?a=1) and ![an image](x.png).\n\n```\ncode fence\n```\n\n> quote about zebras\n\n- item <b>one</b> <script>alert(1)</script>";

    $snippet = Snippet::around($markdown, 'zebras', 400);

    expect($snippet)->toBe('Title Bring bold and soft things, a link and an image. code fence quote about zebras item one alert(1)')
        ->and($snippet)->not->toMatch('/[*#`>_]|<|https?:/');
});

it('finds the word without regard to case and accents, and wants every word of the term', function (): void {
    expect(Snippet::around('Der Herr Müller kommt, das Weiß der Wand.', 'muller'))->toContain('Müller')
        ->and(Snippet::around('Der Herr Müller kommt, das Weiß der Wand.', 'WEISS'))->toContain('Weiß')
        ->and(Snippet::around('Der Herr Müller kommt.', 'muller kommt'))->toContain('Müller kommt')
        ->and(Snippet::around('Der Herr Müller kommt.', 'muller geht'))->toBeNull()
        ->and(Snippet::around('Nothing here', 'pineapple'))->toBeNull()
        ->and(Snippet::around(null, 'pineapple'))->toBeNull()
        ->and(Snippet::around('   ', 'pineapple'))->toBeNull()
        ->and(Snippet::around('Der Herr Müller kommt.', '"%_&|!'))->toBeNull();
});

it('leaves support text as written, only flattened', function (): void {
    $message = "Please **help**\n\n\twith <b>this</b> [x](y)\u{0007}!";

    expect(Snippet::around($message, 'help', markdown: false))->toBe('Please **help** with <b>this</b> [x](y) !');
});

it('reads only words as full text and never lets syntax reach to_tsquery', function (): void {
    foreach (['pineapple', 'two words', '"exact phrase"', 'a -b', 'Müller', '', '   '] as $term) {
        expect(FullText::isWordsOnly($term))->toBe(trim($term) !== '', "term {$term}");
    }

    foreach (['100%', 'a_b', 'foo & bar', 'x | y', '(x', 'a:b', '<->', 'ext-1', "o'brien", '@name', '\\', '!'] as $term) {
        expect(FullText::isWordsOnly($term))->toBeFalse("term {$term}");
    }
});

it('builds a tsquery that every word-only term survives, a half-typed last word as a prefix', function (): void {
    $builder = User::query();
    $terms = ['pineapple', 'pine', 'two words', '"exact phrase"', 'a -b', 'foo or bar', 'ß', '½ x', '"open quote', 'x -', 'or', '-'];

    foreach ($terms as $term) {
        [$sql, $bindings] = FullText::matches($builder, ['body'], $term);

        if ($sql === null) {
            continue;
        }

        // The statement runs against a table-less select: it must parse and never raise.
        DB::select('select '.str_replace('"body"', "''::text", $sql), $bindings);
    }

    [$sql, $bindings] = FullText::matches($builder, ['body'], 'zebra stripes pin');
    expect($bindings)->toBe(['zebra stripes ', 'pin'])
        ->and($sql)->toContain(':*');
});

it('prefers a word that starts with the term over an earlier hit inside a word, and counts characters, not bytes', function (): void {
    $text = str_repeat('Ünïcödé ', 30).'banana bar anabel';

    expect(Snippet::around($text, 'ana', 10))->toContain('anabel')
        ->and(Snippet::around('Rhabarber und Barbara', 'bar', 400))->toBe('Rhabarber und Barbara')
        ->and(Snippet::around(str_repeat('Ünï ', 80).'x banana', 'nan', 5))->toContain('banana');
});

it('scans a long text with the term only inside words in linear time', function (): void {
    // "ana" is never at the start of a word here: the old scan stepped from hit
    // to hit and re-counted the text each time (0.45 s per row at this size).
    $text = str_repeat('banana ', 2900);

    $started = microtime(true);
    $snippet = Snippet::around($text, 'ana');
    $took = microtime(true) - $started;

    expect($snippet)->toContain('banana')->and($took)->toBeLessThan(0.15);
});
