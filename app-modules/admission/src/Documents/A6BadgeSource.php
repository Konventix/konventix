<?php

declare(strict_types=1);

namespace Konventix\Admission\Documents;

use Konventix\Admission\Labels\BadgePolicy;
use Konventix\Admission\Models\Admission;
use Konventix\Admission\Models\LabelJob;
use Konventix\Platform\Environment\DeploymentEnvironment;
use Konventix\Platform\Media\MediaLibrary;

/**
 * The one way every route gets the A6 badge (#759): the PDF in force for a
 * ticket (the event's, else the brand's; D-BDG-14) and copies of it, marked
 * TESTSYSTEM off production. The route's own gate (download, entrance, batch,
 * or the console's override) is the caller's; this only finds and copies.
 */
final class A6BadgeSource
{
    public function __construct(
        private readonly BadgePolicy $policy,
        private readonly MediaLibrary $library,
        private readonly A6BadgeDocument $document,
        private readonly DeploymentEnvironment $environment,
    ) {}

    /**
     * The media ULID of the PDF in force for the ticket, or null when none is
     * uploaded (or the file is gone from the library).
     */
    public function mediaIdFor(Admission $admission): ?string
    {
        $mediaId = $this->policy->a6For($admission)['document'];

        return $mediaId !== null && $this->library->pdfContentsOf($mediaId, $admission->brand_id) !== null ? $mediaId : null;
    }

    /**
     * The one-copy PDF of an A6 job at a label station (#759, D-BDG-28), or
     * null when the job's ticket is gone or no PDF is in force for it.
     *
     * @throws InvalidA6Pdf
     */
    public function copyForJob(LabelJob $job): ?string
    {
        $admission = $job->admission_id === null ? null : Admission::withoutBrandScope()
            ->where('brand_id', $job->brand_id)
            ->whereKey($job->admission_id)
            ->first();
        $mediaId = $admission === null ? null : $this->mediaIdFor($admission);

        return $admission === null || $mediaId === null ? null : $this->copies($admission, $mediaId, 1);
    }

    /**
     * @throws InvalidA6Pdf
     */
    public function copies(Admission $admission, string $mediaId, int $copies): string
    {
        $bytes = $this->library->pdfContentsOf($mediaId, $admission->brand_id);

        if ($bytes === null) {
            throw new InvalidA6Pdf(__('No A6 badge PDF is uploaded for this ticket.'));
        }

        return $this->document->copies($bytes, $copies, ! $this->environment->isProduction());
    }
}
