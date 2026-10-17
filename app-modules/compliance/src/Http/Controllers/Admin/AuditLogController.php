<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\AuditLogEntry;
use Konventix\Platform\Http\Concerns\HasDataTableQuery;
use Konventix\Platform\Operators\ConsoleScope;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Konventix\Platform\Users\UserDirectory;

/**
 * Operator console: the audit trail (ADR-0029).
 *
 * Read-only, deliberately, and not because the screen is unfinished: a trail
 * an operator can edit answers no question. Nothing in the application writes
 * here except the two recording paths, and nothing deletes except retention.
 *
 * LanCore had ten separate per-entity `Audit.vue` pages, each querying that
 * entity's own history. This is one page over one table, filtered — the trail
 * is a single record of privileged action, not a per-model feature.
 *
 * Not brand-scoped: the trail spans brands (SPEC "Owns"), and half its rows
 * were recorded on this very host where no brand is resolved.
 */
#[ConsoleSelectionClass(SelectionClass::BrandBound)]
class AuditLogController
{
    use HasDataTableQuery;

    public function index(Request $request, ConsoleScope $scope, UserDirectory $users): Response
    {
        Gate::authorize(Permission::ViewAuditLog->value);

        $perPage = $this->resolvePerPage($request);
        $sort = $this->resolveSort($request, allowedSorts: ['occurred_at', 'action'], default: 'occurred_at');

        if (! $request->filled('sort')) {
            $sort['direction'] = 'desc';
        }

        // D-SEL-01: the brand filter defaults from the console selection. An
        // entry recorded on the operator host carries no brand and drops out
        // of a brand's view.
        $brand = $this->resolveBrandFilter($request);

        // People are found and shown only within the reader's reach: a brand
        // user never resolves someone who is not a member of their brands.
        $reach = $scope->allBrandsAllowed() ? null : $scope->brandIds();

        $entries = AuditLogEntry::query()
            ->when($brand !== null, fn ($query) => $query->where('brand_id', $brand))
            ->when($request->filled('search'), function ($query) use ($request, $users, $reach): void {
                $search = $request->string('search')->trim()->toString();
                $term = '%'.$search.'%';
                $personIds = array_column($users->search($search, $reach, 50), 'id');

                $query->where(function ($inner) use ($term, $personIds): void {
                    $inner->where('action', 'ilike', $term)
                        ->orWhere('subject_id', 'ilike', $term)
                        ->orWhere('actor_user_id', 'ilike', $term)
                        ->orWhere('actor_id', 'ilike', $term)
                        // No match means no extra legs, never "no filter":
                        // the legs above stay inside the OR group.
                        ->when($personIds !== [], fn ($people) => $people
                            ->orWhereIn('actor_user_id', $personIds)
                            ->orWhereIn('on_behalf_of_user_id', $personIds)
                            ->orWhereIn('subject_id', $personIds));
                });
            })
            ->when($request->filled('action'), fn ($query) => $query->where('action', $request->string('action')->toString()))
            ->orderBy($sort['column'], $sort['direction'])
            ->paginate($perPage)
            ->withQueryString();

        $brandNames = $scope->brandNames();

        // One lookup for the page; ids that are not users (api tokens, policy
        // versions, …) simply miss.
        $people = $users->namesFor(
            array_values(array_unique(array_filter(
                $entries->getCollection()
                    ->flatMap(fn (AuditLogEntry $entry): array => [$entry->actor_user_id, $entry->on_behalf_of_user_id, $entry->subject_id])
                    ->all(),
            ))),
            $reach,
        );

        return Inertia::render('admin/audit/Index', [
            'entries' => $entries->through(fn (AuditLogEntry $entry): array => [
                'id' => $entry->getKey(),
                'action' => $entry->action,
                'actorUserId' => $entry->actor_user_id,
                'actorName' => $people[$entry->actor_user_id ?? '']['name'] ?? null,
                'actorUsername' => $people[$entry->actor_user_id ?? '']['username'] ?? null,
                'onBehalfOfName' => $people[$entry->on_behalf_of_user_id ?? '']['name'] ?? null,
                'subjectName' => $people[$entry->subject_id ?? '']['name'] ?? null,
                'actorType' => $entry->actor_type,
                'actorId' => $entry->actor_id,
                'onBehalfOfUserId' => $entry->on_behalf_of_user_id,
                'subjectId' => $entry->subject_id,
                'brandName' => $entry->brand_id === null ? null : ($brandNames[$entry->brand_id] ?? $entry->brand_id),
                'context' => $entry->context ?? [],
                // An ISO instant (#238): the trail is read by operators in
                // more than one zone, and the page formats it in the
                // reader's own through `formatDateTime()`.
                'occurredAt' => $entry->occurred_at->toIso8601String(),
            ]),
            // The actions actually present, so the filter offers what the
            // trail contains rather than a catalogue nobody maintains.
            'actions' => AuditLogEntry::query()
                ->distinct()
                ->orderBy('action')
                ->pluck('action')
                ->all(),
            'brands' => $this->brandOptions(),
            'filters' => [
                ...$this->currentFilters($request, $sort, $perPage, ['brand' => $brand]),
                'action' => $request->string('action')->toString() ?: null,
            ],
        ]);
    }
}
