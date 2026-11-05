<?php

declare(strict_types=1);

namespace Konventix\Content\Http\Controllers\Api;

use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Konventix\Content\Actions\ArchiveEntry;
use Konventix\Content\Actions\CreateEntry;
use Konventix\Content\Actions\PublishEntry;
use Konventix\Content\Actions\UnpublishEntry;
use Konventix\Content\Actions\UpdateEntry;
use Konventix\Content\Data\ContentEntryData;
use Konventix\Content\Data\EntryData;
use Konventix\Content\Data\EntryListItemData;
use Konventix\Content\Data\EntryPublishInput;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\PublicationState;
use Konventix\Content\Models\ContentEntry;
use Konventix\Content\Providers\ContentServiceProvider;
use Konventix\Content\Queries\EditableEntriesQuery;
use Konventix\Content\Queries\EntriesQuery;
use Konventix\Content\Queries\PublishableEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Http\Api\Attributes\Endpoint;
use Konventix\Platform\Http\Api\Attributes\Returns;
use Konventix\Platform\Http\Api\ListEnvelope;
use Konventix\Platform\Models\Brand;
use Konventix\Platform\Modules\ModuleGate;

/**
 * Editorial entries through the token API (#663): the console's list, editor
 * and lifecycle (`Admin\ContentAdminController`, `Admin\ContentLifecycleController`)
 * over the same Actions and finder Queries. Reading takes `content.view-entries`,
 * writing `content.manage-entries`, and publishing, unpublishing and archiving
 * `content.publish-entries`; each is the Query's or the Action's own check, so
 * a method here only dispatches.
 *
 * Create and update are separate calls rather than an upsert by slug: an
 * upsert may overwrite, which makes every create `destructive` for an MCP
 * client and its confirmation prompt. A taken slug is the Action's 422 on `slug`.
 *
 * **Publishing is silent unless the call says `notify: true`** (the operator's
 * decision of 2026-11-05, #663; the console's default is the opposite, and
 * stays). The default lives in `EntryPublishInput::notifies()`. A scheduled
 * publication stores the choice, so it holds when the entry goes live too.
 *
 * There is no delete (Compliance owns that), no test mail (up to ten real mails
 * to addresses the caller names) and no import: an import would have to force
 * `notify=false` in code, because `ImportContext` does not reach Messaging's
 * queued wave.
 *
 * Another brand's entry, or one outside the token's brands, is a 404: the
 * Queries are given only the brand of the path.
 */
final class EntryApiController
{
    #[Endpoint(summary: 'List the entries of the brand, without their text', query: ['limit' => 'int', 'type' => 'string', 'state' => 'string'])]
    #[Returns(list: true, data: EntryListItemData::class)]
    public function index(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', Rule::enum(ContentType::class)],
            'state' => ['nullable', Rule::enum(PublicationState::class)],
        ]);

        $page = $dispatcher->query(EntriesQuery::class, [$this->brandId($request)])
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->when(isset($filters['state']), fn ($query) => $query->where('state', $filters['state']))
            ->orderBy('id')
            ->cursorPaginate(max(1, min((int) $request->query('limit', 50), 200)));

        return ListEnvelope::from($page, fn (ContentEntry $entry): array => EntryListItemData::fromModel($entry)->toArray());
    }

    #[Endpoint(summary: 'Read one entry with its text')]
    #[Returns(data: EntryData::class)]
    public function show(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        /** @var ContentEntry $model */
        $model = $dispatcher->query(EntriesQuery::class, [$this->brandId($request)])->findOrFail($entry);

        return $this->respond($model);
    }

    #[Endpoint(summary: 'Create an entry as a draft', errors: ['validation_failed', 'http_409'], request: ContentEntryData::class)]
    #[Returns(data: EntryData::class, status: 201)]
    public function store(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $brandId = $this->brandId($request);

        // The capability first, as the console does: a person who may not write is told so before any 422.
        $dispatcher->query(EditableEntriesQuery::class);

        try {
            /** @var ContentEntry $entry */
            $entry = $dispatcher->dispatch(CreateEntry::class, $brandId, ContentEntryData::validateAndCreate($request->all()), $this->actorUserId());
        } catch (UniqueConstraintViolationException) {
            abort(409, 'An entry with this slug was created concurrently; read the entries again.');
        }

        return $this->respond($entry->refresh(), 201);
    }

    #[Endpoint(summary: 'Replace the content of an entry; its state is not touched', errors: ['validation_failed', 'http_409'], request: ContentEntryData::class)]
    #[Returns(data: EntryData::class)]
    public function update(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->editable($request, $dispatcher, $entry);

        try {
            $model = $dispatcher->dispatch(UpdateEntry::class, $model, ContentEntryData::validateAndCreate($request->all()));
        } catch (UniqueConstraintViolationException) {
            abort(409, 'An entry with this slug was created concurrently; read the entries again.');
        }

        return $this->respond($model);
    }

    #[Endpoint(summary: 'Publish an entry now or at publishedAt; no mail unless notify is true', errors: ['validation_failed'], request: EntryPublishInput::class)]
    #[Returns(data: EntryData::class)]
    public function publish(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        $model = $this->publishable($request, $dispatcher, $entry);
        $input = EntryPublishInput::from($request->validate(EntryPublishInput::requestRules()));

        // Normalised to UTC by `PublishEntry`, which owns the transition (#246).
        $at = $input->publishedAt === null ? null : CarbonImmutable::parse($input->publishedAt);

        /** @var ContentEntry $published */
        $published = $dispatcher->dispatch(PublishEntry::class, $model, $at, $input->notifies());

        return $this->respond($published);
    }

    #[Endpoint(summary: 'Take an entry, or its schedule, back out of public view')]
    #[Returns(data: EntryData::class)]
    public function unpublish(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->respond($dispatcher->dispatch(UnpublishEntry::class, $this->publishable($request, $dispatcher, $entry)));
    }

    #[Endpoint(summary: 'Retire an entry for good; there is no way back and no delete')]
    #[Returns(data: EntryData::class)]
    public function archive(Request $request, string $entry, ActionDispatcher $dispatcher): JsonResponse
    {
        return $this->respond($dispatcher->dispatch(ArchiveEntry::class, $this->publishable($request, $dispatcher, $entry)));
    }

    private function respond(ContentEntry $entry, int $status = 200): JsonResponse
    {
        return response()->json(['data' => EntryData::fromModel($entry)->toArray()], $status);
    }

    /**
     * The brand of the path (`ResolveApiBrand`). Content is a core module and
     * `ModuleGate` always answers yes for it; asking anyway keeps the endpoint
     * right should the module ever become gateable (the rule for every `/v1` route).
     */
    private function brandId(Request $request): string
    {
        /** @var Brand $brand */
        $brand = $request->attributes->get('brand');

        abort_unless(app(ModuleGate::class)->isActiveForBrand(ContentServiceProvider::moduleName(), (string) $brand->getKey()), 403);

        return (string) $brand->getKey();
    }

    private function editable(Request $request, ActionDispatcher $dispatcher, string $entry): ContentEntry
    {
        /** @var ContentEntry */
        return $dispatcher->query(EditableEntriesQuery::class, [$this->brandId($request)])->findOrFail($entry);
    }

    /**
     * Through the Query whose capability is the lifecycle's, so a person who
     * may edit but not publish is told 403 before any 404.
     */
    private function publishable(Request $request, ActionDispatcher $dispatcher, string $entry): ContentEntry
    {
        /** @var ContentEntry */
        return $dispatcher->query(PublishableEntriesQuery::class, [$this->brandId($request)])->findOrFail($entry);
    }

    /**
     * The person to record as the author of a new entry, or null when the
     * caller is not a user: an API token has no user id, so the entry has no
     * author and the audit entry names the token. An MCP call runs as the
     * person, who becomes the author.
     */
    private function actorUserId(): ?string
    {
        $actor = Actor::fromPrincipal(Auth::user() ?? abort(401));

        return $actor->type === ActorType::User ? $actor->id : null;
    }
}
