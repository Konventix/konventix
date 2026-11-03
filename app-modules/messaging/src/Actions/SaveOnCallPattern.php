<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Messaging\Actions\Concerns\ChecksNoticeChainOperator;
use Konventix\Messaging\Actions\Concerns\SerialisesNoticeChainEdits;
use Konventix\Messaging\Enums\Permission;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Platform\Users\UserDirectory;

/**
 * Replaces an operator's weekly on-call pattern as a whole (#649 AP6,
 * D-NTF-10): each slot is a weekday (ISO 1-7), a start, an end and one or
 * more people; an end at or before the start runs past midnight into the next
 * day, an end equal to the start is refused as an empty slot. The slots are
 * stored one row per person. Every account must be one the directory knows —
 * the ids arrive from a browser. A refusal leaves the previous pattern
 * untouched; the roster is read when a stage fires, so a save applies to the
 * next stage that fires.
 */
final class SaveOnCallPattern implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;
    use SerialisesNoticeChainEdits;

    public const int MAX_SLOTS = 100;

    public const int MAX_PEOPLE = 20;

    public function __construct(
        private readonly UserDirectory $directory,
        private readonly AuditRecorder $audit,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManageNoticeChains;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        $operatorId = $arguments['operatorId'] ?? $arguments[0] ?? null;

        return $this->mayActForOperator($actor, is_string($operatorId) ? $operatorId : null);
    }

    /**
     * @param  list<array{weekday: int, startsAt: string, endsAt: string, userIds: list<string>}>  $slots  times as `H:i`
     */
    public function handle(string $operatorId, array $slots): void
    {
        if (count($slots) > self::MAX_SLOTS) {
            throw ValidationException::withMessages(['slots' => __('At most :max slots.', ['max' => self::MAX_SLOTS])]);
        }

        DB::transaction(function () use ($operatorId, $slots): void {
            $this->serialiseNoticeChains($operatorId);

            $errors = $this->errorsFor($slots);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            DB::table('messaging_on_call_slots')->where('operator_id', $operatorId)->delete();

            $now = now();
            $rows = [];

            foreach ($slots as $slot) {
                foreach (array_values(array_unique($slot['userIds'])) as $userId) {
                    $rows[] = [
                        'id' => (string) Str::ulid(),
                        'operator_id' => $operatorId,
                        'weekday' => $slot['weekday'],
                        'starts_at_time' => $slot['startsAt'],
                        'ends_at_time' => $slot['endsAt'],
                        'user_id' => $userId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            if ($rows !== []) {
                DB::table('messaging_on_call_slots')->insert($rows);
            }

            // Inside the transaction: a save that is not audited is rolled back.
            $this->audit->record(
                action: 'messaging.on-call-pattern.saved',
                subjectId: $operatorId,
                context: ['slots' => count($slots), 'assignments' => count($rows)],
            );
        });
    }

    /**
     * @param  list<array{weekday: int, startsAt: string, endsAt: string, userIds: list<string>}>  $slots
     * @return array<string, string>
     */
    private function errorsFor(array $slots): array
    {
        $known = $this->directory->namesFor(array_values(array_unique(array_merge([], ...array_column($slots, 'userIds')))));
        $errors = [];

        foreach ($slots as $index => $slot) {
            if ($slot['weekday'] < 1 || $slot['weekday'] > 7) {
                $errors["slots.{$index}.weekday"] = __('Pick a weekday.');
            }

            foreach (['startsAt', 'endsAt'] as $field) {
                if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $slot[$field]) !== 1) {
                    $errors["slots.{$index}.{$field}"] = __('Enter a time as HH:MM.');
                }
            }

            if (! isset($errors["slots.{$index}.startsAt"], $errors["slots.{$index}.endsAt"]) && $slot['startsAt'] === $slot['endsAt'] && $slot['startsAt'] !== '00:00') {
                $errors["slots.{$index}.endsAt"] = __('A slot needs a start and an end that differ (00:00 to 00:00 is the whole day).');
            }

            if ($slot['userIds'] === [] || count($slot['userIds']) > self::MAX_PEOPLE) {
                $errors["slots.{$index}.userIds"] = __('Pick between 1 and :max people.', ['max' => self::MAX_PEOPLE]);
            } elseif (array_diff($slot['userIds'], array_keys($known)) !== []) {
                $errors["slots.{$index}.userIds"] = __('Pick existing accounts.');
            }
        }

        return $errors;
    }
}
