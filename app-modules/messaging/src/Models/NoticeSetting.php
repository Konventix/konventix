<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Konventix\Messaging\Notices\NoticeDelivery;

/**
 * An operator's delivery mode for one notice type (D-NTF-05). Absence of a
 * row means the type's declared default; a row only records a deviation.
 *
 * @property string $id
 * @property string $operator_id
 * @property string $notice_type
 * @property NoticeDelivery $delivery_mode
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class NoticeSetting extends Model
{
    use HasUlids;

    protected $table = 'messaging_notice_settings';

    protected $fillable = [
        'operator_id',
        'notice_type',
        'delivery_mode',
    ];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'delivery_mode' => NoticeDelivery::class,
        ];
    }
}
