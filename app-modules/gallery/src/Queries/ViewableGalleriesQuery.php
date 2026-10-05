<?php

declare(strict_types=1);

namespace Konventix\Gallery\Queries;

use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Konventix\Gallery\Access\VisibleGalleries;
use Konventix\Gallery\Models\Gallery;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\ActorType;
use Konventix\Platform\Authorization\Capability;
use Konventix\Platform\Authorization\Query;

/**
 * The galleries a reader of this brand's host may see (spec D2, D-GAL-02):
 * published, and public, members-only for a signed-in person, or event-only
 * for someone in the event's audience. `VisibleGalleries::query()` is the one
 * rule the blocks and the hub card already use, so the pages, the media route
 * and the blocks cannot disagree (`GalleryVisibilityMatrixTest`). A visitor
 * reads as the named `gallery:public` system actor and so sees public
 * galleries only; a refusal is "no row", which the controller answers with 404.
 *
 * @implements Query<Gallery>
 */
final class ViewableGalleriesQuery implements Query
{
    public static function capability(): BackedEnum
    {
        return Capability::Authenticated;
    }

    public function for(Actor $actor, mixed ...$arguments): Builder
    {
        return app(VisibleGalleries::class)->query($actor->type === ActorType::User ? $actor->id : null);
    }
}
