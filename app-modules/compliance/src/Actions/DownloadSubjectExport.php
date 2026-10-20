<?php

declare(strict_types=1);

namespace Konventix\Compliance\Actions;

use BackedEnum;
use Konventix\Compliance\Actions\Concerns\ActsForTheOperator;
use Konventix\Compliance\Audit\AuditRecorder;
use Konventix\Compliance\Enums\Permission;
use Konventix\Compliance\Models\DataSubjectRequest;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Authorization\AuthorizesRows;
use Konventix\Platform\Authorization\AuthorizingAction;

/**
 * An operator reading one person's entire record across every module is the
 * most privileged read in the application, and it emits no domain event —
 * the explicit recorder is what the hybrid trail has this half for (Round 6
 * D-BATCH). Moved out of the controller (step-5 R62, the R9 shape): the
 * Action records, the controller streams the archive of the request it gets
 * back.
 */
final class DownloadSubjectExport implements AuthorizesRows, AuthorizingAction
{
    use ActsForTheOperator;

    public function __construct(private readonly AuditRecorder $auditRecorder) {}

    public static function capability(): BackedEnum
    {
        return Permission::DownloadSubjectExport;
    }

    public function authorize(Actor $actor, mixed ...$arguments): bool
    {
        return $this->mayActForTheOperator($actor);
    }

    public function handle(DataSubjectRequest $request): DataSubjectRequest
    {
        $this->auditRecorder->record(
            action: 'compliance.subject-export.downloaded',
            subjectId: $request->subject_id,
            brandId: $request->filed_on_brand_id,
            context: ['request_id' => $request->getKey()],
        );

        return $request;
    }
}
