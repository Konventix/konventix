<?php

declare(strict_types=1);

namespace Konventix\Admission\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Admission\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Admission\Actions\Concerns\WritesBadgeRules;
use Konventix\Admission\Data\BadgeFieldRulesData;
use Konventix\Admission\Data\EventBadgeRulesData;
use Konventix\Admission\Enums\Permission;
use Konventix\Admission\Events\AdmissionActionRecorded;
use Konventix\Admission\Labels\BadgeRuleBook;
use Konventix\Admission\Models\BadgeRule;
use Konventix\Admission\Models\EventSummary;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AfterCommit;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Saves an event's badge rule overrides (#759, D-BDG-16, D-BDG-18): the label
 * for the event, its crew and each ticket type, and the field table. Needs the
 * Admission capability `admission.manage-badge-rules` on a brand inside the
 * console scope. Everything not set inherits and leaves no row. A ticket type
 * the event does not have is refused, so a stale form cannot plant a rule.
 * Audited, with the event as subject.
 */
final class SaveEventBadgeRules implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;
    use WritesBadgeRules;

    public static function capability(): BackedEnum
    {
        return Permission::ManageBadgeRules;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    /**
     * @throws ValidationException
     */
    public function handle(EventSummary $event, EventBadgeRulesData $data): void
    {
        $brandId = $event->brand_id;
        $eventId = $event->event_id;
        $known = app(BadgeRuleBook::class)->typesOfEvent($brandId, $eventId);

        $errors = [];

        foreach (array_keys($data->types) as $typeId) {
            if (! isset($known[$typeId])) {
                $errors["types.{$typeId}"] = __('This ticket type is not part of the event. Reload the page and try again.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($brandId, $eventId, $data, $known): void {
            $fields = $data->fields === null ? null : BadgeFieldRulesData::normalize($data->fields);

            $this->putRule($brandId, BadgeRule::EVENT, BadgeRule::keyFor(BadgeRule::EVENT, $eventId), $eventId, null, $data->labelEnabled, $fields);
            $this->putRule($brandId, BadgeRule::EVENT_CREW, BadgeRule::keyFor(BadgeRule::EVENT_CREW, $eventId), $eventId, null, $data->crewLabel, null);

            foreach (array_keys($known) as $typeId) {
                $this->putRule($brandId, BadgeRule::TYPE, BadgeRule::keyFor(BadgeRule::TYPE, $eventId, $typeId), $eventId, $typeId, $data->types[$typeId] ?? null, null);
            }

            AfterCommit::dispatch(new AdmissionActionRecorded('admission.badge-rules-saved', $eventId, $brandId, [
                'level' => 'event',
                'label' => $data->labelEnabled,
                'crew_label' => $data->crewLabel,
                'types_set' => count(array_filter($data->types, static fn (?bool $value): bool => $value !== null)),
                'fields_overridden' => $fields !== null,
            ]));
        });
    }
}
