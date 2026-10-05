<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;

/**
 * A resolved subject: its type, its id and the brand it lives in. Built only
 * by {@see Subjects}, after the 404 checks.
 */
final readonly class Subject
{
    public function __construct(public SubjectType $type, public string $id, public string $brandId) {}

    public function module(): string
    {
        return $this->type->module();
    }

    public function typeKey(): string
    {
        return $this->type->type();
    }

    public function allows(InteractionKind $kind): bool
    {
        return ! $this->type instanceof LimitsInteractions || $this->type->allows($kind);
    }

    public function commentMode(): CommentMode
    {
        return $this->allows(InteractionKind::Comment) ? $this->type->commentMode($this->id) : CommentMode::Off;
    }

    public function canInteract(Authenticatable $user): bool
    {
        return $this->type->canInteract($user, $this->id);
    }

    public function ownerId(): ?string
    {
        return $this->type instanceof HasSubjectOwner ? $this->type->ownerId($this->id) : null;
    }

    public function describe(): SubjectDescription
    {
        return $this->type->describe($this->id);
    }

    /**
     * The moderation removal, with the brand when the type asks for it.
     */
    public function remove(string $reason, string $moderatorUserId): void
    {
        if ($this->type instanceof ModeratesSubjectInBrand) {
            $this->type->removeSubjectInBrand($this->id, $reason, $moderatorUserId, $this->brandId);

            return;
        }

        $this->type->removeSubject($this->id, $reason, $moderatorUserId);
    }
}
