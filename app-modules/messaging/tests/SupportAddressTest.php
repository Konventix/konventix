<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Konventix\Messaging\Actions\UpdateBrandMailSettings;
use Konventix\Messaging\Data\MailSettingsData;
use Konventix\Messaging\Data\SendMessageData;
use Konventix\Messaging\Enums\Channel;
use Konventix\Messaging\Jobs\SendQueuedMessage;
use Konventix\Messaging\Mail\TemplatedMail;
use Konventix\Messaging\Models\BrandMailSettings;
use Konventix\Messaging\Support\SupportAddress;
use Konventix\Messaging\Templates\MessageTemplate;
use Konventix\Messaging\Templates\TemplateRegistry;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Models\Operator;
use Spatie\LaravelData\Data;

/**
 * #97: one support address per brand, the same one for mail Reply-To and the
 * shop footer.
 */
final class SupportAddressTestPayload extends Data
{
    public function __construct(public readonly string $displayName) {}
}

function supportBrand(?string $operatorContact): Brand
{
    return Brand::factory()
        ->for(Operator::factory()->create(['contact_email' => $operatorContact]))
        ->create();
}

/**
 * The brand that answers `$this->get('/')`, run by an operator with the given
 * contact address.
 */
function supportShopBrand(Brand $brand, ?string $operatorContact): Brand
{
    $brand->forceFill([
        'operator_id' => Operator::factory()->create(['contact_email' => $operatorContact])->getKey(),
    ])->save();

    return $brand;
}

function supportMailJob(string $brandId): SendQueuedMessage
{
    return new SendQueuedMessage(new SendMessageData(
        messageId: (string) Str::ulid(),
        brandId: $brandId,
        recipientId: (string) Str::ulid(),
        recipientEmail: 'ada@example.test',
        recipientLocale: 'en',
        templateKey: 'test.support-address',
        payload: new SupportAddressTestPayload('Ada'),
        channel: Channel::Mail->value,
    ));
}

it('uses the brand reply-to as its support address', function (): void {
    $brand = supportBrand('orga@op.test');
    (new BrandMailSettings)->forceFill([
        'brand_id' => $brand->getKey(), 'from_name' => 'SX', 'from_address' => 'noreply@sx.test', 'reply_to' => 'support@sx.test',
    ])->save();

    expect(app(SupportAddress::class)->forBrand($brand->getKey()))->toBe('support@sx.test');
});

it('falls back to the operator contact when the brand has no reply-to or no mail settings', function (): void {
    $withoutRow = supportBrand('orga@op.test');
    $withEmptyReplyTo = supportBrand('orga2@op.test');
    (new BrandMailSettings)->forceFill([
        'brand_id' => $withEmptyReplyTo->getKey(), 'from_name' => 'SX', 'from_address' => 'noreply@sx.test', 'reply_to' => null,
    ])->save();

    expect(app(SupportAddress::class)->forBrand($withoutRow->getKey()))->toBe('orga@op.test')
        ->and(app(SupportAddress::class)->forBrand($withEmptyReplyTo->getKey()))->toBe('orga2@op.test');
});

it('has no address when neither is set', function (): void {
    $brand = supportBrand(null);

    expect(app(SupportAddress::class)->forBrand($brand->getKey()))->toBeNull();
});

it('sends transactional mail with the operator contact as Reply-To when the brand has no mail settings row', function (): void {
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'test.support-address',
        subjects: ['en' => 'Hello {{ $displayName }}'],
        bodies: ['en' => '<p>Welcome, {{ $displayName }}.</p>'],
    ));
    $brand = $this->withBrand(supportBrand('orga@op.test'));
    Mail::fake();

    app()->call([supportMailJob($brand->getKey()), 'handle']);

    Mail::assertSent(TemplatedMail::class, fn (TemplatedMail $mail): bool => $mail->hasReplyTo('orga@op.test'));
});

it('sends mail with the brand reply-to even when the operator has a contact address', function (): void {
    app(TemplateRegistry::class)->register(new MessageTemplate(
        key: 'test.support-address',
        subjects: ['en' => 'Hello {{ $displayName }}'],
        bodies: ['en' => '<p>Welcome, {{ $displayName }}.</p>'],
    ));
    $brand = $this->withBrand(supportBrand('orga@op.test'));
    BrandMailSettings::factory()->create(['reply_to' => 'support@sx.test']);
    Mail::fake();

    app()->call([supportMailJob($brand->getKey()), 'handle']);

    Mail::assertSent(TemplatedMail::class, fn (TemplatedMail $mail): bool => $mail->hasReplyTo('support@sx.test') && ! $mail->hasReplyTo('orga@op.test'));
});

it('shares the support address with the shop footer', function (): void {
    supportShopBrand($this->withBrand(), 'orga@op.test');
    BrandMailSettings::factory()->create(['reply_to' => 'support@sx.test']);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('footer.supportEmail', 'support@sx.test'));
});

it('shows the operator contact in the footer for a brand with no mail settings row', function (): void {
    supportShopBrand($this->withBrand(), 'orga@op.test');

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('footer.supportEmail', 'orga@op.test'));
});

it('shows no footer address for a brand with neither', function (): void {
    supportShopBrand($this->withBrand(), null);

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('footer.supportEmail', null));
});

it('shows a new support address in the footer right after the mail settings are saved', function (): void {
    $brand = supportShopBrand($this->withBrand(), 'orga@op.test');

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('footer.supportEmail', 'orga@op.test'));

    app(UpdateBrandMailSettings::class)->handle($brand->getKey(), new MailSettingsData(
        fromName: 'SX',
        fromAddress: 'noreply@sx.test',
        replyTo: 'support@sx.test',
        timezone: null,
        useCustomTransport: false,
    ));

    $this->get('/')->assertInertia(fn (AssertableInertia $page) => $page->where('footer.supportEmail', 'support@sx.test'));
});
