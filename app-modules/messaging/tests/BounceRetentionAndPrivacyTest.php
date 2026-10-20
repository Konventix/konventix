<?php

declare(strict_types=1);

use Illuminate\Support\Str;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Events\RetentionPeriodElapsed;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Messaging\Gdpr\MessagingGdprHandler;
use Konventix\Messaging\Listeners\PruneDeliveryLog;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\Recipient;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Models\Brand;

/**
 * #562 §11 / D18 / D26: bounce rows are delivery-log data — exported and
 * erased with the person, pruned after 12 months, moved on a merge. The
 * suppression stays: it is what keeps Konventix from mailing a dead address.
 * `bouncePrivacy*` helpers are scoped to this file.
 *
 * @param  array<string, mixed>  $attributes
 */
function bouncePrivacyRow(Brand $brand, array $attributes = []): MailBounce
{
    $bounce = MailBounce::factory()->make($attributes);
    $bounce->brand_id = $brand->getKey();
    $bounce->save();

    return $bounce;
}

it('exports an account\'s bounces and an address\'s bounces', function (): void {
    $brand = Brand::factory()->create();
    $userId = (string) Str::ulid();
    bouncePrivacyRow($brand, ['recipient_id' => $userId, 'address' => 'erika@example.test', 'status_code' => '5.1.1']);
    bouncePrivacyRow($brand, ['recipient_id' => null, 'address' => 'Guest@Example.test', 'kind' => 'soft']);

    $account = (new MessagingGdprHandler)->exportFor(SubjectRef::forUser($userId));
    $address = (new MessagingGdprHandler)->exportFor(SubjectRef::forEmail('guest@example.test'));

    expect($account['bounces'])->toHaveCount(1)
        ->and($account['bounces'][0])->toMatchArray(['kind' => 'hard', 'status_code' => '5.1.1', 'address' => 'erika@example.test'])
        ->and($address['bounces'])->toHaveCount(1)
        ->and($address['bounces'][0]['kind'])->toBe('soft');
});

it('deletes the bounces on erasure and keeps the suppression', function (): void {
    $brand = Brand::factory()->create();
    $userId = (string) Str::ulid();
    $suppression = Suppression::factory()->make(['email' => 'erika@example.test']);
    $suppression->brand_id = $brand->getKey();
    $suppression->save();
    bouncePrivacyRow($brand, ['recipient_id' => $userId, 'suppression_id' => $suppression->getKey()]);
    bouncePrivacyRow($brand, ['address' => 'Guest@Example.test']);
    $kept = bouncePrivacyRow($brand, ['address' => 'someone@example.test']);

    (new MessagingGdprHandler)->delete(SubjectRef::forUser($userId), DeletionMode::Erase);
    (new MessagingGdprHandler)->delete(SubjectRef::forEmail('guest@example.test'), DeletionMode::Erase);

    expect(MailBounce::withoutBrandScope()->pluck('id')->all())->toBe([$kept->getKey()])
        ->and($suppression->fresh())->not->toBeNull();
});

it('erases an account\'s bounces that carry only its address, not its id', function (): void {
    $brand = Brand::factory()->create();
    $userId = (string) Str::ulid();
    Recipient::query()->create(['id' => $userId, 'email' => 'Erika@Example.test', 'display_name' => 'Erika', 'locale' => 'de']);
    bouncePrivacyRow($brand, ['recipient_id' => null, 'address' => 'erika@example.test']);
    $kept = bouncePrivacyRow($brand, ['recipient_id' => null, 'address' => 'someone@example.test']);

    (new MessagingGdprHandler)->delete(SubjectRef::forUser($userId), DeletionMode::Erase);

    expect(MailBounce::withoutBrandScope()->pluck('id')->all())->toBe([$kept->getKey()]);
});

it('prunes bounces past the delivery log\'s retention, per brand when the rule names one', function (): void {
    $brand = Brand::factory()->create();
    $other = Brand::factory()->create();
    $old = bouncePrivacyRow($brand, ['received_at' => now()->subMonths(13)]);
    $recent = bouncePrivacyRow($brand, ['received_at' => now()->subMonth()]);
    $otherOld = bouncePrivacyRow($other, ['received_at' => now()->subMonths(13)]);

    (new PruneDeliveryLog)->handle(new RetentionPeriodElapsed(
        ruleId: (string) Str::ulid(),
        brandId: (string) $brand->getKey(),
        dataCategory: PruneDeliveryLog::CATEGORY,
        cutoffAt: now()->subYear()->toIso8601String(),
    ));

    expect(MailBounce::withoutBrandScope()->whereKey($old->getKey())->exists())->toBeFalse()
        ->and(MailBounce::withoutBrandScope()->whereKey($recent->getKey())->exists())->toBeTrue()
        ->and(MailBounce::withoutBrandScope()->whereKey($otherOld->getKey())->exists())->toBeTrue();
});

it('moves the closed account\'s bounces to the survivor on a merge', function (): void {
    $this->withBrand();
    $survivor = (string) Str::ulid();
    $closed = (string) Str::ulid();
    $bounce = bouncePrivacyRow(Brand::factory()->create(), ['recipient_id' => $closed]);

    $report = identityMergeDispatch($survivor, $closed);

    expect($bounce->fresh()->recipient_id)->toBe($survivor)
        ->and(collect(identityMergeLines($report, 'messaging'))->pluck('count', 'what')->all())->toMatchArray(['Bounces' => 1]);
});
