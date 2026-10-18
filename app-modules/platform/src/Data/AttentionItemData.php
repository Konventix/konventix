<?php

declare(strict_types=1);

namespace Konventix\Platform\Data;

use Konventix\Platform\Dashboard\AttentionItem;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One "needs attention" line as the page renders it (#503). `oldestAt` is
 * an instant (`toIso8601String()`, UTC); the page prints it with
 * `formatDateTime()` in the reader's zone.
 */
#[TypeScript]
final class AttentionItemData extends Data
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int $count,
        public readonly ?string $oldestAt,
        public readonly string $url,
        public readonly string $severity,
    ) {}

    public static function ofItem(AttentionItem $item): self
    {
        return new self(
            key: $item->key,
            label: $item->label,
            count: $item->count,
            oldestAt: $item->oldestAt?->utc()->toIso8601String(),
            url: $item->url,
            severity: $item->severity,
        );
    }

    /**
     * @param  list<AttentionItem>  $items
     * @return list<self>
     */
    public static function listOf(array $items): array
    {
        return array_map(self::ofItem(...), $items);
    }
}
