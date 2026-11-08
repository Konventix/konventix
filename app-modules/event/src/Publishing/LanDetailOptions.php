<?php

declare(strict_types=1);

namespace Konventix\Event\Publishing;

/**
 * The flags of the LAN Party Publishing Standard v2's bitsets (D-PUB-01,
 * #757), as the standard's README names them: the value of each flag is a
 * power of two, a field holds their sum (0 = not arranged), and the schema
 * allows 0-15, so the fourth flag (8) is the highest in use. The labels are
 * English source strings; the console shows them through `$t()`.
 *
 * Attendance mode lists 8 as "reserved for future use": it is not offered.
 */
final class LanDetailOptions
{
    /**
     * Field (the document's property name) => flag value => label.
     *
     * @var array<string, array<int, string>>
     */
    public const array FLAGS = [
        'eventAttendanceMode' => [1 => 'In person', 2 => 'Online', 4 => 'Hybrid (in person and online)'],
        'sleeping' => [1 => 'Not overnight', 2 => 'Private rooms', 4 => 'Shared room', 8 => 'Camping'],
        'alcoholPolicy' => [1 => 'Not allowed', 2 => 'BYOB permitted', 4 => 'Sold on premises', 8 => 'Designated area only'],
        'smokingPolicy' => [1 => 'Not allowed', 2 => 'Designated outdoor area', 4 => 'Designated indoor area', 8 => 'Vaping permitted'],
        'agePolicy' => [1 => 'Guardian required for minors', 2 => 'Minimum age 12', 4 => 'Minimum age 16', 8 => 'Minimum age 18'],
        'foodPolicy' => [1 => 'No outside food', 2 => 'Bring your own permitted', 4 => 'Food sold on site', 8 => 'Free food provided'],
    ];

    /**
     * The form property (`LanDetailsData`) => the document property and the
     * card's label for it, in the order the card draws them.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const array PROPERTIES = [
        'attendanceMode' => ['eventAttendanceMode', 'How it is attended'],
        'sleeping' => ['sleeping', 'Sleeping'],
        'alcoholPolicy' => ['alcoholPolicy', 'Alcohol'],
        'smokingPolicy' => ['smokingPolicy', 'Smoking'],
        'agePolicy' => ['agePolicy', 'Age'],
        'foodPolicy' => ['foodPolicy', 'Food'],
    ];

    /** Which bits a field may carry. */
    public static function maskOf(string $field): int
    {
        return array_sum(array_keys(self::FLAGS[$field] ?? []));
    }
}
