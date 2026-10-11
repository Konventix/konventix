<?php

declare(strict_types=1);

namespace Konventix\Commerce\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Commerce's read model of Admission's issued admissions (#360). Fed by
 * `AdmissionIssued` (and `AdmissionOwnershipAnnounced` for the backfill),
 * emptied by `AdmissionRevoked`. Crew admissions (no registration) are not
 * projected.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $admission_id
 * @property string $registration_id
 * @property string $ticket_reference
 * @property Carbon $issued_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class IssuedAdmission extends Model
{
    use BelongsToBrand;
    use HasUlids;

    protected $table = 'commerce_issued_admissions';

    protected $fillable = [
        'admission_id',
        'registration_id',
        'ticket_reference',
        'issued_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'issued_at' => 'datetime',
        ];
    }
}
