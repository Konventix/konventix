<?php

declare(strict_types=1);

namespace Konventix\Resources\Enums;

/**
 * The two moments a row ticket's holders without a seat are reminded
 * (D-RES-13): seven days and one day before the event starts, at 09:00 on the
 * event's own clock (`Support\RowReminderClock`). The value is what
 * `resource_row_reminders.stage` stores and `resource_row_reminders_total`
 * labels.
 */
enum RowReminderStage: string
{
    case SevenDays = '7d';
    case OneDay = '1d';

    public function daysBefore(): int
    {
        return match ($this) {
            self::SevenDays => 7,
            self::OneDay => 1,
        };
    }

    /**
     * The later stage first: of the stages whose morning has come, the latest
     * is the one that counts.
     *
     * @return list<self>
     */
    public static function latestFirst(): array
    {
        return [self::OneDay, self::SevenDays];
    }
}
