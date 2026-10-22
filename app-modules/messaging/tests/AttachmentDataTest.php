<?php

declare(strict_types=1);

use Konventix\Messaging\Data\AttachmentData;

/**
 * Spec §6.3: the inline form exists so a calendar file — derived, tiny,
 * regenerable — never touches a disk, while the disk form (Commerce's
 * invoice) stays the only way to attach a document. Exactly one form must
 * be set; the constructor is the enforcement point, not a caller
 * convention, so a half-specified attachment fails here rather than only
 * once `TemplatedMail::attachments()` tries to read it.
 */
it('accepts the disk form alone', function (): void {
    $attachment = new AttachmentData(as: 'invoice.pdf', disk: 'invoices', path: 'invoices/INV-1.pdf');

    expect($attachment->disk)->toBe('invoices')
        ->and($attachment->path)->toBe('invoices/INV-1.pdf')
        ->and($attachment->content)->toBeNull();
});

it('accepts the inline form alone', function (): void {
    $attachment = new AttachmentData(as: 'event.ics', content: 'BEGIN:VCALENDAR', mime: 'text/calendar');

    expect($attachment->content)->toBe('BEGIN:VCALENDAR')
        ->and($attachment->disk)->toBeNull()
        ->and($attachment->path)->toBeNull();
});

it('refuses both the disk form and the inline form at once', function (): void {
    new AttachmentData(as: 'event.ics', disk: 'invoices', path: 'invoices/INV-1.pdf', content: 'BEGIN:VCALENDAR');
})->throws(InvalidArgumentException::class);

it('refuses neither form being set', function (): void {
    new AttachmentData(as: 'event.ics');
})->throws(InvalidArgumentException::class);

it('refuses inline content over the 64 KiB ceiling', function (): void {
    new AttachmentData(as: 'event.ics', content: str_repeat('a', AttachmentData::MAX_INLINE_BYTES + 1));
})->throws(InvalidArgumentException::class);

it('accepts inline content exactly at the 64 KiB ceiling', function (): void {
    $attachment = new AttachmentData(as: 'event.ics', content: str_repeat('a', AttachmentData::MAX_INLINE_BYTES));

    expect(strlen($attachment->content))->toBe(AttachmentData::MAX_INLINE_BYTES);
});

it('accepts an inline picture with a content id, as base64', function (): void {
    $attachment = new AttachmentData(as: 'qr.png', content: base64_encode("\x89PNG\r\n\x1a\n"), mime: 'image/png', contentId: 'qr@konventix.invalid', base64: true);

    expect($attachment->contentId)->toBe('qr@konventix.invalid')
        ->and($attachment->base64)->toBeTrue()
        // JSON-safe, which is the point: the log row keeps it in a JSON column.
        ->and(json_encode($attachment->toArray()))->toBeString();
});

it('refuses a content id or base64 on the disk form', function (array $options): void {
    new AttachmentData(...[...$options, 'as' => 'invoice.pdf', 'disk' => 'invoices', 'path' => 'invoices/INV-1.pdf']);
})->throws(InvalidArgumentException::class)->with([
    'content id' => [['contentId' => 'qr@konventix.invalid']],
    'base64' => [['base64' => true]],
]);

it('refuses a content id that is not name@host', function (string $contentId): void {
    new AttachmentData(as: 'qr.png', content: 'x', contentId: $contentId);
})->throws(InvalidArgumentException::class)->with(['no host' => ['qr'], 'angle brackets' => ['<qr@host>'], 'space' => ['a b@host']]);

it('refuses base64 content that is not base64', function (): void {
    new AttachmentData(as: 'qr.png', content: '***not base64***', base64: true);
})->throws(InvalidArgumentException::class);
