<?php

declare(strict_types=1);

namespace Konventix\Identity\Data;

use Konventix\Identity\Sessions\SessionSummary;
use Konventix\Identity\Support\UserAgent;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * One active session of an account as the console shows it (#800). Unlike
 * `SessionData` it carries no session id: the id is the credential of that
 * session, and the console ends sessions per account, never one by one.
 */
#[TypeScript]
final class UserSessionLineData extends Data
{
    public function __construct(
        public readonly string $device,
        public readonly ?string $ipAddress,
        public readonly string $lastActiveAt,
    ) {}

    /**
     * @param  iterable<SessionSummary>  $sessions
     * @return list<self>
     */
    public static function ofSummaries(iterable $sessions): array
    {
        $rows = [];

        foreach ($sessions as $session) {
            $rows[] = new self(
                UserAgent::describe($session->userAgent),
                $session->ipAddress,
                now()->setTimestamp($session->lastActivity)->toIso8601String(),
            );
        }

        return $rows;
    }
}
