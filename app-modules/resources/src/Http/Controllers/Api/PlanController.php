<?php

declare(strict_types=1);

namespace Konventix\Resources\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Resources\Actions\ExportPlan;
use Konventix\Resources\Actions\ImportPlanDocument;
use Konventix\Resources\Actions\PublishPlan;
use Konventix\Resources\Models\Plan;
use Konventix\Resources\Queries\ApiPlanEventWindowQuery;
use Konventix\Resources\Queries\ManagedPlansQuery;
use Konventix\Resources\Queries\PlansQuery;

final class PlanController
{
    #[Endpoint(summary: 'Import a seating plan document as a draft plan', errors: ['validation_failed'], requestShape: ['name' => 'string', 'document' => 'object', 'categoryMap' => 'object'])]
    #[Returns(shape: ['id' => 'string', 'name' => 'string', 'eventId' => 'string', 'version' => 'int', 'publishedAt' => '?datetime'], status: 201)]
    public function store(Request $request, string $event, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = (string) $request->attributes->get('brand')->getKey();
        abort_unless($dispatcher->query(ApiPlanEventWindowQuery::class, $event)->exists(), 404);

        $name = $request->input('name');
        $document = $request->input('document');
        $categoryMap = $request->input('categoryMap', []);
        $errors = [];

        if (! is_string($name) || $name === '' || mb_strlen($name) > 255) {
            $errors['name'] = 'name is required (at most 255 characters).';
        }

        if (! is_array($document) || $document === []) {
            $errors['document'] = 'document must be a konventix.plan/v1 object.';
        }

        if (! is_array($categoryMap) || collect($categoryMap)->contains(fn ($slug, $source): bool => ! is_string($slug) || $slug === '' || ! is_string($source))) {
            $errors['categoryMap'] = 'categoryMap must map each source category id to a category slug.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $plan = $dispatcher->dispatch(ImportPlanDocument::class, $brandId, $event, $name, $document, $categoryMap);

        return response()->json(['data' => self::map($plan)], 201);
    }

    #[Endpoint(summary: 'Publish a plan')]
    #[Returns(shape: ['id' => 'string', 'name' => 'string', 'eventId' => 'string', 'version' => 'int', 'publishedAt' => '?datetime'])]
    public function publish(string $plan, ActionDispatcher $dispatcher): JsonResponse
    {
        $published = $dispatcher->dispatch(PublishPlan::class, $this->find($plan, $dispatcher));

        return response()->json(['data' => self::map($published)]);
    }

    #[Endpoint(summary: 'The canonical plan document (konventix.plan/v1 JSON)')]
    public function document(string $plan, ActionDispatcher $dispatcher): Response
    {
        abort_unless(Str::isUlid($plan), 404);
        $model = $dispatcher->query(PlansQuery::class)->whereKey($plan)->firstOrFail();

        return response($dispatcher->dispatch(ExportPlan::class, $model), 200, ['Content-Type' => 'application/json']);
    }

    private function find(string $plan, ActionDispatcher $dispatcher): Plan
    {
        abort_unless(Str::isUlid($plan), 404);

        /** @var Plan */
        return $dispatcher->query(ManagedPlansQuery::class)->findOrFail($plan);
    }

    /**
     * @return array<string, mixed>
     */
    private static function map(Plan $plan): array
    {
        return [
            'id' => (string) $plan->getKey(),
            'name' => $plan->name,
            'eventId' => $plan->event_id,
            'version' => $plan->version,
            'publishedAt' => $plan->published_at?->toIso8601String(),
        ];
    }
}
