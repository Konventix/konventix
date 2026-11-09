<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Konventix\Messaging\Data\AnnouncementData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Exceptions\UnsafeTemplateException;
use Konventix\Messaging\Models\TemplateOverride;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateInterpreter;
use Konventix\Messaging\Templates\TemplateOverrideGuard;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Templates\TemplateRenderer;
use Konventix\Platform\Locales\Locales;
use Konventix\Platform\Models\Brand;

/**
 * #745: the interpreter must give the same mail as today's guarded Blade.
 * Three proofs: every shipped default (the editor seeds overrides with them)
 * and every override the seeds and test fixtures create, rendered both ways
 * against the sample payload; the invariant test's generated templates,
 * rendered both ways against several payloads; and the refusals, compared
 * template by template.
 *
 * Known differences, all on templates nobody writes on purpose: a string
 * literal holding an `@` directive or a paren inside `{{ $a ?? '…' }}` (Blade
 * mangles it into PHP, the interpreter prints it), a directive followed by an
 * unbalanced paren (Blade prints the directive as text, the interpreter
 * refuses it, and a stored override then falls back to the default), and the error text of a failing render. `@verbatim` glued to a word is refused (Blade prints its contents). Failing is the same:
 * both throw.
 */
function equalityBlade(string $template, array $data): string|Throwable
{
    try {
        return Blade::render($template, $data);
    } catch (Throwable $e) {
        return $e;
    }
}

function equalityInterpreter(string $template, array $data): string|Throwable
{
    try {
        return app(TemplateInterpreter::class)->render($template, $data);
    } catch (Throwable $e) {
        return $e;
    }
}

/** @return list<string> */
function equalityFixtureTemplates(): array
{
    $found = [
        '<p>Danke, {{ $recipientName }}.</p>',
        '<p>Danke nochmal, {{ $recipientName }}.</p>',
        '<p>{{ $title }}</p>',
        '<p>Hallo {{ $recipientName }}, mit freundlichen Grüßen {{ $sellerName }}.</p>',
        'Neuigkeiten: {{ $title }}',
        '<p>Es gibt Neues von uns: <strong>{{ $title }}</strong></p>',
        "@if (\$recipientName)\nA\n@else\nB\n@endif",
        "@foreach (\$lines as \$line)\n{{ \$line['label'] }}\n@endforeach",
        "@unless (\$x)\nHidden unless truthy\n@endunless",
        "@if (\$daysLeft < 0)\nOverdue\n@else\nOn time\n@endif",
        "Mit freundlichen Gruessen\nDas Team\nsupport@konventix.de\n{{ \$name }}",
    ];

    // The demo and showcase seeds' override bodies, read from the source so a
    // changed seed is covered without touching this test.
    foreach (['database/seeders/Demo/Showcase/Operations/OperationsMessaging.php', 'database/seeders/Demo/DemoMessagingSeeder.php'] as $file) {
        $source = (string) file_get_contents(base_path($file));

        if (preg_match_all("/<<<'BLADE'\n(.*?)\n\s*BLADE/s", $source, $heredocs) > 0) {
            foreach ($heredocs[1] as $body) {
                $found[] = preg_replace('/^ {20}/m', '', $body);
            }
        }

        if (preg_match_all("/'(?:subject|body)' => '([^']*\{\{[^']*)'/", $source, $inline) > 0) {
            array_push($found, ...$inline[1]);
        }
    }

    return $found;
}

it('renders every registered default and every fixture and seed override byte-identically', function (): void {
    $templates = [];

    foreach (app(TemplateRegistry::class)->all() as $template) {
        foreach (['subjects', 'bodies'] as $kind) {
            foreach ($template->{$kind} as $locale => $text) {
                $templates[] = [$text, $template->sample, $locale];
            }
        }
    }

    // Overrides are rendered against a payload that carries the fields the seeds use.
    $payload = [
        'holderName' => 'Ada & Co', 'eventName' => 'SX31', 'registrationTypeName' => 'Visitor <b>', 'cartUrl' => 'https://x.test/?a=1&b=2',
        'cartHoldExpiresAt' => '18:00', 'registrationUrl' => 'https://x.test/r', 'reference' => 'S-1', 'categories' => 'Seat', 'accessNoteDe' => 'ok',
        'requestUrl' => 'https://x.test/q', 'title' => 'News', 'paragraphs' => [['a', 'b'], ['c']], 'url' => 'https://x.test/p',
        'recipientName' => 'Ada', 'sellerName' => 'Seller', 'lines' => [['label' => 'One'], ['label' => 'Two']], 'x' => '', 'daysLeft' => -2, 'name' => 'N',
    ];

    foreach (equalityFixtureTemplates() as $text) {
        $templates[] = [$text, $payload, 'de'];
    }

    expect(count($templates))->toBeGreaterThan(40);

    foreach ($templates as [$text, $data, $locale]) {
        $blade = app(Locales::class)->within($locale, fn () => equalityBlade($text, $data));
        $interpreted = app(Locales::class)->within($locale, fn () => equalityInterpreter($text, $data));

        // A fixture that fails on Blade (a field its payload lacks) must fail here too.
        if ($blade instanceof Throwable) {
            expect($interpreted)->toBeInstanceOf(Throwable::class, "Blade failed but the interpreter rendered: {$text}");

            continue;
        }

        expect($interpreted)->toBe($blade, "Different output for: {$text}");
    }
});

it('accepts and refuses exactly what the guard does, and renders what it accepts the same way', function (): void {
    $guard = app(TemplateOverrideGuard::class);
    $interpreter = app(TemplateInterpreter::class);
    $pieces = guardInvariantPieces();
    $payloads = [
        ['a' => ['x', 'y'], 'b' => 'B&<"\'', 'c' => ['k' => 'v']],
        ['a' => null, 'b' => '', 'c' => 0],
        ['a' => 'str', 'b' => 5, 'c' => ['b' => ['b' => 'deep']]],
        ['a' => ['b' => 'ab'], 'b' => ['p', 'q'], 'c' => 'x'],
    ];

    $templates = [];
    $templates = array_merge($templates, $pieces);

    foreach ($pieces as $piece) {
        foreach ($pieces as $second) {
            $templates[] = $piece.$second;
        }
    }

    mt_srand(745);
    $count = count($pieces) - 1;

    for ($i = 0; $i < 20000; $i++) {
        $templates[] = $pieces[mt_rand(0, $count)].$pieces[mt_rand(0, $count)].$pieces[mt_rand(0, $count)].$pieces[mt_rand(0, $count)];
    }

    // Structured templates the random pieces seldom reach.
    foreach (["@if(\$a)\nx\n@else\ny\n@endif\n", "@foreach(\$a as \$b)\n{{ \$b }}\n@endforeach", '@unless($a)u@elseif($b)v@endunless', '@if(!$a === false)p@endif', "@@if(\$a)\n@{{ \$a }}\n", "{{ \$a }}\r\n{{ \$b ?? 'z' }}\n", "@isset(\$c)\n[{{ \$c['k'] }}]@endisset", '@empty($a)E@endempty', '{{ __($b) }}'] as $t) {
        $templates[] = $t;
    }

    $disagree = [];
    $differ = [];
    $rendered = 0;

    foreach ($templates as $template) {
        try {
            $guard->assertSafe($template);
            $guardAccepts = true;
        } catch (UnsafeTemplateException) {
            $guardAccepts = false;
        }

        try {
            $interpreter->parse($template);
            $interpreterAccepts = true;
        } catch (UnsafeTemplateException) {
            $interpreterAccepts = false;
        }

        // A template with an unclosed or stray block passes the guard, which
        // only reads fragments; Blade then fails to compile it, so the save's
        // compile check refuses it just as the interpreter's parse does.
        if ($guardAccepts && ! $interpreterAccepts) {
            $blade = equalityBlade($template, ['a' => 1, 'b' => 1, 'c' => []]);

            // The other known difference: a directive followed by an unbalanced
            // paren is printed as text by Blade; the interpreter refuses it, and
            // the stored override falls back to the default template.
            if ($blade instanceof Throwable || str_contains($template, '@verbatim') || preg_match('/@(?:if|elseif|unless|isset|empty|foreach|else|end\w+)\b/', $blade) === 1) {
                continue;
            }
        }

        if ($guardAccepts !== $interpreterAccepts) {
            $disagree[json_encode($template, JSON_INVALID_UTF8_SUBSTITUTE)] = $guardAccepts ? 'only the guard accepts' : 'only the interpreter accepts';

            continue;
        }

        if (! $guardAccepts) {
            continue;
        }

        foreach ($payloads as $data) {
            $blade = equalityBlade($template, $data);
            $interpreted = equalityInterpreter($template, $data);
            $rendered++;

            if ($blade instanceof Throwable || $interpreted instanceof Throwable) {
                if (! ($blade instanceof Throwable && $interpreted instanceof Throwable)) {
                    $differ[json_encode($template, JSON_INVALID_UTF8_SUBSTITUTE)] = $blade instanceof Throwable ? 'only Blade fails: '.$blade->getMessage() : 'only the interpreter fails: '.$interpreted->getMessage();
                }

                continue;
            }

            if ($blade !== $interpreted) {
                $differ[json_encode($template, JSON_INVALID_UTF8_SUBSTITUTE)] = [$blade, $interpreted];
            }
        }
    }

    expect($rendered)->toBeGreaterThan(100)
        ->and(array_slice($disagree, 0, 15, true))->toBe([])
        ->and(array_slice($differ, 0, 15, true))->toBe([]);
})->skip(fn () => ! function_exists('guardInvariantPieces'), 'needs the invariant test file');

it('ships with the Blade engine, so nothing changes until the operator switches it', function (): void {
    expect(config('messaging.templates.engine'))->toBe('blade')
        ->and(TemplateInterpreter::enabled())->toBeFalse();
});

/**
 * The renderer end to end, once per engine: the same stored override gives
 * the same subject and body, an unsafe stored one still falls back to the
 * default, and an unsafe draft is refused by the guard in both.
 */
it('renders a stored override the same under both engines and falls back on an unsafe one', function (string $engine): void {
    config(['messaging.templates.engine' => $engine]);
    Log::spy();
    $brand = Brand::factory()->create();
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'tpl745.'.$engine,
        subjects: ['en' => 'Default subject'],
        bodies: ['en' => '<p>Default body</p>'],
        defaultLocale: 'en',
    ));

    $store = function (string $locale, string $subject, string $body) use ($brand, $engine): void {
        (new TemplateOverride)->forceFill([
            'brand_id' => $brand->getKey(), 'template_key' => 'tpl745.'.$engine, 'locale' => $locale, 'subject' => $subject, 'body' => $body,
        ])->save();
    };
    $send = fn () => app(TemplateRenderer::class)->render(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brand->getKey(),
        recipientId: null,
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        templateKey: 'tpl745.'.$engine,
        payload: new AnnouncementData(title: 'A & B'),
        channel: Channel::Mail->value,
    ));

    $store('en', 'News: {{ $title }}', "@if (\$title)\n<p>{{ \$title }}</p>\n@endif\n");

    expect($send()->subject)->toBe('News: A &amp; B')
        ->and($send()->body)->toBe("<p>A &amp; B</p>\n");

    TemplateOverride::withoutBrandScope()->where('brand_id', $brand->getKey())->update(['body' => '<x-probe-marker :value="1" />']);

    expect($send()->body)->toBe('<p>Default body</p>');
    Log::shouldHaveReceived('error')->once();

    expect(fn () => app(TemplateOverrideGuard::class)->assertSafe("{{ exec('id') }}"))->toThrow(UnsafeTemplateException::class);
})->with(['blade', 'interpreter']);

it('lists the stored overrides whose rendering differs between the engines, and writes nothing', function (): void {
    $brand = Brand::factory()->create();
    $make = fn (string $body) => (new TemplateOverride)->forceFill([
        'brand_id' => $brand->getKey(), 'template_key' => 'commerce.invoice-issued', 'locale' => 'de', 'subject' => 'Re {{ $recipientName }}', 'body' => $body,
    ])->save();
    $make('<p>{{ $recipientName }}</p>');

    $this->artisan('messaging:compare-template-engines')->expectsOutputToContain('2 override text(s) checked, 0 differ.')->assertSuccessful();

    // A directive followed by an unbalanced paren: Blade prints it as text, the interpreter refuses it.
    TemplateOverride::withoutBrandScope()->where('brand_id', $brand->getKey())->update(['body' => '@endif(@if ($recipientName)(']);

    $this->artisan('messaging:compare-template-engines')->assertFailed();
    expect(TemplateOverride::withoutBrandScope()->count())->toBe(1);
});
