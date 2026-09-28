<?php

declare(strict_types=1);

namespace Konventix\Staffing\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Staffing\Database\Factories\StafferProfileFactory;

/**
 * A person as Staffing knows them (design §3.1), projected from Identity's
 * `UserRegistered` and `UserProfileUpdated` by
 * `Listeners\ProjectStafferProfile` (ADR-0004).
 *
 * Keyed by the account's own ULID, so no `HasUlids`, and not brand-owned:
 * accounts are operator-global (ADR-0016). `listed` mirrors the account's
 * "listed in attendees" choice.
 *
 * @property string $id
 * @property string $display_name
 * @property string|null $username
 * @property string $email
 * @property bool $listed
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class StafferProfile extends Model
{
    /** @use HasFactory<StafferProfileFactory> */
    use HasFactory;

    public $incrementing = false;

    protected $table = 'staffer_profiles';

    protected $keyType = 'string';

    protected $fillable = ['id', 'display_name', 'username', 'email', 'listed'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['listed' => 'boolean'];
    }

    protected static function newFactory(): StafferProfileFactory
    {
        return StafferProfileFactory::new();
    }
}
