<?php

declare(strict_types=1);

namespace Konventix\Platform\Interactions;

use Illuminate\Contracts\Auth\Authenticatable;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\InteractionKind;
use LogicException;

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
    public function remove(string $reason, ?string $moderatorUserId): void
    {
        if ($this->type instanceof ModeratesSubjectInBrand) {
            $this->type->removeSubjectInBrand($this->id, $reason, $moderatorUserId, $this->brandId);

            return;
        }

        $this->type->removeSubject($this->id, $reason, $moderatorUserId);
    }

    /**
     * The moderation field reset (#110): the type does it, in the brand the
     * report was filed on.
     *
     * @param  list<string>  $fields
     * @return list<string> labels of the fields the type left alone
     */
    public function resetFields(array $fields, string $reason, ?string $moderatorUserId): array
    {
        if (! $this->type instanceof ResetsSubjectFields) {
            throw new LogicException('This subject type offers no field reset.');
        }

        return $this->type->resetSubjectFields($this->id, $fields, $reason, $moderatorUserId, $this->brandId);
    }
}
