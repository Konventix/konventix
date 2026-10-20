<?php

declare(strict_types=1);

use Konventix\Messaging\Bounces\MalformedMail;
use Konventix\Messaging\Bounces\MimeMessageParser;

/**
 * #562 R1: the bounce mailbox's MIME reader. Raw headers stay raw (lower-case
 * names, unfolded), leaf parts keep their content types, bodies are decoded.
 */
it('unfolds headers, lower-cases their names and keeps repeated ones', function (): void {
    $mail = (new MimeMessageParser)->parse("Received: one\r\nReceived: two\r\nSubject: a\r\n  folded line\r\nX-Failed-Recipients: a@example.test\r\n\r\nbody");

    expect($mail->headerValues('received'))->toBe(['one', 'two'])
        ->and($mail->header('Subject'))->toBe('a folded line')
        ->and($mail->header('x-failed-recipients'))->toBe('a@example.test')
        ->and($mail->contentType)->toBe('text/plain')
        ->and($mail->parts[0]->body)->toBe('body');
});

it('walks nested multiparts into leaf parts in document order', function (): void {
    $raw = <<<'MAIL'
        Content-Type: multipart/mixed; boundary="outer"

        preamble
        --outer
        Content-Type: multipart/alternative; boundary=inner

        --inner
        Content-Type: text/plain

        plain
        --inner
        Content-Type: text/html

        <p>html</p>
        --inner--
        --outer
        Content-Type: message/delivery-status

        Action: failed
        --outer--
        MAIL;

    $mail = (new MimeMessageParser)->parse($raw);

    expect(array_map(fn ($part) => $part->contentType, $mail->parts))->toBe(['text/plain', 'text/html', 'message/delivery-status'])
        ->and($mail->contentTypeParameters['boundary'])->toBe('outer')
        ->and($mail->text())->toBe('plain');
});

it('decodes base64 and quoted-printable bodies and converts the charset', function (): void {
    $raw = "Content-Type: multipart/mixed; boundary=b\n\n--b\nContent-Type: text/plain; charset=utf-8\nContent-Transfer-Encoding: quoted-printable\n\nB=C3=BCro\n--b\nContent-Type: text/plain; charset=iso-8859-1\nContent-Transfer-Encoding: base64\n\n".base64_encode("Gr\xFC\xDFe")."\n--b--\n";

    $mail = (new MimeMessageParser)->parse($raw);

    expect($mail->parts[0]->body)->toBe('Büro')
        ->and(trim($mail->parts[1]->body))->toBe('Grüße');
});

it('reads the embedded headers of the returned message', function (): void {
    $raw = "Content-Type: multipart/report; report-type=delivery-status; boundary=r\n\n--r\nContent-Type: message/rfc822\n\nFrom: SXLan <noreply@sxlan.example>\nMessage-ID: <abc@sxlan.example>\n\nHallo\n--r--\n";

    $mail = (new MimeMessageParser)->parse($raw);

    expect($mail->embeddedHeaders['message-id'])->toBe(['<abc@sxlan.example>'])
        ->and($mail->contentTypeParameters['report-type'])->toBe('delivery-status');
});

it('splits embedded headers decoded from base64 at a CRLF blank line', function (): void {
    $embedded = base64_encode("From: SXLan <noreply@sxlan.example>\r\nMessage-ID: <ours@sxlan.example>\r\n\r\nMessage-ID: <quoted-in-the-body@elsewhere.example>\r\n");
    $raw = "Content-Type: multipart/report; report-type=delivery-status; boundary=b\r\n\r\n--b\r\nContent-Type: text/rfc822-headers\r\nContent-Transfer-Encoding: base64\r\n\r\n{$embedded}\r\n--b--\r\n";

    expect((new MimeMessageParser)->parse($raw)->embeddedHeaders['message-id'] ?? null)->toBe(['<ours@sxlan.example>']);
});

it('refuses mail it cannot take apart', function (string $raw): void {
    expect(fn () => (new MimeMessageParser)->parse($raw))->toThrow(MalformedMail::class);
})->with([
    'multipart without a boundary' => ["Content-Type: multipart/mixed\n\nno parts"],
    'boundary never appears' => ["Content-Type: multipart/mixed; boundary=x\n\nno parts here"],
    'no header block' => ["\nonly a body"],
]);
