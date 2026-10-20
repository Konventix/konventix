<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Konventix\Messaging\Database\Factories\MailBounceFactory;
use Konventix\Platform\Models\Concerns\BelongsToBrand;

/**
 * One bounce collected from a bounce mailbox and attributed to one delivery
 * (#562 §6.1). Part of the delivery log: 12 months by `received_at` (D18),
 * exported and erased with the person (§11), moved on an account merge (D26).
 *
 * @property string $id
 * @property string $brand_id
 * @property string $message_id
 * @property string|null $recipient_id
 * @property string $address
 * @property string $kind
 * @property string|null $status_code
 * @property string $source
 * @property string|null $diagnostic
 * @property string $mailbox
 * @property string $bounce_key
 * @property string|null $suppression_id
 * @property CarbonImmutable $received_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class MailBounce extends Model
{
    use BelongsToBrand;

    /** @use HasFactory<MailBounceFactory> */
    use HasFactory, HasUlids;

    protected $table = 'messaging_mail_bounces';

    protected $fillable = [
        'message_id',
        'recipient_id',
        'address',
        'kind',
        'status_code',
        'source',
        'diagnostic',
        'mailbox',
        'bounce_key',
        'suppression_id',
        'received_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
        ];
    }

    protected static function newFactory(): MailBounceFactory
    {
        return MailBounceFactory::new();
    }
}
