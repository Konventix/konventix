<?php

declare(strict_types=1);

namespace Konventix\Messaging\Actions;

use BackedEnum;
use Carbon\CarbonImmutable;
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
 * Adds an exception to the on-call pattern (#649 AP6, D-NTF-10): inside the
 * range the named people are on call instead of the pattern (a swap, a
 * holiday, an event weekend). No people is an explicit gap, nobody on call
 * (D-NTF-11); it is stored as one row without a person. The range is a pair
 * of instants; the page converts what the operator typed from the roster's
 * zone.
 */
final class AddOnCallOverride implements AuthorizesRows, AuthorizingAction
{
    use ChecksNoticeChainOperator;
    use SerialisesNoticeChainEdits;

    public const int MAX_DAYS = 366;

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
     * @param  list<string>  $userIds  empty: nobody is on call in the range
     */
    public function handle(string $operatorId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, array $userIds, ?string $note): void
    {
        $userIds = array_values(array_unique($userIds));
        $note = $note === null || trim($note) === '' ? null : trim($note);
        $errors = [];

        if (! $endsAt->gt($startsAt)) {
            $errors['endsAt'] = __('The end has to be after the start.');
        } elseif ($startsAt->diffInDays($endsAt) > self::MAX_DAYS) {
            $errors['endsAt'] = __('An exception covers at most :max days.', ['max' => self::MAX_DAYS]);
        }

        if (count($userIds) > SaveOnCallPattern::MAX_PEOPLE) {
            $errors['userIds'] = __('Pick at most :max people.', ['max' => SaveOnCallPattern::MAX_PEOPLE]);
        } elseif (array_diff($userIds, array_keys($this->directory->namesFor($userIds))) !== []) {
            $errors['userIds'] = __('Pick existing accounts.');
        }

        if ($note !== null && mb_strlen($note) > 255) {
            $errors['note'] = __('At most :max characters.', ['max' => 255]);
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($operatorId, $startsAt, $endsAt, $userIds, $note): void {
            $this->serialiseNoticeChains($operatorId);

            $now = now();

            DB::table('messaging_on_call_overrides')->insert(array_map(fn (?string $userId): array => [
                'id' => (string) Str::ulid(),
                'operator_id' => $operatorId,
                'starts_at' => $startsAt->utc(),
                'ends_at' => $endsAt->utc(),
                'user_id' => $userId,
                'note' => $note,
                'created_at' => $now,
                'updated_at' => $now,
            ], $userIds === [] ? [null] : $userIds));

            $this->audit->record(
                action: 'messaging.on-call-override.added',
                subjectId: $operatorId,
                context: [
                    'starts_at' => $startsAt->utc()->toIso8601String(),
                    'ends_at' => $endsAt->utc()->toIso8601String(),
                    'people' => count($userIds),
                ],
            );
        });
    }
}
