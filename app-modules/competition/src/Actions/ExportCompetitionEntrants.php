<?php

declare(strict_types=1);

namespace Konventix\Competition\Actions;

use BackedEnum;
use Konventix\Competition\Actions\Concerns\ChecksConsoleBrand;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Models\Competition;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * Records that the entrants of a competition left the system as a CSV
 * (D-CMP-45): names, public handles and ticket references of everybody who is
 * in. Exporting changes nothing in Competition, so there is no domain event
 * for Compliance's subscriber to hear and the export records itself, the way
 * Admission's `ExportAttendees` does. The controller dispatches this before
 * the stream starts, because a download that dies halfway still happened, and
 * a refused one (403, 404) records nothing.
 *
 * `$context` carries the row count, never a row. The actor is the
 * dispatcher's (`AuditRecorder` reads `ActorContext`).
 */
final class ExportCompetitionEntrants implements AuthorizesRows, AuthorizingAction
{
    use ChecksConsoleBrand;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::ViewCompetitions;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActOnRows($actor, $arguments);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function handle(Competition $competition, array $context): void
    {
        $this->auditRecorder->record(
            action: 'competition.entrants.exported',
            subjectId: (string) $competition->getKey(),
            brandId: $competition->brand_id,
            context: $context,
        );
    }
}
