<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

/**
 * How a ticket says where its holder sits (ADR-0090, #615), once, for the
 * ticket page, the PDF, the attendee list and the check-in desk's list — so
 * the four never word a row ticket's seat four ways.
 *
 * - A place in a row: "Reihe 3, Platz 4" — the row's own label (the organiser
 *   names it; "Reihe 3" is the default) and the place's label.
 * - A place in no row: the place's label, as it always was.
 * - A row ticket whose holder has not chosen a seat yet — the registration
 *   holds a whole row and none of it is tied to this ticket:
 *   "Reihe 3 – Platz noch nicht gewählt". The row is the one thing that is
 *   true of every holder of that ticket group; the places are never listed
 *   (a row of ten is not "the seats of one ticket").
 *
 * Words are looked up when asked for, inside the caller's locale window (the
 * PDF renders each page in its holder's locale); the row label is the
 * organiser's own text and is never translated.
 */
final class SeatWording
{
    /**
     * The words for a ticket's seat from the facts the read models hold: a
     * place (in a row or not), or a row with no place yet. Null when there is
     * neither.
     */
    public static function of(?string $rowLabel, ?string $placeLabel): ?string
    {
        return match (true) {
            $placeLabel !== null => self::picked($rowLabel, $placeLabel),
            $rowLabel !== null && $rowLabel !== '' => self::unpicked($rowLabel),
            default => null,
        };
    }

    /** "Reihe 3, Platz 4"; the place alone when it is in no row. */
    public static function picked(?string $rowLabel, string $placeLabel): string
    {
        if ($rowLabel === null || $rowLabel === '') {
            return $placeLabel;
        }

        return __(':row, place :place', ['row' => $rowLabel, 'place' => $placeLabel]);
    }

    /** "Reihe 3 – Platz noch nicht gewählt". */
    public static function unpicked(string $rowLabel): string
    {
        return __(':row – place not chosen yet', ['row' => $rowLabel]);
    }

    /**
     * The row all of a registration's unbound places are in, or null: they
     * must be there, all in one row, and the row must have a name. Anything
     * else — a "+1 table", places of two rows, a place in no row — keeps the
     * list of places the ticket has always shown for them.
     *
     * @param  iterable<object{seat_row_id: ?string, seat_row_label: ?string}>  $seats
     */
    public static function singleRowOf(iterable $seats): ?string
    {
        $rowId = null;
        $label = null;

        foreach ($seats as $seat) {
            if ($seat->seat_row_id === null || $seat->seat_row_id === '' || $seat->seat_row_label === null || $seat->seat_row_label === '') {
                return null;
            }

            if ($rowId !== null && $rowId !== $seat->seat_row_id) {
                return null;
            }

            $rowId = $seat->seat_row_id;
            $label = $seat->seat_row_label;
        }

        return $label;
    }
}
