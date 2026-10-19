<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions;

use BackedEnum;
use Illuminate\Support\Facades\DB;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;
use Konventix\Resources\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Resources\Data\PlanDocumentData;
use Konventix\Resources\Data\PlanSaveData;
use Konventix\Resources\Data\PlanSaveResultData;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Enums\PlanVersionSource;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Plans\PlanGeometry;

/**
 * Replaces a plan's document with an uploaded one (design §6.4): the array
 * is validated as `PlanDocumentData` (a bad upload is an ordinary 422), then
 * saved through `SavePlan` with source `import` against the plan's current
 * version — so every rule of a save applies: unknown ids are new places,
 * ids under another plan or brand are refused, an occupied place the upload
 * drops is a conflict the caller has to resolve like any other.
 *
 * `$categoryMap` rewrites `resourceTypeId`s before validation, for documents
 * written against another event's categories or the committed example's
 * placeholder (`PlanImportCommand::PLACEHOLDER_CATEGORY`).
 */
final class ImportPlan implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public static function capability(): BackedEnum
    {
        return Permission::ManagePlans;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, ...$arguments);
    }

    public function __construct(
        private readonly SavePlan $save,
    ) {}

    /**
     * With `$fitCanvas` the canvas grows to the document's bounds in the same
     * transaction as the save — rounded up to the next metre plus a metre of
     * margin, at least a metre — which is what the console upload and the
     * token-API import both need after a create at the 1 m placeholder size.
     *
     * @param  array<string, mixed>  $document
     * @param  array<string, string>  $categoryMap  old resource type id => new resource type id
     */
    public function handle(Plan $plan, array $document, ?string $actorUserId, array $categoryMap = [], bool $fitCanvas = false): PlanSaveResultData
    {
        if ($categoryMap !== [] && isset($document['elements']) && is_array($document['elements'])) {
            foreach ($document['elements'] as $index => $element) {
                if (is_array($element) && isset($element['resourceTypeId']) && isset($categoryMap[$element['resourceTypeId']])) {
                    $document['elements'][$index]['resourceTypeId'] = $categoryMap[$element['resourceTypeId']];
                }
            }
        }

        $data = new PlanSaveData(
            expectedVersion: $plan->version,
            document: PlanDocumentData::validateAndCreate($document),
            resolutions: [],
        );

        return DB::transaction(function () use ($plan, $data, $actorUserId, $fitCanvas): PlanSaveResultData {
            $result = $this->save->handle($plan, $data, $actorUserId, PlanVersionSource::Import);

            if ($fitCanvas) {
                $this->fitCanvas($plan);
            }

            return $result;
        });
    }

    private function fitCanvas(Plan $plan): void
    {
        $bounds = (new PlanGeometry($plan->refresh()->document))->bounds();

        if ($bounds === null) {
            return;
        }

        $plan->forceFill([
            'width_mm' => max(1000, (int) (ceil($bounds->maxX / 1000) * 1000) + 1000),
            'height_mm' => max(1000, (int) (ceil($bounds->maxY / 1000) * 1000) + 1000),
        ])->save();
    }
}
