<?php

declare(strict_types=1);

namespace Konventix\Commerce\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Commerce\Actions\Concerns\ChecksConsoleOperator;
use Konventix\Commerce\Enums\Permission;
use Konventix\Commerce\Models\BookkeepingSettings;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\Query;

/**
 * The operator's DATEV settings row (argument `[0]`: the operator ULID, the
 * admin host's `OperatorContext::id()`). Per operator, not per brand
 * (ADR-0040), so the row rule is the operator rule: only an operator user of
 * that very operator reads it; anyone else's builder matches nothing. Also
 * the bookkeeping console's capability check — the journal itself
 * (`CollectDocumentJournal`) is assembled from several tables and cannot be
 * one builder, so every bookkeeping method asks this Query first.
 *
 * @implements Query<BookkeepingSettings>
 */
final class BookkeepingSettingsQuery implements Query
{
    use ChecksConsoleOperator;

    public static function capability(): BackedEnum
    {
        return Permission::ExportBookkeeping;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        $operatorId = (string) ($arguments[0] ?? '');

        $rows = BookkeepingSettings::query()->where('operator_id', $operatorId);

        return $this->mayActOnOperator($actor, $operatorId) ? $rows : $rows->whereRaw('1 = 0');
    }
}
