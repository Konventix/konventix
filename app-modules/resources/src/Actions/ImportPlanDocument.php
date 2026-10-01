<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Resources\Data\PlanData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Models\ResourceType;
use Konventix\Resources\Plans\PlanGeometry;

/**
 * A plan from a full document for the token API: the category ids inside the
 * document belong to the source environment, so the caller maps each one to
 * the slug of a category of this event (`categoryMap`: source id => slug).
 * Every category the document uses must be mapped and every slug must exist
 * for the event, else a 422 names the offender. Then `CreatePlan` + `ImportPlan`
 * in one transaction: either the plan and its places exist or nothing does.
 *
 * Every categoryMap slug must exist for the event, even one the document does not use.
 *
 * Not DryRunSafe: `ImportPlan` announces `PlanSaved` after commit.
 */
final class ImportPlanDocument implements AuthorizingAction
{
    public function __construct(
        private readonly CreatePlan $createPlan,
        private readonly ImportPlan $importPlan,
    ) {}

    public static function capability(): BackedEnum
    {
        return Permission::ManagePlans;
    }

    /**
     * @param  array<string, mixed>  $document
     * @param  array<string, string>  $categoryMap  source resource type id => category slug of this event
     */
    public function handle(string $brandId, string $eventId, string $name, array $document, array $categoryMap): Plan
    {
        $used = [];

        foreach ((array) ($document['elements'] ?? []) as $element) {
            $typeId = is_array($element) ? ($element['resourceTypeId'] ?? null) : null;

            if (is_string($typeId)) {
                $used[$typeId] = true;
            }
        }

        $missing = array_values(array_filter(array_keys($used), fn (string $id): bool => ! array_key_exists($id, $categoryMap)));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'categoryMap' => 'categoryMap has no entry for the categories: '.implode(', ', $missing).'.',
            ]);
        }

        $slugs = ResourceType::withoutBrandScope()
            ->where('brand_id', $brandId)
            ->where('event_id', $eventId)
            ->whereIn('slug', array_values($categoryMap))
            ->pluck('id', 'slug');

        $translated = [];

        foreach ($categoryMap as $sourceId => $slug) {
            if (! isset($slugs[$slug])) {
                throw ValidationException::withMessages([
                    'categoryMap' => "The category slug {$slug} does not exist for this event.",
                ]);
            }

            $translated[(string) $sourceId] = (string) $slugs[$slug];
        }

        return DB::transaction(function () use ($brandId, $eventId, $name, $document, $translated): Plan {
            $plan = $this->createPlan->handle($brandId, new PlanData(
                eventId: $eventId,
                name: $name,
                floorLabel: null,
                widthMm: 1000,
                heightMm: 1000,
            ), null);

            $this->importPlan->handle($plan, $document, null, $translated);

            // Same canvas rule as the console upload: the document's bounds
            // rounded up to the next metre, plus a metre of margin.
            $bounds = (new PlanGeometry($plan->refresh()->document))->bounds();

            if ($bounds !== null) {
                $plan->forceFill([
                    'width_mm' => max(1000, (int) (ceil($bounds->maxX / 1000) * 1000) + 1000),
                    'height_mm' => max(1000, (int) (ceil($bounds->maxY / 1000) * 1000) + 1000),
                ])->save();
            }

            return $plan;
        });
    }
}
