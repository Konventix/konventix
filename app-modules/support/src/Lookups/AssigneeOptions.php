<?php

declare(strict_types=1);

namespace Konventix\Support\Lookups;

use Konventix\Platform\Users\UserDirectory;
use Konventix\Support\Data\SupportAssigneeOptionData;
use Konventix\Support\Models\SupportRequest;

/**
 * The people a report can be handed to, named (design §9.2): the console's
 * picker and the token API's `assignee-options` read the same list (#683).
 * Names come from Platform's directory; this module reads no account table.
 */
final class AssigneeOptions
{
    public function __construct(private readonly UserDirectory $directory) {}

    /**
     * The triage holders for the report's brand, named.
     *
     * @return list<SupportAssigneeOptionData>
     */
    public function forRequest(SupportRequest $request, TriageHolders $holders): array
    {
        $ids = $holders->forBrand($request->filed_on_brand_id);

        return array_values(array_filter(
            $this->named($ids),
            fn (SupportAssigneeOptionData $option): bool => in_array($option->id, $ids, true),
        ));
    }

    /**
     * The accounts named once, sorted by name with deleted accounts (null
     * name) last. One directory call for the whole batch.
     *
     * @param  list<string>  $ids
     * @return list<SupportAssigneeOptionData>
     */
    public function named(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $names = $this->directory->namesFor($ids);

        $options = array_map(fn (string $id): SupportAssigneeOptionData => new SupportAssigneeOptionData(
            $id,
            $names[$id]['name'] ?? null,
            $names[$id]['email'] ?? null,
            $names[$id]['username'] ?? null,
        ), $ids);

        usort($options, fn (SupportAssigneeOptionData $a, SupportAssigneeOptionData $b): int => match (true) {
            $a->name === null && $b->name === null => strcmp($a->id, $b->id),
            $a->name === null => 1,
            $b->name === null => -1,
            default => strcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id),
        });

        return $options;
    }
}
