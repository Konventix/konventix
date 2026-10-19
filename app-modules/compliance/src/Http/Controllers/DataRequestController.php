<?php

declare(strict_types=1);

namespace Konventix\Compliance\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Konventix\Compliance\Actions\OpenSubjectRequest;
use Konventix\Compliance\Actions\RedeemArchiveToken;
use Konventix\Compliance\Enums\DataSubjectRequestState;
use Konventix\Compliance\Enums\DataSubjectRequestType;
use Konventix\Compliance\Enums\DeletionMode;
use Konventix\Compliance\Gdpr\SubjectRef;
use Konventix\Compliance\Queries\MySubjectRequestsQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Brands\BrandContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Self-service: a person asking for their own data, or for its deletion,
 * from the privacy settings page (Art. 15 and Art. 17 GDPR).
 *
 * Deletion always opens in `anonymize` mode. Round 6 (D-BATCH) settled
 * anonymize-with-tombstone as the default, and erasure is not something a
 * form should offer: it conflicts with statutory retention on documents
 * nobody may delete for ten years (§147 AO), so choosing it is an operator
 * decision made with the facts of the case in front of them.
 *
 * One open request per type per subject. A second "delete my account" click
 * is the same request, not a new obligation with its own deadline — and a
 * queue of duplicates is how a statutory deadline gets missed on the one
 * that mattered.
 */
final class DataRequestController
{
    public function store(Request $request, ActionDispatcher $dispatcher): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:export,deletion'],
        ]);

        $subjectId = (string) $request->user()->getAuthIdentifier();
        $type = DataSubjectRequestType::from($validated['type']);

        $alreadyOpen = $dispatcher->query(MySubjectRequestsQuery::class)
            ->where('type', $type)
            ->whereIn('state', [DataSubjectRequestState::Received, DataSubjectRequestState::InProgress])
            ->exists();

        if ($alreadyOpen) {
            Inertia::flash('toast', [
                'type' => 'info',
                'message' => __('That request is already being handled.'),
            ]);

            return back();
        }

        $dispatcher->dispatch(
            OpenSubjectRequest::class,
            SubjectRef::forUser($subjectId),
            $type,
            $type === DataSubjectRequestType::Deletion ? DeletionMode::Anonymize : null,
            app(BrandContext::class)->current()?->getKey(),
        );

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __('Request received. You will hear from us within 30 days.'),
        ]);

        return back();
    }

    /**
     * The subject's own download. Authorization is checked here on every
     * request rather than baked into a signed URL: an export is every
     * module's answer about one person, and a link that carries its own
     * authority outlives the mailbox it was sent to.
     */
    public function download(string $subjectRequest, ActionDispatcher $dispatcher): StreamedResponse
    {
        // Somebody else's request does not exist for this person (step-5 R4).
        $model = $dispatcher->query(MySubjectRequestsQuery::class)->whereKey($subjectRequest)->firstOrFail();

        abort_unless($model->hasDownloadableArchive(), 404);

        return Storage::disk((string) $model->archive_disk)
            ->download((string) $model->archive_path, 'my-data.json');
    }

    /**
     * The account-less counterpart of `download()` (ADR-0050 §9): a subject
     * with no account cannot sign in, so authorization cannot be "the
     * signed-in user matches the row" the way it is above. Instead the link
     * itself carries a single-use credential — a hashed token mailed only
     * to the address that completed the verification round-trip (ADR-0050
     * §4). Looking it up by hash is the same shape `EntranceDevice` and
     * `DataSubjectRequestVerification` use: a database read never hands out
     * a working link.
     *
     * Consuming the link clears the hash before streaming, so a forwarded
     * mail is already spent — the narrow, deliberate exposure the ADR
     * accepts in place of "no delivery at all".
     */
    public function downloadWithToken(#[\SensitiveParameter] string $token, ActionDispatcher $dispatcher): StreamedResponse
    {
        $model = $dispatcher->as(Actor::system('compliance:archive-token'))->dispatch(RedeemArchiveToken::class, $token);

        abort_if($model === null, 404);

        return Storage::disk((string) $model->archive_disk)
            ->download((string) $model->archive_path, 'my-data.json');
    }
}
