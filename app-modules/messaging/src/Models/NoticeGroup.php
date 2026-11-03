<?php

declare(strict_types=1);

namespace Konventix\Messaging\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A named list of people per operator that chain stages can name (#649 AP3,
 * the generic form of Support's escalation groups, #495). The members live in
 * `messaging_notice_group_members`, a composite-key table without a model;
 * `Notices\NoticeGroupWriter` writes it with the query builder. Operator-wide,
 * so not brand-scoped; `operator_id` is a plain ULID of another module
 * (ADR-0014).
 *
 * @property string $id
 * @property string $operator_id
 * @property string $name
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class NoticeGroup extends Model
{
    use HasUlids;

    protected $table = 'messaging_notice_groups';

    protected $fillable = [
        'operator_id',
        'name',
    ];
}
