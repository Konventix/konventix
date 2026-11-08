<?php

declare(strict_types=1);

namespace Konventix\Event\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * The LAN details of one event and its "not listed in LAN directories" switch
 * (D-PUB-01, D-PUB-02, #757): an optional record, at most one per event.
 * The policy columns are the LAN Party Publishing Standard's 0-15 bitsets
 * (`Publishing\LanDetailOptions` names the flags).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $event_id
 * @property bool $not_listed
 * @property int $attendance_mode
 * @property int $sleeping
 * @property bool $has_showers
 * @property int $alcohol_policy
 * @property int $smoking_policy
 * @property int $age_policy
 * @property int $food_policy
 * @property int|null $network_mbps
 * @property int|null $internet_mbps
 * @property int|null $wifi_mbps
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EventLanDetails extends Model
{
    use BelongsToBrand, HasUlids;

    protected $table = 'event_lan_details';

    protected $fillable = [
        'not_listed',
        'attendance_mode',
        'sleeping',
        'has_showers',
        'alcohol_policy',
        'smoking_policy',
        'age_policy',
        'food_policy',
        'network_mbps',
        'internet_mbps',
        'wifi_mbps',
    ];

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'not_listed' => 'boolean',
            'attendance_mode' => 'integer',
            'sleeping' => 'integer',
            'has_showers' => 'boolean',
            'alcohol_policy' => 'integer',
            'smoking_policy' => 'integer',
            'age_policy' => 'integer',
            'food_policy' => 'integer',
            'network_mbps' => 'integer',
            'internet_mbps' => 'integer',
            'wifi_mbps' => 'integer',
        ];
    }
}
