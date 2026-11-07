<?php

declare(strict_types=1);

namespace Konventix\Commerce\Data;

use Konventix\Commerce\Enums\CouponTargetKind;
use Konventix\Platform\Data\TargetOptionData;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/** An event in a console filter or picker: its id and name, whatever else the event sources know of it stays behind. */
#[TypeScript]
final class CommerceEventOptionData extends Data
{
    public function __construct(
        public readonly string $id,
        public readonly string $name,
    ) {}

    /**
     * @param  list<array{id: string, name: string}>  $events  `ConsoleEventSources::eventsFor()`'s answer
     * @return list<self>
     */
    public static function ofEvents(array $events): array
    {
        $options = [];

        foreach ($events as $event) {
            $options[] = new self($event['id'], $event['name']);
        }

        return $options;
    }

    /**
     * The event entries of a coupon target picker's options.
     *
     * @param  list<TargetOptionData>  $options
     * @return list<self>
     */
    public static function ofTargetOptions(array $options): array
    {
        $events = [];

        foreach ($options as $option) {
            if ($option->kind === CouponTargetKind::Event->value) {
                $events[] = new self($option->id, $option->label);
            }
        }

        return $events;
    }
}
