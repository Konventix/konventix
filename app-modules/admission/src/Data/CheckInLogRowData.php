<?php

declare(strict_types=1);

namespace Konventix\Admission\Data;

use Carbon\CarbonImmutable;
use Konventix\Admission\Enums\CheckInRejectionReason;
use Konventix\Admission\Enums\CheckInResult;
use Konventix\Admission\Enums\CheckpointKind;
use Konventix\Admission\Models\CheckIn;
use Konventix\Admission\Queries\CheckInLogQuery;
use Konventix\Admission\Support\TicketReference;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\LiteralTypeScriptType;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One row of the console's check-in log (entrance PWA design §4.5): every
 * check-in of the event, accepted, rejected or undone, with who took it (the
 * door device and name tag, or the console user) and who undid it.
 * `scannedAt` and `cancelledAt` are UTC instants; the page shows them in the
 * event's timezone.
 *
 * @phpstan-import-type LogRow from CheckInLogQuery
 */
#[TypeScript]
final class CheckInLogRowData extends Data
{
    /**
     * @param  list<CheckInLogAnswerData>  $answers
     */
    public function __construct(
        public readonly string $id,
        public readonly string $scannedAt,
        #[LiteralTypeScriptType("'in' | 'out'")]
        public readonly string $direction,
        #[LiteralTypeScriptType("'accepted' | 'rejected'")]
        public readonly string $result,
        public readonly ?string $reason,
        #[LiteralTypeScriptType("'door' | 'console'")]
        public readonly string $source,
        public readonly ?string $checkpointName,
        public readonly ?string $deviceLabel,
        public readonly ?string $consoleUserName,
        public readonly ?string $consoleUserUsername,
        public readonly ?string $nameTag,
        public readonly ?string $holderName,
        public readonly ?string $holderUsername,
        public readonly ?string $ticketReference,
        public readonly array $answers,
        public readonly ?string $cancelledAt,
        public readonly ?string $cancelledByDeviceLabel,
        public readonly ?string $cancelledByNameTag,
    ) {}

    /**
     * From a `CheckIn` the log's Query returned: its raw attributes are the
     * selected columns, uncast, exactly the `LogRow` the old query builder
     * produced, so `ofRow()` maps them unchanged.
     *
     * @param  array<string, string>  $eventLabels  the event's current door checks, key => label
     */
    public static function ofCheckIn(CheckIn $row, array $eventLabels = []): self
    {
        /** @var LogRow $raw */
        $raw = self::asObject($row->getAttributes());

        return self::ofRow($raw, $eventLabels);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function asObject(array $attributes): object
    {
        return (object) $attributes;
    }

    /**
     * From a row of `Queries\CheckInLogQuery`.
     *
     * @param  LogRow  $row
     * @param  array<string, string>  $eventLabels  the event's current door checks, key => label
     */
    public static function ofRow(object $row, array $eventLabels = []): self
    {
        $console = $row->checkpoint_kind === CheckpointKind::Console->value;
        $rejected = $row->result === CheckInResult::Rejected->value;

        $answers = [];
        $decoded = is_string($row->conditions_checked)
            ? json_decode($row->conditions_checked, true)
            : $row->conditions_checked;

        $typeLabels = [];
        $conditions = is_string($row->entry_conditions) ? json_decode($row->entry_conditions, true) : $row->entry_conditions;

        foreach (is_array($conditions) ? $conditions : [] as $condition) {
            if (is_array($condition) && is_string($condition['key'] ?? null) && is_string($condition['label'] ?? null)) {
                $typeLabels[$condition['key']] = $condition['label'];
            }
        }

        foreach (is_array($decoded) ? $decoded : [] as $answer) {
            if (! is_array($answer) || ! isset($answer['key'], $answer['outcome'])) {
                continue;
            }

            // Answers written before the event checks existed carry no source.
            $source = ($answer['source'] ?? 'type') === 'event' ? 'event' : 'type';
            $key = (string) $answer['key'];

            $answers[] = new CheckInLogAnswerData(
                key: $key,
                outcome: (string) $answer['outcome'],
                source: $source,
                label: ($source === 'event' ? $eventLabels : $typeLabels)[$key] ?? null,
            );
        }

        return new self(
            id: $row->id,
            scannedAt: CarbonImmutable::parse($row->scanned_at, 'UTC')->toIso8601String(),
            direction: $row->direction,
            result: $row->result,
            reason: $rejected && $row->reason_code !== null
                ? (CheckInRejectionReason::tryFrom($row->reason_code)?->consoleSentence($row->direction) ?? $row->reason_code)
                : null,
            source: $console ? 'console' : 'door',
            checkpointName: $row->checkpoint_name,
            deviceLabel: $row->device_label,
            consoleUserName: $console ? $row->actor_name : null,
            consoleUserUsername: $console ? $row->actor_username : null,
            nameTag: $row->tag_name ?? $row->operator_label,
            holderName: $row->holder_name,
            holderUsername: $row->holder_username,
            ticketReference: $row->admission_id !== null ? TicketReference::of($row->admission_id) : null,
            answers: $answers,
            cancelledAt: $row->cancelled_at !== null ? CarbonImmutable::parse($row->cancelled_at, 'UTC')->toIso8601String() : null,
            cancelledByDeviceLabel: $row->cancelled_device_label,
            cancelledByNameTag: $row->cancel_tag_name ?? $row->cancelled_by_operator_label,
        );
    }
}
