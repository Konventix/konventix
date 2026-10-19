<?php

declare(strict_types=1);

namespace Konventix\Competition\Http\Controllers;

use Illuminate\Http\Request;
use Konventix\Competition\Models\Competition;
use Konventix\Competition\Proofs\ProofReaders;
use Konventix\Competition\Queries\PublicCompetitionsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Media\MediaLibrary;
use Konventix\Platform\Media\ProtectedMedia;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * `GET /tournaments/{competition}/proofs/{media}` (design §8.7, #322): a
 * proof image for the roster of either side of the match it belongs to.
 *
 * Everything a viewer may not see is a 404, never a 403: a 403 on a ULID
 * answers whether it names something. The competition is looked up under the
 * brand scope (another brand's competition does not exist here), must be one
 * the public pages show, and the media must be the brand's own — the reader
 * rule itself is `ProofReaders`.
 */
final class ProofReadController
{
    public function __invoke(Request $request, string $competition, string $media, ActionDispatcher $dispatcher, ProofReaders $readers, ProtectedMedia $protected, MediaLibrary $library): StreamedResponse
    {
        // The tournament pages' own rule, as for every participant route
        // (`PublicCompetitionsQuery`, ADR-0015 step 4 R27), then the reader
        // rule over the proof itself (R12).
        /** @var Competition|null $model */
        $model = $dispatcher->query(PublicCompetitionsQuery::class)->whereKey($competition)->first();

        abort_if($model === null, 404);
        abort_unless($readers->mayRead($model, $media, (string) $request->user()?->getAuthIdentifier()), 404);
        abort_unless($library->belongsToBrand($media, $model->brand_id), 404);

        return $protected->respond($media, null, ProofReaders::CACHE);
    }
}
