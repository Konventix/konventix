<?php

declare(strict_types=1);

namespace Konventix\Competition\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Competition\Database\Factories\CompetitionPauseFactory;
use Konventix\Competition\Enums\PauseKind;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * A pause on the competition board (board design §4.2).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property string $label
 * @property CarbonInterface $starts_at
 * @property CarbonInterface $ends_at
 * @property PauseKind $kind
 * @property string|null $slow_factor decimal as string
 * @property string|null $agenda_item_id
 */
class CompetitionPause extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<CompetitionPauseFactory> */
    use HasFactory, HasUlids;

    protected $table = 'competition_pauses';

    protected $fillable = ['event_id', 'label', 'starts_at', 'ends_at', 'kind', 'slow_factor', 'agenda_item_id'];

    public function isFromAgenda(): bool
    {
        return $this->agenda_item_id !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'kind' => PauseKind::class,
            'slow_factor' => 'decimal:2',
        ];
    }

    protected static function newFactory(): CompetitionPauseFactory
    {
        return CompetitionPauseFactory::new();
    }
}
