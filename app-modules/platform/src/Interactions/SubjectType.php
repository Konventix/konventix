<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Enums\CommentMode;

/**
 * A module's description of one kind of thing that can be commented on, liked or reported (D-INT-02). Platform asks; the module answers from its own tables. `canView`/`canInteract`/`commentMode`/`exists` run on the brand host under the ambient `BrandScope`; `describe()` and `removeSubject()` also run on the operator console with no ambient brand, so they must `withoutBrandScope()` (`.ai/rules/app-modules-src.md`). `removeSubject()` receives the moderator for the module's own audit trail (null when an API token decided, #741: the audit entry of the decision names the token); a type whose `describe()->removable` is false throws `LogicException`. Every refusal a viewer can observe is a 404 (D-GAL-02).
 */
interface SubjectType
{
    public function module(): string;

    public function type(): string;

    public function exists(string $id): bool;

    public function canView(?Authenticatable $user, string $id): bool;

    public function canInteract(Authenticatable $user, string $id): bool;

    public function commentMode(string $id): CommentMode;

    public function describe(string $id): SubjectDescription;

    public function removeSubject(string $id, string $reason, ?string $moderatorUserId): void;
}
