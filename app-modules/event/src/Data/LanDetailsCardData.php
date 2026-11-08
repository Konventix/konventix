<?php

declare(strict_types=1);

namespace Konventix\Event\Data;

use Konventix\Event\Models\Event;
use Konventix\Event\Publishing\LanDetailOptions;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What the event edit page's "LAN details" card is given (D-PUB-01, #757):
 * the saved values and the bitset questions with their flags. Sent only
 * while the event's brand has LPPS switched on.
 */
#[TypeScript]
final class LanDetailsCardData extends Data
{
    /** @param list<LanDetailFieldData> $fields */
    public function __construct(
        public readonly string $eventId,
        public readonly LanDetailsData $details,
        #[DataCollectionOf(LanDetailFieldData::class)]
        public readonly array $fields,
    ) {}

    public static function ofEvent(Event $event): self
    {
        $fields = [];

        foreach (LanDetailOptions::PROPERTIES as $property => [$field, $label]) {
            $options = [];

            foreach (LanDetailOptions::FLAGS[$field] as $value => $flagLabel) {
                $options[] = new LanDetailOptionData($value, $flagLabel);
            }

            $fields[] = new LanDetailFieldData($property, $label, $options);
        }

        return new self((string) $event->getKey(), LanDetailsData::ofRow($event->lanDetails), $fields);
    }
}
