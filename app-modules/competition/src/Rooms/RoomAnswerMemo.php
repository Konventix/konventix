<?php

declare(strict_types=1);

namespace Konventix\Competition\Rooms;

use Closure;
use WeakReference;

/**
 * The room subjects' answers for one request: the subject's row and each
 * person's side are read once, however often the room endpoints, the wall,
 * the activity reader and the channel ask (`canRead`, `canWrite`, `roleOf`
 * for every author on a page …); `exists()` is never asked of it — a slot
 * filled earlier in the request makes a room exist. Nothing about the *viewer's reach* is kept
 * here — `reachable()` and the capability are asked on every call.
 *
 * Bound `scoped()`, never `singleton()`: Octane forgets it after every
 * request. It also forgets itself when the request object changes, because
 * the test runner reuses scoped instances across requests and a refusal
 * must land on the very next request (D-CHT-03). Within one request an
 * answer is the one the request started with — a request that ends a
 * match and then asks again about its room still sees it running.
 */
final class RoomAnswerMemo
{
    /** @var array<string, mixed> */
    private array $answers = [];

    /** @var WeakReference<object>|null */
    private ?WeakReference $request = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $resolve
     * @return T
     */
    public function remember(string $key, Closure $resolve): mixed
    {
        $request = app()->bound('request') ? app('request') : null;

        if ($request !== $this->request?->get()) {
            $this->answers = [];
            $this->request = is_object($request) ? WeakReference::create($request) : null;
        }

        if (! array_key_exists($key, $this->answers)) {
            $this->answers[$key] = $resolve();
        }

        /** @var T */
        return $this->answers[$key];
    }
}
