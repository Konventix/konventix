<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions\Concerns;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Data\CompetitionData;
use Konventix\Competition\Data\GrandPrixSettings;
use Konventix\Competition\Data\StageData;
use Konventix\Competition\Enums\StageFormat;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Discipline;

/**
 * What makes a competition *this* competition: a slug unique within its
 * event (the `competitions` unique index; refused here so the operator sees
 * a field error rather than a 500 from the constraint), a discipline of the
 * same brand, and a first-stage format `StageFormat` actually knows — a stage
 * carrying a format nothing can run cannot be generated, and the failure
 * would only surface at the desk.
 *
 * The check moved off `FormatRegistry` with design §7.1: the registry holds
 * the five formats that *draw a bracket*, and `leaderboard` is a stage format
 * that draws nothing (§7.2). Asking the registry would have refused the one
 * new format this release adds.
 *
 * Both Actions run on the admin host with no brand in context, so every
 * query escapes the scope explicitly and filters by the brand id it was
 * handed (ADR-0029, .ai/rules/app-modules-src.md).
 */
trait GuardsCompetitionIdentity
{
    private function guardSlug(string $brandId, string $eventId, string $slug, ?string $exceptId = null): void
    {
        $taken = Competition::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->where('slug', $slug)
            ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'slug' => __('Another competition of this event already uses this slug.'),
            ]);
        }
    }

    private function guardDiscipline(string $brandId, string $disciplineId): void
    {
        $known = Discipline::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->whereKey($disciplineId)
            ->exists();

        if (! $known) {
            throw ValidationException::withMessages([
                'disciplineId' => __('That discipline does not belong to this brand.'),
            ]);
        }
    }

    /**
     * The board's deadline (board design §4.3) cannot be at or before the
     * competition's own start: slack against it would be negative before the
     * first match (#375). Both are optional; the check only runs when both
     * are given, because without a start there is nothing to compare.
     */
    private function guardDeadline(CompetitionData $data): void
    {
        $startsAt = $data->startsAtInstant();
        $mustFinishBy = $data->mustFinishByInstant();

        if ($startsAt !== null && $mustFinishBy !== null && $mustFinishBy->lessThanOrEqualTo($startsAt)) {
            throw ValidationException::withMessages([
                'mustFinishBy' => __('The deadline must be after the start.'),
            ]);
        }
    }

    private function guardStageFormat(CompetitionData $data): void
    {
        if (StageFormat::tryFrom($data->stageFormat) === null) {
            throw ValidationException::withMessages([
                'stageFormat' => __('No stage format is known under that name.'),
            ]);
        }

        // The first stage's typed settings (best-of, Swiss rounds, group
        // shape) follow the rules a later stage's do, `StageData` (#774).
        $validator = Validator::make(
            ['stageSettings' => $data->stageSettings],
            ['stageSettings' => ['nullable', 'array'], ...StageData::settingsRules('stageSettings')],
        );

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $this->guardGrandPrixSettings($data->stageFormat, $data->stageSettings, 'stageSettings');
    }

    /**
     * A Grand Prix stage's ruleset has to be one a field can race under
     * (D-CMP-52, `GrandPrixSettings::errors()`); other formats keep the
     * forgiving reading they always had.
     *
     * @param  array<string, mixed>|null  $settings
     */
    private function guardGrandPrixSettings(string $format, ?array $settings, string $prefix): void
    {
        if ($format !== StageFormat::GrandPrix->value) {
            return;
        }

        $errors = GrandPrixSettings::errors($settings);

        if ($errors !== []) {
            throw ValidationException::withMessages(array_combine(
                array_map(static fn (string $key): string => $prefix === 'settings' ? $key : $prefix.substr($key, strlen('settings')), array_keys($errors)),
                array_values($errors),
            ));
        }
    }
}
