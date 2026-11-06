<?php

declare(strict_types=1);

namespace Konventix\Content\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Konventix\Content\Data\PublicEntryData;
use Konventix\Content\Enums\ContentType;
use Konventix\Content\Enums\Urgency;
use Konventix\Content\Models\Author;
use Konventix\Content\Models\ContentEntry;
use Konventix\Content\Queries\AuthorsQuery;
use Konventix\Content\Queries\PublicEntriesQuery;
use Konventix\Platform\Authorization\ActionDispatcher;
use Konventix\Platform\Authorization\Actor;
use Konventix\Platform\Caching\GuestPageCache;
use Konventix\Platform\Interactions\InteractionsReader;
use Konventix\Platform\Interactions\Subjects;
use Konventix\Platform\Modules\ModuleGate;
use Konventix\Platform\Users\OpenableProfiles;

/**
 * The brand's public editorial surface, resolved on the brand's own domain.
 *
 * Brand scoping is `BelongsToBrand`'s global scope — this is a brand host, so
 * unlike the operator console nothing here escapes it (ADR-0010).
 *
 * Every read is a Query (spec D2): `PublicEntriesQuery` is the one place the
 * live rule and the audience rule live; a visitor reads as the named
 * `content:public` actor. An entry that exists but is not for the reader is
 * simply absent, hence 404. Not a redirect to the login page: that would
 * confirm the slug exists, and D-CNT-07 makes audience a visibility rule, not
 * a paywall.
 *
 * People are handles (ADR-0065): a byline is the
 * `@username` from Content's own author read model, linked to the
 * Community profile only when that module is active for this brand —
 * decided here, once per request, never in the browser.
 */
final class ContentController
{
    public function index(Request $request, ActionDispatcher $dispatcher): Response
    {
        $reader = $this->reader($request, $dispatcher);

        $entries = $reader->query(PublicEntriesQuery::class)
            ->whereIn('type', [ContentType::News, ContentType::Announcement])
            ->orderByDesc('published_at')
            ->paginate(10)
            ->withQueryString();

        GuestPageCache::doNotCachePastTheLastPage($request, $entries);

        $authors = $this->authorsById($reader, $entries->getCollection()->pluck('author_user_id')->all());

        return Inertia::render('content/Index', [
            'entries' => $entries->through(fn (ContentEntry $entry): array => PublicEntryData::ofModel(
                $entry,
                $authors[$entry->author_user_id]['username'] ?? null,
                $authors[$entry->author_user_id]['profileUrl'] ?? null,
                withBody: false,
            )->toArray()),
        ]);
    }

    public function show(Request $request, string $slug, ActionDispatcher $dispatcher): Response
    {
        $reader = $this->reader($request, $dispatcher);

        // A login-required entry is not in a visitor's builder at all, so it
        // 404s like an entry that does not exist.
        $entry = $reader->query(PublicEntriesQuery::class)->where('slug', $slug)->first();

        abort_if($entry === null, 404);

        $authors = $this->authorsById($reader, [$entry->author_user_id]);

        // Comments are Platform's (ADR-0076): the first page is embedded for
        // SSR, the thread component loads the rest.
        $subject = app(Subjects::class)->resolve('content', 'entry', $entry->getKey(), $request->user());
        $page = app(InteractionsReader::class)->commentPage($subject, $request->user());

        return Inertia::render('content/Show', [
            'entry' => PublicEntryData::ofModel(
                $entry,
                $authors[$entry->author_user_id]['username'] ?? null,
                $authors[$entry->author_user_id]['profileUrl'] ?? null,
            )->toArray(),
            'comments' => $entry->comments_enabled || $page->total > 0 ? $page->toArray() : null,
        ]);
    }

    /**
     * The site-wide banner's feed, fetched by the banner component the way
     * the notification bell fetches its own (ADR-0041 point 6's pattern).
     *
     * **Urgent announcements only.** A banner that carries every announcement
     * is wallpaper nobody reads; the normal ones are in the listing. That is
     * a presentation rule living where presentation belongs — Content still
     * declares urgency as intent and nothing more (D-CNT-08).
     */
    public function announcements(Request $request, ActionDispatcher $dispatcher): JsonResponse
    {
        $announcements = $this->reader($request, $dispatcher)->query(PublicEntriesQuery::class)
            ->where('type', ContentType::Announcement)
            ->where('urgency', Urgency::Urgent)
            ->orderByDesc('published_at')
            ->limit(3)
            ->get();

        return response()->json([
            'announcements' => PublicEntryData::ofModels($announcements, withBody: false),
        ]);
    }

    /**
     * A visitor has no actor: the named public one reads for them, and the
     * Query narrows what it may return. A signed-in person reads as themselves.
     */
    private function reader(Request $request, ActionDispatcher $dispatcher): ActionDispatcher
    {
        return $request->user() === null ? $dispatcher->as(Actor::system('content:public')) : $dispatcher;
    }

    /**
     * The handles behind a page's authors, one keyed lookup for the page
     * (`ProfileController::authorsById()`'s shape). The display name is read
     * too but stays on the server: it is the console's (ADR-0065).
     * `profileUrl` is `/u/{username}` — brand-relative, the same host the
     * page is on — only while Community is active for this brand AND this
     * viewer may open that profile (a link that would 404 is not printed); a row
     * without a handle (projected before the column existed, or tombstoned)
     * gets neither.
     *
     * @param  array<int, string|null>  $userIds
     * @return array<string, array{displayName: string, username: string|null, profileUrl: string|null}>
     */
    private function authorsById(ActionDispatcher $reader, array $userIds): array
    {
        $ids = array_values(array_unique(array_filter($userIds)));

        if ($ids === []) {
            return [];
        }

        $authors = $reader->query(AuthorsQuery::class)->whereKey($ids)->get();
        $openable = OpenableProfiles::among(
            // map-ok: the ids of the authors with a handle, handed to `OpenableProfiles`; nothing is serialized here.
            $authors->filter(fn (Author $author): bool => $author->username !== null)->map(fn (Author $author): string => (string) $author->getKey())->all(),
            auth()->user(),
            app(ModuleGate::class)->isActive('community'),
        );

        return $authors
            // map-ok: an author-by-id lookup handed to `PublicEntryData::ofModel`, which owns the response shape.
            ->mapWithKeys(fn (Author $author): array => [
                $author->getKey() => [
                    'displayName' => $author->display_name,
                    'username' => $author->username,
                    'profileUrl' => $author->username !== null && isset($openable[(string) $author->getKey()]) ? '/u/'.$author->username : null,
                ],
            ])
            ->all();
    }
}
