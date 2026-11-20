<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Messaging\Sending\SendMessage;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Theme;
use Konventix\Platform\Theming\ContrastRatio;
use Spatie\LaravelData\Data;

/**
 * ADR-0048 point 4: every mail wears the branded layout Messaging owns, its
 * identity resolved per send from the envelope's own brand — never a
 * singleton holding one. Covers task-1-brief.md's "Tests first" list.
 */
final class BrandedLayoutTestPayload extends Data
{
    public function __construct(public readonly string $name) {}
}

function brandedLayoutTemplate(string $key = 'branded-layout.test'): void
{
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: $key,
        subjects: ['en' => 'Hello {{ $name }}'],
        bodies: ['en' => '<p>Welcome, {{ $name }}.</p><p>Second line.</p>'],
        defaultLocale: 'en',
    ));
}

function brandedLayoutRequest(string $templateKey = 'branded-layout.test', ?string $topicKey = null): SendMessageRequest
{
    return new SendMessageRequest(
        recipientId: null,
        templateKey: $templateKey,
        payload: new BrandedLayoutTestPayload('Ada'),
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        topicKey: $topicKey,
    );
}

it('renders the brand\'s logo, the accent colour, the seller line and the imprint link', function (): void {
    $brand = $this->withBrand();

    $logo = MediaItem::factory()->make(['alt_text' => 'Musterverein mark']);
    $logo->brand_id = $brand->getKey();
    $logo->save();
    $brand->forceFill(['logo_media_id' => $logo->getKey()])->save();

    FooterLink::factory()->create([
        'operator_id' => $brand->operator_id,
        'label' => 'Impressum',
        'url' => '/impressum',
    ]);

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($brand): bool {
        $html = $mail->render();

        expect($html)->toContain('<img')
            ->toContain('alt="Musterverein mark"')
            // The theme's `hsl(0 0% 9%)`, as the plain hex a mail client reads (#629).
            ->toContain('background-color:#171717')
            ->toContain(e($brand->operator->legal_name))
            ->toContain('/impressum')
            ->toContain('>Imprint<');

        return true;
    });
});

it('renders the brand name and the theme catalogue\'s default colours when the brand has no logo', function (): void {
    $brand = $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($brand): bool {
        $html = $mail->render();

        // e(), not the raw value: the layout prints the name through Blade's
        // escaping echo, and BrandFactory takes it from fake()->company(),
        // which produces apostrophes often enough to matter — "Anderson,
        // Deckow and O'Kon" is what turned this into a flake that failed on
        // main and passed on develop for the very same commit.
        expect($html)->not->toContain('<img')
            ->toContain(e($brand->name))
            ->toContain('background-color:#171717')
            ->toContain('color:#fafafa');

        return true;
    });
});

it('renders a preferences link only for a template sent with a topic', function (): void {
    $this->withBrand();

    app(TopicRegistry::class)->register(new Topic(
        key: 'branded-layout.topic',
        label: 'Branded layout test topic',
        defaultChannels: [Channel::Mail],
    ));
    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest(topicKey: 'branded-layout.topic'));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        expect($mail->render())->toContain(route('notification-preferences.edit', absolute: true));

        return true;
    });
});

it('renders no preferences link for a template sent without a topic', function (): void {
    $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        expect($mail->render())->not->toContain(route('notification-preferences.edit', absolute: true));

        return true;
    });
});

it('renders the body inside the layout and carries the subject in a markup-free text part', function (): void {
    $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $mail->assertSeeInHtml('Welcome, Ada.')
            ->assertSeeInText('Hello Ada')
            ->assertSeeInText('Welcome, Ada.')
            ->assertDontSeeInText('<p>');

        return true;
    });
});

it('turns list items into their own lines in the markup-free text part', function (): void {
    $this->withBrand();

    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'branded-layout.list-test',
        subjects: ['en' => 'Hello {{ $name }}'],
        bodies: ['en' => '<ul><li>A</li><li>B</li></ul>'],
        defaultLocale: 'en',
    ));
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest('branded-layout.list-test'));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $mail->assertSeeInText("A\nB");

        return true;
    });
});

it('dispatches the queued send only after the surrounding transaction commits', function (): void {
    $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    try {
        DB::transaction(function (): void {
            app(SendMessage::class)->handle(brandedLayoutRequest());

            throw new RuntimeException('rolling back on purpose');
        });
    } catch (RuntimeException) {
        // Expected: the transaction never commits.
    }

    Mail::assertNothingSent();
});

// The hero row (#292): one full-width picture between the header and the
// body when the sender names one, and no trace of it otherwise — the text
// part in particular never mentions it.
it('renders a hero image row only when the request names one', function (): void {
    $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: null,
        templateKey: 'branded-layout.test',
        payload: new BrandedLayoutTestPayload('Ada'),
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        heroImageUrl: 'https://s3.example.test/media/banner.jpg',
        heroImageAlt: 'SXLan 2027',
    ));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $html = $mail->render();

        expect($html)->toContain('src="https://s3.example.test/media/banner.jpg"')
            ->toContain('alt="SXLan 2027"')
            // The hero sits above the body, after the header. The hidden
            // preheader repeats the body's first line before either, so
            // the *last* occurrence is the body itself.
            ->and(strpos($html, 'banner.jpg'))->toBeLessThan(strrpos($html, 'Welcome, Ada.'));

        return true;
    });

    Mail::fake();
    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        expect($mail->render())->not->toContain('banner.jpg');

        return true;
    });
});

it('wears the accent of the brand default theme, a catalogue theme included (D-THM-10)', function (): void {
    $brand = $this->withBrand();
    $catalogue = Theme::factory()
        ->withDocument(ThemeDocumentData::ofParts(['accent' => 'hsl(280 60% 40%)', 'on-accent' => '#ffffff'], [], null, null))
        ->create();
    $brand->forceFill([
        'default_theme_id' => $catalogue->getKey(),
        'theme_tokens' => ['accent' => 'hsl(10 80% 40%)', 'on-accent' => '#ffffff'],
    ])->save();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        // Derivation: the default is the catalogue theme; the brand's own
        // pre-v3 accent is not what a mail wears any more. hsl(280 60% 40%)
        // is #7a29a3; hsl(10 80% 40%) would be #b83014.
        expect($mail->render())->toContain('background-color:#7a29a3')->not->toContain('#b83014');

        return true;
    });
});

// Strict clients (#629): Proton Mail, Outlook's Word engine and several
// webmail sanitizers drop what they cannot parse, and the theme's tokens are
// CSS Color 4 strings (`hsl(0 0% 9%)`). A dropped background turned the
// header white, under white text and the white logo variant.
it('wears plain hex in the header, whatever shape the theme stored its accent in', function (string $accent, string $onAccent, string $expectedAccent, string $expectedText): void {
    $brand = $this->withBrand();
    $theme = Theme::factory()
        ->withDocument(ThemeDocumentData::ofParts(['accent' => $accent, 'on-accent' => $onAccent], [], null, null))
        ->create();
    $brand->forceFill(['default_theme_id' => $theme->getKey()])->save();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use ($expectedAccent, $expectedText): bool {
        $html = $mail->render();

        expect($html)->not->toContain('hsl(')
            ->not->toContain('hsla(')
            ->not->toContain('rgb(')
            ->toContain('background-color:'.$expectedAccent.'; color:'.$expectedText.';');

        return true;
    });
})->with([
    'hsl with spaces' => ['hsl(280 60% 40%)', 'hsl(0 0% 98%)', '#7a29a3', '#fafafa'],
    'hsl with commas' => ['hsl(210, 50%, 40%)', 'hsl(0, 0%, 100%)', '#336699', '#ffffff'],
    'rgb' => ['rgb(17 24 39)', 'rgb(250, 250, 250)', '#111827', '#fafafa'],
    'a value no client reads falls back to the catalogue pair' => ['oklch(0.2 0.1 200)', 'hsl(0 0% 98%)', '#171717', '#fafafa'],
]);

it('repeats every background colour as a bgcolor attribute for engines that ignore the style', function (): void {
    $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());
    app(SendMessage::class)->handle(new SendMessageRequest(
        recipientId: null,
        templateKey: 'branded-layout.test',
        payload: new BrandedLayoutTestPayload('Ada'),
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        heroImageUrl: 'https://s3.example.test/media/banner.jpg',
        heroImageAlt: 'SXLan 2027',
    ));

    $coloured = [];

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail) use (&$coloured): bool {
        $html = $mail->render();
        $count = 0;

        // The body, the wrapper table, and the header, (hero,) body and
        // footer cells — each with a background-color of its own.
        preg_match_all('/<(?:body|table|td)\b[^>]*>/i', $html, $tags);

        foreach ($tags[0] as $tag) {
            if (preg_match('/background-color:\s*(#[0-9a-f]{6})/i', $tag, $style) !== 1) {
                continue;
            }

            $count++;
            expect($tag)->toContain('bgcolor="'.$style[1].'"');
        }

        $coloured[] = $count;

        return true;
    });

    expect($coloured)->toBe([5, 6]);
});

it('declares itself light-only and ships no style block', function (): void {
    $this->withBrand();

    brandedLayoutTemplate();
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest());

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        expect($mail->render())
            ->toContain('<meta name="color-scheme" content="light">')
            ->toContain('<meta name="supported-color-schemes" content="light">')
            ->not->toContain('<style');

        return true;
    });
});

it('gives the links of the body copy a colour of their own and leaves a styled link alone', function (): void {
    $this->withBrand();

    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'branded-layout.links',
        subjects: ['en' => 'Hello {{ $name }}'],
        bodies: ['en' => '<p><a href="https://example.test/a">Plain</a> <a href="https://example.test/b" style="color:#ff0000;">Styled</a> <abbr title="Short">abbr</abbr></p>'],
        defaultLocale: 'en',
    ));
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest('branded-layout.links'));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $html = $mail->render();

        expect($html)
            ->toContain('<a href="https://example.test/a" style="color:#1d4ed8; text-decoration:underline;">Plain</a>')
            ->toContain('<a href="https://example.test/b" style="color:#ff0000;">Styled</a>')
            ->toContain('<abbr title="Short">abbr</abbr>')
            // The text part is derived from the unstyled body.
            ->and(ContrastRatio::ratio('#1d4ed8', '#ffffff'))->toBeGreaterThanOrEqual(4.5);

        $mail->assertSeeInText('Plain')->assertDontSeeInText('style=');

        return true;
    });
});

// #812: the text part keeps where every link goes. Stripping the tags alone
// left "Reset password" without its address, so a mail program showing the
// text part offered no way to reset at all.
it('writes each link\'s target after its text in the text part', function (): void {
    $this->withBrand();

    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'branded-layout.link-targets',
        subjects: ['en' => 'Hello {{ $name }}'],
        bodies: ['en' => '<p>You requested to reset your password: <a href="https://example.test/reset-password/abc123?email=ada%40example.test&amp;brand=sx">Reset <strong>password</strong></a>.</p>'
            .'<p><a href="https://example.test/help">https://example.test/help</a> '
            .'<a href="mailto:help@example.test">help@example.test</a> '
            .'<a href="mailto:help@example.test">Write to us</a> '
            .'<a href="#top">Top</a> <a>Bare</a> '
            ."<a href='https://example.test/single'>Single</a> "
            .'<a href="https://example.test/banner"><img src="https://example.test/b.png" alt=""></a></p>'],
        defaultLocale: 'en',
    ));
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest('branded-layout.link-targets'));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $mail->assertSeeInText('You requested to reset your password: Reset password <https://example.test/reset-password/abc123?email=ada%40example.test&brand=sx>.')
            // A link whose text is its target, or its address, stays once.
            ->assertSeeInText("\nhttps://example.test/help help@example.test Write to us <help@example.test> ")
            ->assertDontSeeInText('<https://example.test/help>')
            ->assertDontSeeInText('mailto:')
            // Nowhere to go: the text alone.
            ->assertSeeInText(' Top Bare Single <https://example.test/single> <https://example.test/banner>')
            ->assertDontSeeInText('#top')
            // The HTML part is untouched.
            ->assertSeeInHtml('Reset <strong>password</strong></a>.', false);

        return true;
    });
});

it('keeps link targets out of the hidden preheader', function (): void {
    $this->withBrand();

    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'branded-layout.preheader-link',
        subjects: ['en' => 'Hello {{ $name }}'],
        bodies: ['en' => '<p>Reset: <a href="https://example.test/reset-password/secret-token">Reset password</a>.</p>'],
        defaultLocale: 'en',
    ));
    Mail::fake();

    app(SendMessage::class)->handle(brandedLayoutRequest('branded-layout.preheader-link'));

    Mail::assertSent(TemplatedMail::class, function (TemplatedMail $mail): bool {
        $html = $mail->render();
        $preheader = (string) preg_replace('/\s+/', ' ', (string) strstr(substr((string) strstr($html, 'mso-hide:all'), 0, 400), '</div>', true));

        expect($preheader)->toContain('Reset: Reset password.')
            ->not->toContain('secret-token')
            // The link itself, in the body, is where it always was.
            ->and($html)->toContain('href="https://example.test/reset-password/secret-token"');

        $mail->assertSeeInText('Reset password <https://example.test/reset-password/secret-token>.');

        return true;
    });
});
