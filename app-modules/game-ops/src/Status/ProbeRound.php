<?php

declare(strict_types=1);

namespace Konventix\GameOps\Status;

use Konventix\GameOps\Enums\ServerKind;
use Konventix\GameOps\Servers\ProbeTarget;
use Konventix\GameOps\Status\Probes\A2sInfoSession;
use Konventix\GameOps\Status\Probes\ProbeSession;
use Konventix\GameOps\Status\Probes\SlpSession;

/**
 * Probes a list of servers at once (D-GOP-20). Every probe is a non-blocking
 * socket watched in one `stream_select` loop, so the round lasts as long as
 * the slowest probe's timeout, whatever the number of dead servers, and no
 * single server can hold a worker: each probe is cut off at `probe_timeout`
 * and the loop itself at `round_budget`, whatever is still open then counts
 * as a timeout. Opens no queue job and takes no queue slot, so lease jobs on
 * the `game-ops` queue are never held up by a status round.
 */
final class ProbeRound
{
    /**
     * @param  list<ProbeTarget>  $targets
     * @return array<string, ProbeResult> by `key()`
     */
    public function run(array $targets): array
    {
        $timeout = max(0.2, (float) config('game-ops.status.probe_timeout', 2.0));
        $budget = max(0.2, (float) config('game-ops.status.round_budget', 6.0));
        $started = microtime(true);

        /** @var array<string, ProbeResult> $results */
        $results = [];
        /** @var array<string, ProbeSession> $open */
        $open = [];
        /** @var array<string, float> $deadlines */
        $deadlines = [];

        foreach ($targets as $target) {
            $key = self::key($target);
            $session = $this->open($target);

            if ($session->finished()) {
                $results[$key] = $session->result() ?? ProbeResult::failed(ProbeResult::FAILURE_INVALID);
                $session->close();

                continue;
            }

            $open[$key] = $session;
            $deadlines[$key] = microtime(true) + $timeout;
        }

        while ($open !== []) {
            $now = microtime(true);

            foreach ($open as $key => $session) {
                if ($now >= $deadlines[$key] || $now - $started >= $budget) {
                    $session->expire();
                }
            }

            $this->collect($open, $results);

            if ($open === []) {
                break;
            }

            $this->wait($open);
            $this->collect($open, $results);
        }

        return $results;
    }

    public static function key(ProbeTarget $target): string
    {
        return $target->sourceType.':'.$target->sourceId;
    }

    private function open(ProbeTarget $target): ProbeSession
    {
        $ip = ProbeAddress::resolve($target->host);

        if ($ip === null || $target->port < 1 || $target->port > 65535) {
            return new FailedSession(ProbeResult::FAILURE_BLOCKED);
        }

        return match ($target->kind) {
            ServerKind::Cs2 => new A2sInfoSession($ip, $target->port),
            ServerKind::MinecraftJava => new SlpSession($target->host, $target->port, $ip),
        };
    }

    /**
     * Moves finished sessions out of `$open`.
     *
     * @param  array<string, ProbeSession>  $open
     * @param  array<string, ProbeResult>  $results
     */
    private function collect(array &$open, array &$results): void
    {
        foreach ($open as $key => $session) {
            if ($session->finished()) {
                $results[$key] = $session->result() ?? ProbeResult::failed(ProbeResult::FAILURE_INVALID);
                $session->close();
                unset($open[$key]);
            }
        }
    }

    /**
     * One `stream_select` over every open socket, at most 100 ms.
     *
     * @param  array<string, ProbeSession>  $open
     */
    private function wait(array $open): void
    {
        $read = [];
        $write = [];
        $byId = [];

        foreach ($open as $session) {
            $stream = $session->stream();

            if ($stream === null) {
                continue;
            }

            $byId[(int) $stream] = $session;
            $session->wantsWrite() ? $write[] = $stream : $read[] = $stream;
        }

        if ($read === [] && $write === []) {
            usleep(50_000);

            return;
        }

        $except = null;

        if (@stream_select($read, $write, $except, 0, 100_000) === false) {
            return;
        }

        foreach ($write as $stream) {
            $byId[(int) $stream]->writable();
        }

        foreach ($read as $stream) {
            $byId[(int) $stream]->readable();
        }
    }
}
