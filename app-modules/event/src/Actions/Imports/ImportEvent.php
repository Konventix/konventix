<?php

declare(strict_types=1);

namespace Konventix\Event\Actions\Imports;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Konventix\Event\Data\Imports\ImportEventData;
use Konventix\Event\Enums\EventLifecycleState;
use Konventix\Event\Models\Event;
use Konventix\Event\Support\EventStateAnnouncer;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Authorization\DryRunSafe;
use Konventix\Platform\Enums\Permission;
use Konventix\Platform\ExternalReferences\ExternalReferences;
use Konventix\Platform\Imports\BatchItemResult;
use Konventix\Platform\Models\Brand;

/**
 * One external event, created straight into its final lifecycle state
 * (`published` or `concluded`) without the transitions in between, then
 * announced via `EventStateAnnouncer` (no `EventCreated`). Timestamps default to the event's own dates;
 * registration types are a separate import.
 *
 * DryRunSafe: only a row is written.
 */
final class ImportEvent implements AuthorizingAction, DryRunSafe
{
    public const string ENTITY = 'event.event';

    public static function capability(): BackedEnum
    {
        return Permission::ImportData;
    }

    public function handle(Brand $brand, string $source, ImportEventData $data, int $index): BatchItemResult
    {
        $claim = app(ExternalReferences::class)->claim(
            $source, self::ENTITY, $data->reference, (string) $brand->getKey(),
            fn (): string => $this->create($data),
        );

        return $claim->created
            ? BatchItemResult::created($index, $claim->id, $data->reference)
            : BatchItemResult::existing($index, $claim->id, $data->reference);
    }

    private function create(ImportEventData $data): string
    {
        if (Event::query()->where('slug', $data->slug)->exists()) {
            throw ValidationException::withMessages(['slug' => "The slug {$data->slug} is taken by an event without this reference."]);
        }

        $tz = $data->timezone;
        $startsAt = self::inZone($data->startsAt, $tz);
        $endsAt = self::inZone($data->endsAt, $tz);
        $concluded = $data->state === EventLifecycleState::Concluded;

        $event = Event::create([
            'name' => $data->name,
            'slug' => $data->slug,
            'description' => $data->description,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'timezone' => $data->timezone,
            'state' => $data->state,
            'visibility' => $data->visibility,
            'published_at' => $data->publishedAt !== null ? self::instant($data->publishedAt, $tz) : self::instant($startsAt, $tz),
            'concluded_at' => $concluded ? ($data->concludedAt !== null ? self::instant($data->concludedAt, $tz) : self::instant($endsAt, $tz)) : null,
        ]);

        // Created straight into its final state, so nothing announced it:
        // announce what exists now (never EventCreated) for the read models
        // in other modules, exactly as `event:replay-details --with-state`.
        EventStateAnnouncer::announce($event, withState: true);

        return (string) $event->getKey();
    }

    /**
     * The moment the import clock is frozen at for an item: its publication
     * (else start) instant, read in the event's zone exactly as `handle()`
     * stores it, but never later than now — an unpublished upcoming event
     * must not freeze the clock in the future.
     */
    public static function clockFor(string $value, string $timezone): CarbonImmutable
    {
        return min(self::instant($value, $timezone), CarbonImmutable::now());
    }

    private static function instant(string $value, string $timezone): CarbonImmutable
    {
        return self::parse($value, $timezone)->utc();
    }

    /**
     * Without an offset the time is wall clock in the event's zone; with an
     * offset or Z it is converted into that zone.
     */
    private static function parse(string $value, string $timezone): CarbonImmutable
    {
        $hasOffset = preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', trim($value)) === 1;

        return $hasOffset ? CarbonImmutable::parse($value)->setTimezone($timezone) : CarbonImmutable::parse($value, $timezone);
    }

    private static function inZone(string $value, string $timezone): string
    {
        return self::parse($value, $timezone)->format('Y-m-d H:i:s');
    }
}
