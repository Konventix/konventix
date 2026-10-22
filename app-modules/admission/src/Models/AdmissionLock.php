<?php

declare(strict_types=1);

namespace Konventix\Admission\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Konventix\Admission\Database\Factories\AdmissionLockFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * Another module's hold on one admission (D-ADM-08, ADR-0085): while a row
 * exists, `AssignHolder`, `UnassignHolder`, `ClaimAdmission` and
 * `IssueAdmissionClaimLink` refuse with `AdmissionLockedException`, naming
 * the `label`. Cancellation, refund and revocation are never refused; they
 * delete the rows (`Actions\ReleaseLocksOfRevokedAdmission`).
 *
 * Written only by `Actions\LockAdmission` and the two release Actions, off
 * Platform's `AdmissionLockRequested` / `AdmissionLockReleased`. A row has
 * no lifecycle beyond existing: releasing deletes it.
 *
 * @property string $id
 * @property string $brand_id
 * @property string $admission_id
 * @property string $origin_module
 * @property string $reason
 * @property string $reference_id
 * @property string $label
 * @property Carbon|null $created_at
 */
class AdmissionLock extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<AdmissionLockFactory> */
    use HasFactory, HasUlids;

    public const null UPDATED_AT = null;

    protected $fillable = [
        'admission_id',
        'origin_module',
        'reason',
        'reference_id',
        'label',
    ];

    protected static function newFactory(): AdmissionLockFactory
    {
        return AdmissionLockFactory::new();
    }
}
