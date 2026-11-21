<?php

declare(strict_types=1);

namespace Konventix\Admission\Support;

use Illuminate\Support\Facades\DB;

/**
 * The next collector number of an event's tickets (#824): 1, 2, 3, ... per
 * event, never reused, so a revoked ticket keeps its number.
 *
 * One atomic upsert on `admission_event_serials`: the first ticket of an event
 * inserts the counter at 1, every later one increments it, and the row lock
 * the statement takes is held until the issuing transaction commits — two
 * purchases for the same event can never be handed the same number, and a
 * rolled-back issue gives its number back. `admissions (event_id, serial)` is
 * unique as the invariant behind it. Call it only inside the transaction that
 * writes the admission; the lock is the whole point.
 *
 * Every purchase of an event queues on that one row until it commits. The
 * issuing transactions are short (rows and events, no outside call), and the
 * wait is the price of numbers without gaps.
 */
final class NextAdmissionSerial
{
    public function forEvent(string $eventId, string $brandId): int
    {
        $rows = DB::select(<<<'SQL'
            INSERT INTO admission_event_serials (event_id, brand_id, last_serial, created_at, updated_at)
            VALUES (?, ?, 1, NOW(), NOW())
            ON CONFLICT (event_id) DO UPDATE
                SET last_serial = admission_event_serials.last_serial + 1, updated_at = NOW()
            RETURNING last_serial
        SQL, [$eventId, $brandId]);

        return (int) $rows[0]->last_serial;
    }
}
