<?php

declare(strict_types=1);

namespace Konventix\Messaging\Bounces;

/**
 * A mail from the bounce mailbox, taken apart (#562 R1): top-level headers
 * (lower-case names, unfolded, values raw), the top-level content type and
 * its parameters, every leaf part in document order, and the header block of
 * the first returned message (`message/rfc822`, `text/rfc822-headers`,
 * `message/global`, `message/global-headers`).
 */
final readonly class ParsedMail
{
    /**
     * @param  array<string, list<string>>  $headers
     * @param  array<string, string>  $contentTypeParameters
     * @param  list<MimePart>  $parts
     * @param  array<string, list<string>>  $embeddedHeaders
     */
    public function __construct(
        public array $headers,
        public string $contentType,
        public array $contentTypeParameters,
        public array $parts,
        public array $embeddedHeaders,
    ) {}

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function headerValues(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function firstPart(string ...$contentTypes): ?MimePart
    {
        foreach ($this->parts as $part) {
            if (in_array($part->contentType, $contentTypes, true)) {
                return $part;
            }
        }

        return null;
    }

    /** The first `text/plain` body, else the first `text/html` without tags, else ''. */
    public function text(): string
    {
        $plain = $this->firstPart('text/plain');

        if ($plain !== null) {
            return $plain->body;
        }

        $html = $this->firstPart('text/html');

        return $html === null ? '' : strip_tags($html->body);
    }
}
