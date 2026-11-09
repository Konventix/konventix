<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One level of the badge rules (#759, D-BDG-16, D-BDG-20). `label_enabled`
 * NULL inherits; `fields` (brand and event levels only) is the per-field mode
 * table, NULL inherits. See `Labels\BadgePolicy` for the resolution order.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $rule_key
 * @property string $scope
 * @property string|null $event_id
 * @property string|null $registration_type_id
 * @property bool|null $label_enabled
 * @property array<string, array{mode: string, default: bool}>|null $fields
 * @property bool|null $a6_enabled
 * @property list<string>|null $a6_routes
 * @property string|null $a6_media_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class BadgeRule extends Model
{
    use BelongsToBrand;
    use HasUlids;

    public const string BRAND = 'brand';

    public const string CREW = 'crew';

    public const string EVENT = 'event';

    public const string TYPE = 'type';

    public const string EVENT_CREW = 'event_crew';

    protected $table = 'admission_badge_rules';

    protected $fillable = ['rule_key', 'scope', 'event_id', 'registration_type_id', 'label_enabled', 'fields', 'a6_enabled', 'a6_routes', 'a6_media_id'];

    public static function keyFor(string $scope, ?string $eventId = null, ?string $typeId = null): string
    {
        return match ($scope) {
            self::BRAND => 'brand',
            self::CREW => 'crew',
            self::EVENT => 'event:'.$eventId,
            self::EVENT_CREW => 'event_crew:'.$eventId,
            default => 'type:'.$eventId.':'.$typeId,
        };
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['label_enabled' => 'boolean', 'fields' => 'array', 'a6_enabled' => 'boolean', 'a6_routes' => 'array'];
    }
}
