<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers\Admin;

use Illuminate\Support\Facades\Gate;
use Konventix\Competition\Enums\Permission;
use Konventix\Competition\Http\Controllers\Admin\Concerns\ScopesToOperator;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Proofs\ProofReaders;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Konventix\Platform\Operators\ConsoleSelectionClass;
use Konventix\Platform\Operators\SelectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET admin/competitions/{competition}/proofs/{media}` (design §8.7, #322):
 * the desk opens a proof a report or a score entry carries. `RecordResults`
 * or `CorrectResults` — the two capabilities that look at proofs to decide —
 * checked first, so a console account without either reads 403 whatever it
 * asks for. A competition of another operator, a brand with the module off
 * (`ScopesToOperator`) and a media id that is no proof of this competition
 * are 404s.
 *
 * Viewing only: no console endpoint takes a proof upload.
 */
#[ConsoleSelectionClass(SelectionClass::EventAddressed)]
class DeskProofController
{
    use ScopesToOperator;

    public function __invoke(string $competition, string $media, ProofReaders $readers, ProtectedMedia $protected, MediaLibrary $library): StreamedResponse
    {
        abort_unless(Gate::any([Permission::RecordResults->value, Permission::CorrectResults->value]), 403);

        /** @var Competition $model */
        $model = Competition::withoutBrandScope()->findOrFail($competition);

        $this->ensureOperatorOwns($model->brand_id);

        abort_unless($readers->isProofOf($model, $media) && $library->belongsToBrand($media, $model->brand_id), 404);

        return $protected->respond($media, null, ProofReaders::CACHE);
    }
}
