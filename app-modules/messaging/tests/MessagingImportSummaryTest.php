<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Konventix\Messaging\Enums\MessageStatus;
use Konventix\Messaging\Imports\MessagingImportSummary;
use Konventix\Messaging\Models\MessageRecord;
use Konventix\Platform\Models\Brand;

it('counts what this brand queued and suppressed since the cutoff', function (): void {
    $brand = Brand::factory()->create();
    $other = Brand::factory()->create();
    $since = Carbon::parse('2026-10-01T00:00:00Z');

    $this->withBrand($brand);
    MessageRecord::factory()->create(['status' => MessageStatus::Queued]);
    MessageRecord::factory()->sent()->create();
    MessageRecord::factory()->held()->create();
    MessageRecord::factory()->create(['status' => MessageStatus::Withheld]);
    MessageRecord::factory()->create(['status' => MessageStatus::Suppressed, 'status_reason' => 'suppressed_import']);
    $backdated = MessageRecord::factory()->create(['status' => MessageStatus::Suppressed, 'status_reason' => 'suppressed_import']);
    MessageRecord::withoutBrandScope()->whereKey($backdated->getKey())->update(['created_at' => $since->copy()->subYear()]);
    MessageRecord::factory()->create(['status' => MessageStatus::Failed]);
    $old = MessageRecord::factory()->create(['status' => MessageStatus::Queued]);
    MessageRecord::withoutBrandScope()->whereKey($old->getKey())->update(['created_at' => $since->copy()->subDay()]);

    $this->withBrand($other);
    MessageRecord::factory()->create(['status' => MessageStatus::Queued]);

    expect(app(MessagingImportSummary::class)->key())->toBe('messages')
        ->and(app(MessagingImportSummary::class)->summarize((string) $brand->getKey(), $since->copy()->subHour()))
        ->toBe(['queuedSince' => 4, 'suppressedImport' => 2]);
});

it('is tagged for the platform summary', function (): void {
    $keys = collect(iterator_to_array(app()->tagged('konventix.import-summary')))->map->key();

    expect($keys->all())->toContain('messages');
});
