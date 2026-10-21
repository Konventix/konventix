<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The ticket one player of a live entry stands on (D-CMP-39, ADR-0085):
 * Competition's own record of the lock it asked Admission for. One row per
 * person and live entrant, `admission_id` the admission
 * `TicketHolding::admissionIdFor()` named when the person came onto the
 * entry, and the entrant's ULID is the lock's `referenceId`.
 *
 * Why Competition keeps it rather than asking again:
 *
 * - **A member leaving releases only their own lock.** A team entry locks
 *   every member's ticket under the one entrant id; `AdmissionLockReleased`
 *   with an admission id frees exactly that one, and only this row knows it.
 * - **`AdmissionUnlocked` names an admission, not a person.** The reaction
 *   to a revoked or refused ticket (`Actions\RemoveLostTicketHolder`) finds
 *   the player through this row, never through Admission's tables
 *   (ADR-0004), and a row that is gone means the reaction already happened —
 *   the listener's idempotency.
 * - **One live entry per person per competition** (D-CMP-48) is the
 *   table's unique index on (competition, person): the roster Actions read
 *   first and refuse with a sentence, and the index stops the two joins of
 *   one instant that both passed the read.
 *
 * Rows exist only while the entry holds a slot and the competition is
 * neither finished nor cancelled: written and removed by the roster Actions
 * through `Actions\Concerns\LocksEntryTickets`, never by hand. No factory for
 * that reason; a test enters a team instead.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_id
 * @property string $entrant_id
 * @property string $user_id
 * @property string|null $admission_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class EntryTicket extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'competition_entry_tickets';

    /**
     * `brand_id` is absent on purpose: it is stated from the competition with
     * `forceFill()`, never mass-assigned or taken from ambient context
     * (ADR-0010, .ai/rules/models.md).
     */
    protected $fillable = ['competition_id', 'entrant_id', 'user_id', 'admission_id'];
}
