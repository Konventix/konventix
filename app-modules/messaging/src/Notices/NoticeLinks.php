<?php

declare(strict_types=1);

namespace Konventix\Messaging\Notices;

use Illuminate\Support\Facades\URL;
use Konventix\Messaging\Models\Notice;
use Konventix\Platform\Operators\OperatorSettings;

/**
 * The acknowledgement link a notice mail carries (D-NTF-04), absolute and
 * signed per recipient, so it works from a phone without a session.
 *
 * Signed *relative* (path and query only): the link is minted in a queue
 * worker or the scheduler, and it opens on the operator console's host,
 * which is not the host the URL generator knows there. The route checks it
 * with `signed:relative`. The link itself only shows the notice and a
 * button; the acknowledgement is a POST from that page, so a mail scanner
 * that follows every link acknowledges nothing.
 */
final class NoticeLinks
{
    /** How long an acknowledgement link lives: a week covers the longest delay a chain can wait (D-ESC-03). */
    public const int ACKNOWLEDGE_LINK_DAYS = 7;

    public const string ACKNOWLEDGE_ROUTE = 'messaging.notices.acknowledge.show';

    public const string ACKNOWLEDGE_STORE_ROUTE = 'messaging.notices.acknowledge.store';

    public function __construct(private readonly OperatorSettings $operatorSettings) {}

    public function acknowledgeUrl(Notice $notice, string $userId, ?string $messageBrandId): string
    {
        $path = URL::temporarySignedRoute(
            self::ACKNOWLEDGE_ROUTE,
            now()->addDays(self::ACKNOWLEDGE_LINK_DAYS),
            ['notice' => (string) $notice->getKey(), 'user' => $userId],
            absolute: false,
        );

        $base = $messageBrandId === null ? null : $this->operatorSettings->adminBaseUrlForBrand($messageBrandId);

        return rtrim($base ?? (string) config('app.url'), '/').'/'.ltrim($path, '/');
    }
}
