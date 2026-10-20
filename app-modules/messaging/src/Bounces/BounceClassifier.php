<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Pure classification of one mail from the bounce mailbox (#562 §7.3). No
 * database, no container. In this order:
 *
 * 1. DSN — a top-level `multipart/report` with `report-type=delivery-status`
 *    (or `global-delivery-status`) and its status part: the recipient block
 *    matching `$deliveredTo`, else the first `failed` one. delayed /
 *    delivered / relayed / expanded → ignored; failed → its `Status`, else
 *    the code beside the SMTP reply in `Diagnostic-Code`, else the text
 *    heuristic over the diagnostic, else unrecognised.
 * 2. Heuristic — only for mail that looks like a bounce (`X-Failed-Recipients`,
 *    a `mailer-daemon` / `postmaster` sender, `Return-Path: <>`): an enhanced
 *    code beside an SMTP reply in the first 8 KiB of text, else a 550/551/553
 *    reply with a "no such user" phrase (hard, no code), else unrecognised —
 *    unless `Return-Path: <>` was the only sign and the mail is an
 *    auto-reply, which is ignored.
 * 3. Auto-reply — only now (D13: MTAs mark their own bounces auto-replied).
 * 4. Anything else → unrecognised.
 *
 * D14 decides hard and soft. References are VERP details from the bounce's
 * own recipient headers and Message-ID local parts from the returned
 * message; attribution verifies them, the classifier never does.
 */
final class BounceClassifier
{
    private const int TEXT_WINDOW = 8192;

    private const int REFERENCE_WINDOW = 65536;

    private const array HARD_PHRASES = ['user unknown', 'no such user', 'unknown user', 'mailbox unavailable', 'does not exist', 'recipient address rejected', 'address rejected'];

    private const array AUTO_REPLY_SUBJECTS = ['out of office', 'automatic reply', 'automatische antwort', 'abwesenheitsnotiz'];

    public function classify(ParsedMail $mail, ?string $deliveredTo = null): Classification
    {
        $context = [
            'referenceCandidates' => $this->references($mail),
            'bounceMessageId' => self::angleless($mail->header('message-id')),
            'receivedAt' => self::date($mail->header('date')),
        ];

        $statusPart = $this->deliveryStatusPart($mail);

        if ($statusPart !== null) {
            return $this->fromDeliveryStatus($statusPart->body, $deliveredTo, $context);
        }

        if ($this->looksLikeBounce($mail)) {
            return $this->fromText(mb_strcut($mail->text(), 0, self::TEXT_WINDOW), $context)
                ?? self::verdict($context, $this->onlyEmptyReturnPath($mail) && $this->isAutoReply($mail) ? BounceKind::Ignored : BounceKind::Unrecognised);
        }

        return self::verdict($context, $this->isAutoReply($mail) ? BounceKind::Ignored : BounceKind::Unrecognised);
    }

    /** D14: 4.x.x soft; of 5.x.x, 5.2.2, 5.2.3, 5.4.7 and the classes 5.3, 5.5, 5.6, 5.7 soft; the rest hard. */
    public static function kindForStatus(string $code): ?BounceKind
    {
        $parts = explode('.', $code);

        if (count($parts) !== 3) {
            return null;
        }

        if (! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || ! ctype_digit($parts[2])) {
            return null;
        }

        [$class, $subject, $detail] = $parts;

        return match (true) {
            $class === '4' => BounceKind::Soft,
            $class !== '5' => null,
            in_array($subject, ['3', '5', '6', '7'], true) => BounceKind::Soft,
            in_array($subject.'.'.$detail, ['2.2', '2.3', '4.7'], true) => BounceKind::Soft,
            default => BounceKind::Hard,
        };
    }

    private function deliveryStatusPart(ParsedMail $mail): ?MimePart
    {
        $reportType = strtolower($mail->contentTypeParameters['report-type'] ?? '');

        if ($mail->contentType !== 'multipart/report' || ! in_array($reportType, ['delivery-status', 'global-delivery-status'], true)) {
            return null;
        }

        return $mail->firstPart('message/delivery-status', 'message/global-delivery-status');
    }

    /**
     * @param  array{referenceCandidates: list<string>, bounceMessageId: ?string, receivedAt: ?CarbonImmutable}  $context
     */
    private function fromDeliveryStatus(string $body, ?string $deliveredTo, array $context): Classification
    {
        $recipients = array_values(array_filter(
            self::fieldBlocks($body),
            static fn (array $block): bool => isset($block['final-recipient']) || isset($block['original-recipient']) || isset($block['action']),
        ));

        if ($recipients === []) {
            return self::verdict($context, BounceKind::Unrecognised, 'dsn');
        }

        $chosen = self::chooseRecipient($recipients, $deliveredTo);
        $action = strtolower(trim($chosen['action'] ?? ''));
        $diagnostic = self::clean($chosen['diagnostic-code'] ?? null);
        $finalRecipient = self::address($chosen['final-recipient'] ?? $chosen['original-recipient'] ?? '');

        if (in_array($action, ['delayed', 'delivered', 'relayed', 'expanded'], true)) {
            return self::verdict($context, BounceKind::Ignored, 'dsn', null, $diagnostic, $finalRecipient);
        }

        if ($action !== 'failed') {
            return self::verdict($context, BounceKind::Unrecognised, 'dsn', null, $diagnostic, $finalRecipient);
        }

        $statusCode = self::statusCode($chosen['status'] ?? '') ?? self::diagnosticStatusCode($diagnostic ?? '');
        $kind = $statusCode === null ? null : self::kindForStatus($statusCode);

        if ($kind !== null) {
            return self::verdict($context, $kind, 'dsn', $statusCode, $diagnostic, $finalRecipient);
        }

        return $this->fromText($diagnostic ?? '', $context, $finalRecipient)
            ?? self::verdict($context, BounceKind::Unrecognised, 'dsn', null, $diagnostic, $finalRecipient);
    }

    /**
     * @param  array{referenceCandidates: list<string>, bounceMessageId: ?string, receivedAt: ?CarbonImmutable}  $context
     */
    private function fromText(string $text, array $context, ?string $finalRecipient = null): ?Classification
    {
        if (preg_match('/\b[245]\d\d[ -]([45])\.(\d{1,3})\.(\d{1,3})\b/', $text, $match, PREG_OFFSET_CAPTURE) === 1) {
            $code = $match[1][0].'.'.$match[2][0].'.'.$match[3][0];
            $kind = self::kindForStatus($code);

            if ($kind !== null) {
                return self::verdict($context, $kind, 'heuristic', $code, self::clean(self::lineAt($text, $match[0][1])), $finalRecipient);
            }
        }

        if (preg_match('/\b55[013]\b/', $text, $reply, PREG_OFFSET_CAPTURE) === 1) {
            $lower = mb_strtolower($text);

            foreach (self::HARD_PHRASES as $phrase) {
                if (str_contains($lower, $phrase)) {
                    return self::verdict($context, BounceKind::Hard, 'heuristic', null, self::clean(self::lineAt($text, $reply[0][1])), $finalRecipient);
                }
            }
        }

        return null;
    }

    private function looksLikeBounce(ParsedMail $mail): bool
    {
        if ($mail->header('x-failed-recipients') !== null || trim((string) $mail->header('return-path')) === '<>') {
            return true;
        }

        return in_array(self::fromLocalPart($mail->header('from')), ['mailer-daemon', 'postmaster'], true);
    }

    /**
     * RFC 3834 auto-replies are sent with an empty envelope sender too, so
     * `Return-Path: <>` alone is no proof of a bounce: when nothing else
     * marks the mail as one and the text carries no SMTP code, the
     * auto-reply check still runs. A mailer-daemon text or one with
     * `X-Failed-Recipients` stays unrecognised for a human to look at.
     */
    private function onlyEmptyReturnPath(ParsedMail $mail): bool
    {
        return $mail->header('x-failed-recipients') === null
            && ! in_array(self::fromLocalPart($mail->header('from')), ['mailer-daemon', 'postmaster'], true);
    }

    private function isAutoReply(ParsedMail $mail): bool
    {
        $autoSubmitted = $mail->header('auto-submitted');

        if ($autoSubmitted !== null && strtolower(trim($autoSubmitted)) !== 'no') {
            return true;
        }

        foreach (['x-autoreply', 'x-autorespond', 'x-auto-response-suppress'] as $name) {
            if ($mail->header($name) !== null) {
                return true;
            }
        }

        if (in_array(strtolower(trim((string) $mail->header('precedence'))), ['auto_reply', 'bulk', 'junk'], true)) {
            return true;
        }

        $subject = mb_strtolower(self::decodeHeader((string) $mail->header('subject')));

        foreach (self::AUTO_REPLY_SUBJECTS as $prefix) {
            if (str_starts_with($subject, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function references(ParsedMail $mail): array
    {
        $candidates = [];

        foreach (['to', 'delivered-to', 'x-original-to', 'envelope-to'] as $name) {
            foreach ($mail->headerValues($name) as $value) {
                if (preg_match_all('/\+([0-9A-Za-z]{26}-[A-Za-z2-7]{10})@/', $value, $matches) > 0) {
                    array_push($candidates, ...$matches[1]);
                }
            }
        }

        foreach ($mail->embeddedHeaders['message-id'] ?? [] as $value) {
            if (preg_match('/<?\s*([^@<>\s]+)@/', $value, $match) === 1) {
                $candidates[] = $match[1];
            }
        }

        // Text bounces quote the returned headers in their body (Exim).
        foreach ($mail->parts as $part) {
            if (str_starts_with($part->contentType, 'text/')
                && preg_match_all('/^message-id:\s*<([^@>\s]+)@[^>]*>/im', mb_strcut($part->body, 0, self::REFERENCE_WINDOW), $matches) > 0) {
                array_push($candidates, ...$matches[1]);
            }
        }

        return array_values(array_unique($candidates));
    }

    /**
     * @param  list<array<string, string>>  $recipients
     * @return array<string, string>
     */
    private static function chooseRecipient(array $recipients, ?string $deliveredTo): array
    {
        if ($deliveredTo !== null) {
            $wanted = mb_strtolower(trim($deliveredTo));

            foreach ($recipients as $block) {
                if (in_array($wanted, [self::address($block['final-recipient'] ?? ''), self::address($block['original-recipient'] ?? '')], true)) {
                    return $block;
                }
            }
        }

        foreach ($recipients as $block) {
            if (strtolower(trim($block['action'] ?? '')) === 'failed') {
                return $block;
            }
        }

        return $recipients[0];
    }

    /**
     * The per-message and per-recipient field blocks of a delivery-status
     * body, first value of each field.
     *
     * @return list<array<string, string>>
     */
    private static function fieldBlocks(string $body): array
    {
        $blocks = [];

        foreach (preg_split('/\n[ \t]*\n/', trim(str_replace("\r\n", "\n", $body))) ?: [] as $chunk) {
            $fields = [];

            foreach (MimeMessageParser::parseHeaders($chunk) as $name => $values) {
                $fields[$name] = $values[0];
            }

            if ($fields !== []) {
                $blocks[] = $fields;
            }
        }

        return $blocks;
    }

    /**
     * @param  array{referenceCandidates: list<string>, bounceMessageId: ?string, receivedAt: ?CarbonImmutable}  $context
     */
    private static function verdict(array $context, BounceKind $kind, ?string $source = null, ?string $statusCode = null, ?string $diagnostic = null, ?string $finalRecipient = null): Classification
    {
        return new Classification(
            kind: $kind,
            source: $source,
            statusCode: $statusCode,
            diagnostic: $diagnostic,
            finalRecipient: $finalRecipient,
            referenceCandidates: $context['referenceCandidates'],
            bounceMessageId: $context['bounceMessageId'],
            receivedAt: $context['receivedAt'],
        );
    }

    private static function statusCode(string $value): ?string
    {
        return preg_match('/\b([245])\.(\d{1,3})\.(\d{1,3})\b/', $value, $match) === 1
            ? $match[1].'.'.$match[2].'.'.$match[3]
            : null;
    }

    /**
     * The enhanced code inside a `Diagnostic-Code`, only where an SMTP server
     * puts one: beside its reply code (`550 5.1.1`, `550-5.1.1`) or right
     * after the diagnostic type (`smtp; 5.1.1`). A bare dotted triple
     * elsewhere is often part of an IP address (`connect to 10.5.1.1`) and
     * must never read as a hard bounce.
     */
    private static function diagnosticStatusCode(string $diagnostic): ?string
    {
        return preg_match('/(?:\b[245]\d\d[ -]|^[^;]*;\s*)([245])\.(\d{1,3})\.(\d{1,3})(?![\d.]*\d)/', $diagnostic, $match) === 1
            ? $match[1].'.'.$match[2].'.'.$match[3]
            : null;
    }

    /** `rfc822; Erika@Example.test` → `erika@example.test`. */
    private static function address(string $field): ?string
    {
        $value = trim((string) preg_replace('/^[^;@]*;\s*/', '', $field), " <>\t");

        return $value === '' ? null : mb_strtolower($value);
    }

    private static function fromLocalPart(?string $from): ?string
    {
        if ($from === null) {
            return null;
        }

        $address = preg_match('/<([^>]*)>/', $from, $match) === 1 ? $match[1] : trim((string) preg_replace('/\([^)]*\)/', '', $from));
        $at = strrpos($address, '@');

        return $at === false ? null : mb_strtolower(trim(substr($address, 0, $at)));
    }

    private static function angleless(?string $value): ?string
    {
        $trimmed = $value === null ? '' : trim($value, " <>\t");

        return $trimmed === '' ? null : $trimmed;
    }

    private static function date(?string $value): ?CarbonImmutable
    {
        $clean = trim((string) preg_replace('/\([^)]*\)/', '', (string) $value));

        if ($clean === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($clean)->utc();
        } catch (Throwable) {
            return null;
        }
    }

    private static function decodeHeader(string $value): string
    {
        $decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');

        return $decoded === false ? $value : $decoded;
    }

    private static function lineAt(string $text, int $offset): string
    {
        $start = strrpos(substr($text, 0, $offset), "\n");
        $end = strpos($text, "\n", $offset);

        return substr($text, $start === false ? 0 : $start + 1, ($end === false ? strlen($text) : $end) - ($start === false ? 0 : $start + 1));
    }

    /** Control characters out, whitespace collapsed, valid UTF-8, at most 500 characters. */
    private static function clean(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = mb_scrub(trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value))), 'UTF-8');

        return $value === '' ? null : mb_substr($value, 0, 500);
    }
}
