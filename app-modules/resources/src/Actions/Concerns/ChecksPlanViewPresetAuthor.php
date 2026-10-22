<?php

declare(strict_types=1);

namespace Konventix\Resources\Actions\Concerns;

use Konventix\Platform\Authorization\Actor;
use Konventix\Resources\Enums\Permission;
use Konventix\Resources\Models\PlanViewPreset;

/**
 * Who may rename or delete a saved view (D-RES-03): its author, or anybody
 * who may manage plans. Saving one needs only `view-resources` — the
 * capability to look — so a person with that alone changes what they saved
 * and nothing else; a view whose author was erased (`created_by` null)
 * belongs to nobody and only `manage-plans` reaches it. Used after the
 * dispatcher has checked `view-resources` and the console brand.
 */
trait ChecksPlanViewPresetAuthor
{
    private function mayChangePreset(Actor $actor, PlanViewPreset $preset): bool
    {
        if ($actor->can(Permission::ManagePlans)) {
            return true;
        }

        $author = $preset->getAttributes()['created_by'] ?? null;

        return is_string($author) && $author === $actor->id;
    }
}
