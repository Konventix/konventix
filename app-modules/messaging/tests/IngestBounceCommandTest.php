<?php

declare(strict_types=1);

use Konventix\Messaging\Actions\AddSuppression;
use Konventix\Messaging\Models\MailBounce;
use Konventix\Messaging\Models\Suppression;
use Konventix\Platform\Models\Brand;

/**
 * #562 amendment 3: `messaging:ingest-bounce {path}` runs one file through
 * the collector's pipeline without IMAP — staging verification and support.
 */
function ingestBounceFile(string $contents): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'kvx-bounce-');
    file_put_contents($path, $contents);

    return $path;
}

it('records and suppresses from one file as the manual mailbox', function (): void {
    $record = messagingSentDelivery(Brand::factory()->create());
    $path = ingestBounceFile(messagingBounceFixture('rfc3464-postfix-5.1.1.eml', messagingBounceValues((string) $record->getKey(), 'erika@example.test')));

    $this->artisan('messaging:ingest-bounce', ['path' => $path])
        ->expectsOutput('Outcome: recorded (hard)')
        ->assertSuccessful();

    expect(MailBounce::withoutBrandScope()->sole()->mailbox)->toBe('manual')
        ->and(Suppression::withoutBrandScope()->sole()->reason_code)->toBe('hard_bounce');
});

it('says what it made of a mail that changes nothing', function (): void {
    $path = ingestBounceFile(messagingBounceFixture('human-reply.eml', messagingBounceValues('01JAAAAAAAAAAAAAAAAAAAAAAA', 'erika@example.test')));

    $this->artisan('messaging:ingest-bounce', ['path' => $path])
        ->expectsOutput('Outcome: unrecognised')
        ->assertSuccessful();
});

it('refuses an unreadable path and does not read an oversized file', function (): void {
    $this->artisan('messaging:ingest-bounce', ['path' => '/nonexistent/bounce.eml'])->assertFailed();

    config(['messaging.bounces.max_bytes' => 10]);
    $path = ingestBounceFile(str_repeat('x', 11));

    $this->artisan('messaging:ingest-bounce', ['path' => $path])
        ->expectsOutput('Outcome: oversized')
        ->assertFailed();

    $this->artisan('messaging:ingest-bounce', ['path' => sys_get_temp_dir()])
        ->expectsOutput('The file cannot be read.')
        ->doesntExpectOutput('Outcome: malformed')
        ->assertFailed();
});

it('reports a failed recording without the cause\'s message and exits non-zero', function (): void {
    $record = messagingSentDelivery(Brand::factory()->create());
    $path = ingestBounceFile(messagingBounceFixture('rfc3464-postfix-5.1.1.eml', messagingBounceValues((string) $record->getKey(), 'erika@example.test')));
    $this->app->bind(AddSuppression::class, fn () => throw new RuntimeException('SQLSTATE[23505]: insert erika@example.test failed'));

    $this->artisan('messaging:ingest-bounce', ['path' => $path])
        ->expectsOutput('Outcome: effect failed (RuntimeException)')
        ->doesntExpectOutputToContain('erika@example.test')
        ->assertFailed();
});
