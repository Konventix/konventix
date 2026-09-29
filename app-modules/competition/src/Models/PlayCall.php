<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A call to play (board design §8.5). `bracket` is the round key's display
 * bracket (`group` for a whole group round), `round` null for a block call.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $stage_id
 * @property string|null $bracket
 * @property int|null $round
 * @property string|null $issued_by
 * @property CarbonInterface $issued_at
 */
class PlayCall extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'competition_play_calls';

    protected $fillable = ['stage_id', 'bracket', 'round', 'issued_by', 'issued_at'];

    public function roundKey(): ?string
    {
        return $this->round === null ? null : ($this->bracket ?? '').'|'.$this->round;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['round' => 'integer', 'issued_at' => 'datetime'];
    }
}
