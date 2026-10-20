<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Konventix\Identity\Models\User;
use Konventix\Platform\Actions\Interactions\PostComment;
use Konventix\Platform\Actions\Interactions\ReportComment;
use Konventix\Platform\Actions\Interactions\ReportSubject;
use Konventix\Platform\Actions\Interactions\ResolveReport;
use Konventix\Platform\Enums\CommentMode;
use Konventix\Platform\Enums\ReportReason;
use Konventix\Platform\Enums\ReportResolution;
use Konventix\Platform\Enums\ReportState;
use Konventix\Platform\Interactions\ResetsSubjectFields;
use Konventix\Platform\Interactions\Subject;
use Konventix\Platform\Interactions\SubjectDescription;
use Konventix\Platform\Interactions\SubjectType;
use Konventix\Platform\Interactions\SubjectTypeRegistry;
use Konventix\Platform\Models\Brand;

/**
 * #110: "reset fields" is a resolution of its own — fits only an upheld
 * decision on a subject whose module offers it, with a non-empty choice from
 * the subject's own list; the module does the reset, the audit row names the
 * fields.
 */
final class FieldsResetFixtureType implements ResetsSubjectFields, SubjectType
{
    /** @var list<array{id: string, fields: list<string>, reason: string, moderator: string, brand: string}> */
    public array $resets = [];

    public function module(): string
    {
        return 'fixture';
    }

    public function type(): string
    {
        return 'profile-like';
    }

    public function exists(string $id): bool
    {
        return true;
    }

    public function canView(?Authenticatable $user, string $id): bool
    {
        return true;
    }

    public function canInteract(Authenticatable $user, string $id): bool
    {
        return true;
    }

    public function commentMode(string $id): CommentMode
    {
        return CommentMode::Off;
    }

    public function describe(string $id): SubjectDescription
    {
        return new SubjectDescription('Thing '.$id, null, resettable: ['tagline' => 'Tagline', 'avatar' => 'Avatar']);
    }

    public function removeSubject(string $id, string $reason, string $moderatorUserId): void {}

    public function resetSubjectFields(string $id, array $fields, string $reason, string $moderatorUserId, string $brandId): array
    {
        $this->resets[] = ['id' => $id, 'fields' => $fields, 'reason' => $reason, 'moderator' => $moderatorUserId, 'brand' => $brandId];

        return in_array('avatar', $fields, true) ? ['Avatar'] : [];
    }
}

function fieldsResetScene(Brand $brand): array
{
    $type = new FieldsResetFixtureType;
    app(SubjectTypeRegistry::class)->register($type);
    $id = (string) Str::ulid();
    $subject = new Subject($type, $id, (string) $brand->getKey());
    app(ReportSubject::class)->handle($subject, User::factory()->create(), ReportReason::Abuse, null);

    return [$type, $id, (string) User::factory()->create()->getKey()];
}

it('closes the reports and hands the chosen fields to the subject type', function (): void {
    [$type, $id, $moderator] = fieldsResetScene($brand = $this->withBrand());

    $closed = ($action = app(ResolveReport::class))->handle((string) $brand->getKey(), 'fixture', 'profile-like', $id, ReportState::Upheld, ReportResolution::FieldsReset, $moderator, 'Keep it friendly', ['tagline', 'avatar']);

    expect($closed['closed'])->toBe(1)
        ->and($action->skippedFields)->toBe(['Avatar'])
        ->and($type->resets)->toBe([['id' => $id, 'fields' => ['tagline', 'avatar'], 'reason' => 'Keep it friendly', 'moderator' => $moderator, 'brand' => (string) $brand->getKey()]]);

    $audit = DB::table('audit_log_entries')->where('action', 'platform.interactions.report-resolved')->where('subject_id', $id)->sole();
    expect(json_decode($audit->context, true))->toMatchArray(['resolution' => 'fields_reset', 'reset_fields' => 'tagline,avatar']);
});

it('refuses a reset that does not fit', function (): void {
    [$type, $id, $moderator] = fieldsResetScene($brand = $this->withBrand());
    $resolve = fn (ReportState $decision, ReportResolution $resolution, array $fields) => app(ResolveReport::class)
        ->handle((string) $brand->getKey(), 'fixture', 'profile-like', $id, $decision, $resolution, $moderator, null, $fields);

    // No fields, an unknown field, a dismissal, and fields on another resolution.
    expect(fn () => $resolve(ReportState::Upheld, ReportResolution::FieldsReset, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $resolve(ReportState::Upheld, ReportResolution::FieldsReset, ['password']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $resolve(ReportState::Dismissed, ReportResolution::FieldsReset, ['tagline']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $resolve(ReportState::Upheld, ReportResolution::None, ['tagline']))->toThrow(InvalidArgumentException::class);

    expect($type->resets)->toBe([])
        ->and(DB::table('interaction_reports')->where('state', 'open')->count())->toBe(1);
});

it('refuses a reset on a comment target and on a type that does not offer it', function (): void {
    $brand = $this->withBrand();
    $subject = interactionsSubject((string) Str::ulid());
    $author = User::factory()->create();
    $comment = app(PostComment::class)->handle($subject, $author, 'Rude');
    app(ReportComment::class)->handle($comment, $subject, User::factory()->create(), ReportReason::Abuse, null);
    $plainId = (string) Str::ulid();
    $plain = interactionsSubject($plainId);
    app(ReportSubject::class)->handle($plain, User::factory()->create(), ReportReason::Spam, null);
    $moderator = (string) User::factory()->create()->getKey();

    expect(fn () => app(ResolveReport::class)->handle((string) $brand->getKey(), 'platform', 'comment', $comment->id, ReportState::Upheld, ReportResolution::FieldsReset, $moderator, null, ['tagline']))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(ResolveReport::class)->handle((string) $brand->getKey(), $plain->module(), $plain->typeKey(), $plainId, ReportState::Upheld, ReportResolution::FieldsReset, $moderator, null, ['tagline']))
        ->toThrow(InvalidArgumentException::class);
});
