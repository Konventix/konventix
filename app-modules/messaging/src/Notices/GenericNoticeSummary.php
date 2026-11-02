<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Konventix\Messaging\Contracts\NoticeSummary;
use Konventix\Messaging\Data\DigestItemData;
use Konventix\Messaging\Data\NoticeSummaryData;

/**
 * The daily summary of a type that declares no builder (D-NTF-07): one line
 * per entry. A line is the payload's `summaryLine`, else its `title`
 * (translated with `titleParams` when the payload carries them, the shape
 * Support's notices use), else the type's label; the link is the payload's
 * `url`. Built once per brand, in the application's locale.
 */
final class GenericNoticeSummary implements NoticeSummary
{
    public const string TEMPLATE = 'messaging.notice-summary';

    public function __construct(private readonly NoticeTypeRegistry $types) {}

    public function templateKey(): string
    {
        return self::TEMPLATE;
    }

    public function payload(NoticeSummaryInput $input): ?NoticeSummaryData
    {
        if ($input->entries === []) {
            return null;
        }

        $label = $this->types->has($input->typeKey) ? $this->types->get($input->typeKey)->label : $input->typeKey;

        return new NoticeSummaryData(
            typeLabel: __($label),
            count: count($input->entries),
            items: array_map(fn (NoticeSummaryEntry $entry): DigestItemData => new DigestItemData(
                subject: $this->lineOf($entry, $label),
                url: is_string($entry->payload['url'] ?? null) ? $entry->payload['url'] : null,
            ), $input->entries),
        );
    }

    private function lineOf(NoticeSummaryEntry $entry, string $label): string
    {
        $line = $entry->payload['summaryLine'] ?? null;

        if (is_string($line) && $line !== '') {
            return $line;
        }

        $title = $entry->payload['title'] ?? null;

        if (is_string($title) && $title !== '') {
            $params = $entry->payload['titleParams'] ?? [];

            return __($title, is_array($params) ? array_filter($params, is_scalar(...)) : []);
        }

        return __($label);
    }
}
