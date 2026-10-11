<?php

declare(strict_types=1);

namespace Konventix\Sponsoring\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A competition as Sponsoring knows it (competition sponsors and prizes
 * design §3, ADR-0004): the brand a selection must stay inside, the event
 * whose end decides D-SPO-04 for it, and the name and status the console
 * page is headed with.
 *
 * No factory: rows exist only through `Listeners\ProjectCompetitionSummary`,
 * so a test announces the competition (`sponsoringCompetition()`).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $competition_id
 * @property string $event_id
 * @property string $name
 * @property string $status
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class CompetitionSummary extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'sponsoring_competition_summaries';

    protected $fillable = ['competition_id', 'event_id', 'name', 'status'];

    /** Competition's `cancelled`, spelled as its backing value (ADR-0004). */
    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }
}
