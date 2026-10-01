<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Konventix\Messaging\Actions\SendMessage;
use Konventix\Messaging\Data\SendMessageRequest;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Messaging\Topics\Topic;
use Konventix\Messaging\Topics\TopicRegistry;
use Konventix\Platform\Data\ThemeDocumentData;
use Konventix\Platform\Models\FooterLink;
use Konventix\Platform\Models\MediaItem;
use Konventix\Platform\Models\Theme;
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
            ->toContain($brand->themeTokens()['accent'] ?? 'hsl(0 0% 9%)')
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
            ->toContain('hsl(0 0% 9%)')
            ->toContain('hsl(0 0% 98%)');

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
        // pre-v3 accent is not what a mail wears any more.
        expect($mail->render())->toContain('hsl(280 60% 40%)')->not->toContain('hsl(10 80% 40%)');

        return true;
    });
});
