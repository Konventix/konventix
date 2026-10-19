<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Konventix\Competition\Actions\StoreProofImage;
use Konventix\Competition\Exceptions\ResultSubmissionException;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Models\Entrant;
use Konventix\Competition\Queries\MyEntrantsQuery;
use Konventix\Competition\Queries\PublicCompetitionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;

/**
 * The participant's door for a proof image (design §8.7).
 *
 * Translates HTTP into `StoreProofImage` and nothing more: the policy gate
 * and the roster check live in the Action, where a console screen, a console
 * command or a later API reaches them too.
 *
 * The validation is §8.7's: **8 MB**, **image types only**, and **never SVG**
 * (#252) — an SVG is an executable document. `mimes` judges the file's real
 * type rather than its name, and a file claiming a raster type also has to
 * decode as one, so the thumbnail step is never the first thing to notice.
 * The file is stored as protected media (`ProtectedMedia`, ADR-0077) and read
 * back only through `competition.proofs.show` (#322).
 *
 * A 404 rather than a 403 for an entrant that is not the viewer's own
 * (ADR-0015 step 4, R4): a 403 on a ULID is an answer about whether it names
 * something.
 */
class ProofUploadController
{
    public function store(Request $request, string $competition, ActionDispatcher $dispatcher): JsonResponse
    {
        // The tournament pages' rule, as for every participant write: a draft
        // competition, or one of an event that is not public, is not there
        // (`PublicCompetitionsQuery`). Asked before the file is looked at, so
        // a refusal stores nothing.
        /** @var Competition $model */
        $model = $dispatcher->query(PublicCompetitionsQuery::class)->whereKey($competition)->firstOrFail();

        $validated = $request->validate([
            'entrant_id' => ['required', 'ulid'],
            'file' => [
                'required', 'file', 'max:8192', 'mimes:jpg,jpeg,png,gif,webp',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if ($value instanceof UploadedFile && @getimagesize($value->getRealPath()) === false) {
                        $fail(__('This file is not a valid image.'));
                    }
                },
            ],
        ]);

        // The viewer's own entrant of this competition (`MyEntrantsQuery`,
        // ADR-0015 step 4 §8 #3): another team's is a 404, not a 403.
        /** @var Entrant|null $entrant */
        $entrant = $dispatcher->query(MyEntrantsQuery::class)
            ->where('competition_id', $model->id)
            ->whereKey($validated['entrant_id'])
            ->first();

        abort_if($entrant === null, 404);

        /** @var UploadedFile $file */
        $file = $validated['file'];

        try {
            $proofMediaId = $dispatcher->dispatch(StoreProofImage::class, $model, $entrant, $file, (string) $request->user()?->getAuthIdentifier());
        } catch (ResultSubmissionException $e) {
            // A refusal the participant can act on (no proofs taken here, not
            // on this side), not a server fault: a 422 on the file, in German.
            throw ValidationException::withMessages(['file' => $e->participantMessage()]);
        }

        return response()->json(['proofMediaId' => $proofMediaId], 201);
    }
}
