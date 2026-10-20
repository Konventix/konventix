<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

use ValueError;

/**
 * Raw RFC 5322 source → `ParsedMail` (#562 R1). Deliberately small: it
 * unfolds headers without decoding them (the classifier needs
 * `Delivered-To` and `Return-Path: <>` verbatim), splits multiparts by their
 * boundary recursively (depth ≤ 5, ≤ 50 leaf parts), decodes base64 and
 * quoted-printable and converts `text/*` charsets to UTF-8. Pure: no
 * database, no container, no network.
 */
final class MimeMessageParser
{
    private const int MAX_DEPTH = 5;

    private const int MAX_PARTS = 50;

    private const array EMBEDDED = ['message/rfc822', 'text/rfc822-headers', 'message/global', 'message/global-headers'];

    /**
     * @throws MalformedMail
     */
    public function parse(string $raw): ParsedMail
    {
        [$headerBlock, $body] = self::splitHeaders(str_replace("\r\n", "\n", $raw));
        $headers = self::parseHeaders($headerBlock);

        if ($headers === []) {
            throw new MalformedMail('The mail has no header block.');
        }

        $parts = [];
        $embedded = [];
        $this->collect($headers, $body, 0, $parts, $embedded);
        [$type, $parameters] = self::contentType($headers);

        return new ParsedMail($headers, $type, $parameters, $parts, $embedded);
    }

    /**
     * @return array<string, list<string>> lower-case name => raw values in order
     */
    public static function parseHeaders(string $block): array
    {
        $headers = [];
        $current = null;

        foreach (explode("\n", str_replace("\r\n", "\n", $block)) as $line) {
            if ($line === '') {
                continue;
            }

            if (($line[0] === ' ' || $line[0] === "\t") && $current !== null) {
                $last = array_key_last($headers[$current]);
                $headers[$current][$last] = trim($headers[$current][$last].' '.trim($line));

                continue;
            }

            $colon = strpos($line, ':');
            $name = $colon === false ? '' : strtolower(trim(substr($line, 0, $colon)));

            if ($name === '' || preg_match('/^[\x21-\x39\x3B-\x7E]+$/', $name) !== 1) {
                $current = null;

                continue;
            }

            $headers[$name][] = trim(substr($line, (int) $colon + 1));
            $current = $name;
        }

        return $headers;
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @return array{0: string, 1: array<string, string>}
     */
    public static function contentType(array $headers): array
    {
        $value = $headers['content-type'][0] ?? 'text/plain';
        $type = strtolower(trim(explode(';', $value, 2)[0]));
        $parameters = [];

        if (preg_match_all('/;\s*([A-Za-z0-9_.-]+)\s*=\s*(?:"([^"]*)"|([^;\s]+))/', $value, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                $parameters[strtolower($match[1])] = ($match[2] ?? '') !== '' ? $match[2] : ($match[3] ?? '');
            }
        }

        return [$type === '' ? 'text/plain' : $type, $parameters];
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @param  list<MimePart>  $parts
     * @param  array<string, list<string>>  $embedded
     *
     * @throws MalformedMail
     */
    private function collect(array $headers, string $body, int $depth, array &$parts, array &$embedded): void
    {
        if ($depth > self::MAX_DEPTH || count($parts) >= self::MAX_PARTS) {
            throw new MalformedMail('The mail nests too deep or has too many parts.');
        }

        [$type, $parameters] = self::contentType($headers);

        if (str_starts_with($type, 'multipart/')) {
            $boundary = $parameters['boundary'] ?? '';

            if ($boundary === '') {
                throw new MalformedMail('A multipart without a boundary.');
            }

            $chunks = self::splitMultipart($body, $boundary);

            if ($chunks === []) {
                throw new MalformedMail('The boundary never appears.');
            }

            foreach ($chunks as $chunk) {
                [$partHeaders, $partBody] = self::splitHeaders($chunk);
                $this->collect(self::parseHeaders($partHeaders), $partBody, $depth + 1, $parts, $embedded);
            }

            return;
        }

        $decoded = self::decode($headers, $body, $type, $parameters);
        $parts[] = new MimePart($type, $headers, $decoded);

        if ($embedded === [] && in_array($type, self::EMBEDDED, true)) {
            [$embeddedBlock] = self::splitHeaders(ltrim($decoded, "\n"));
            $embedded = self::parseHeaders($embeddedBlock);
        }
    }

    /**
     * @return array{0: string, 1: string} header block, body
     */
    private static function splitHeaders(string $text): array
    {
        if (str_starts_with($text, "\n")) {
            return ['', substr($text, 1)];
        }

        $position = strpos($text, "\n\n");

        return $position === false ? [$text, ''] : [substr($text, 0, $position), substr($text, $position + 2)];
    }

    /**
     * @return list<string> the parts between the delimiters; preamble and epilogue dropped
     */
    private static function splitMultipart(string $body, string $boundary): array
    {
        $delimiter = '--'.$boundary;
        $chunks = [];
        $current = null;

        foreach (explode("\n", $body) as $line) {
            $trimmed = rtrim($line);

            if ($trimmed === $delimiter.'--') {
                if ($current !== null) {
                    $chunks[] = implode("\n", $current);
                }

                return $chunks;
            }

            if ($trimmed === $delimiter) {
                if ($current !== null) {
                    $chunks[] = implode("\n", $current);
                }

                $current = [];

                continue;
            }

            if ($current !== null) {
                $current[] = $line;
            }
        }

        // An unterminated last part is kept: MTAs truncate returned mail.
        if ($current !== null) {
            $chunks[] = implode("\n", $current);
        }

        return $chunks;
    }

    /**
     * @param  array<string, list<string>>  $headers
     * @param  array<string, string>  $parameters
     */
    private static function decode(array $headers, string $body, string $type, array $parameters): string
    {
        $decoded = match (strtolower(trim($headers['content-transfer-encoding'][0] ?? ''))) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $body), false),
            'quoted-printable' => quoted_printable_decode($body),
            default => $body,
        };

        // A decoded part keeps the CRLF line ends it was encoded with; the
        // header/body split below and the classifier expect LF only.
        $decoded = str_replace("\r\n", "\n", $decoded);
        $charset = strtolower(trim($parameters['charset'] ?? 'utf-8'));

        if (str_starts_with($type, 'text/') && ! in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii'], true)) {
            try {
                $converted = mb_convert_encoding($decoded, 'UTF-8', $charset);
                $decoded = $converted === false ? $decoded : $converted;
            } catch (ValueError) {
                // An unknown charset: keep the bytes, the classifier only greps.
            }
        }

        return $decoded;
    }
}
