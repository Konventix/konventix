<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches\Testing;

use Closure;
use Konventix\GameOps\Enums\ConnectionKind;
use Konventix\GameOps\Matches\HandlerReport;
use Konventix\GameOps\Matches\HandlerState;
use Konventix\GameOps\Matches\MatchHandler;
use Konventix\GameOps\Matches\MatchSpec;
use Konventix\GameOps\Matches\SayOutcome;
use Konventix\GameOps\Matches\WebhookTarget;
use Konventix\GameOps\Models\GameOpsConnection;
use Konventix\GameOps\Models\MatchSession;
use Konventix\GameOps\Servers\ServerCredentials;
use Konventix\GameOps\Servers\ServerEndpoint;
use Throwable;

/**
 * An in-memory TMT2 for tests. Records every configure (including the RCON
 * password it was handed, so a test can prove the right one arrived), every
 * abort and probe; can be scripted with the next call's exception, a state
 * per match, and a closure that runs in the middle of `configure()` to stage
 * a desk action while the job is in flight. `parseWebhook()` takes the
 * already-normalised `HandlerReport::toArray()` shape. It also records every
 * line it was asked to `say()` (scripted outcomes in `$sayOutcomes`), and
 * every `result()` read (scripted per match with `setResult()`).
 */
final class FakeMatchHandler implements MatchHandler
{
    /** @var list<array{connectionId: string, spec: MatchSpec, server: ServerEndpoint, rconPassword: string, webhook: WebhookTarget}> */
    public array $configured = [];

    /** @var list<string> */
    public array $aborted = [];

    /** @var list<string> */
    public array $stateCalls = [];

    /** @var list<array{sessionId: string, line: string, connectionId: string}> */
    public array $said = [];

    /** @var list<SayOutcome> scripted answers, one per `say()`; `Sent` once empty */
    public array $sayOutcomes = [];

    /** @var list<string> */
    public array $resultCalls = [];

    /** @var list<string> connection ids `probe()` was asked about */
    public array $probed = [];

    /** @var 'ok'|'unauthorized'|'unreachable'|'failed' what `probe()` answers */
    public string $probeOutcome = 'ok';

    /** @var array<string, HandlerState> */
    private array $states = [];

    /** @var array<string, HandlerReport> */
    private array $results = [];

    private ?Throwable $nextFailure = null;

    private ?Closure $onConfigure = null;

    private ?Closure $onState = null;

    public function failNext(Throwable $exception): void
    {
        $this->nextFailure = $exception;
    }

    public function setState(string $handlerMatchId, HandlerState $state): void
    {
        $this->states[$handlerMatchId] = $state;
    }

    /** The finished match's result `result()` answers (D-GOP-34); null without one. */
    public function setResult(string $handlerMatchId, HandlerReport $report): void
    {
        $this->results[$handlerMatchId] = $report;
    }

    /**
     * A closure that runs on every `state()` probe, so a test can see what
     * the reconcile had already done when the liveness pass reached TMT2.
     */
    public function onState(Closure $callback): void
    {
        $this->onState = $callback;
    }

    public function onConfigure(Closure $callback): void
    {
        $this->onConfigure = $callback;
    }

    public function connectionKind(): ConnectionKind
    {
        return ConnectionKind::Tmt2;
    }

    public function probe(GameOpsConnection $connection): string
    {
        $this->probed[] = (string) $connection->getKey();
        $this->throwIfScripted();

        return $this->probeOutcome;
    }

    public function configure(GameOpsConnection $connection, MatchSpec $spec, ServerEndpoint $server, ServerCredentials $credentials, WebhookTarget $webhook): string
    {
        $this->configured[] = [
            'connectionId' => (string) $connection->getKey(),
            'spec' => $spec,
            'server' => $server,
            'rconPassword' => $credentials->rconPassword(),
            'webhook' => $webhook,
        ];

        // After recording, like every other fake method, so a retry test can
        // count the attempts a failing configure took.
        $this->throwIfScripted();

        // Numbered before the callback: a configure the callback triggers
        // (a manual server attached in flight) gets the next number.
        $id = 'tmt-'.count($this->configured);

        if ($this->onConfigure !== null) {
            $callback = $this->onConfigure;
            $this->onConfigure = null;
            $callback();
        }

        return $id;
    }

    public function state(GameOpsConnection $connection, string $handlerMatchId): HandlerState
    {
        $this->stateCalls[] = $handlerMatchId;

        if ($this->onState !== null) {
            ($this->onState)();
        }

        $this->throwIfScripted();

        return $this->states[$handlerMatchId] ?? new HandlerState(true, 'MATCH_MAP');
    }

    public function result(GameOpsConnection $connection, string $handlerMatchId): ?HandlerReport
    {
        $this->resultCalls[] = $handlerMatchId;
        $this->throwIfScripted();

        return $this->results[$handlerMatchId] ?? null;
    }

    public function abort(GameOpsConnection $connection, string $handlerMatchId): void
    {
        $this->aborted[] = $handlerMatchId;
        $this->throwIfScripted();
    }

    public function parseWebhook(array $payload, array $sideEntrantIds): ?HandlerReport
    {
        return isset($payload['kind'], $payload['occurredAt']) ? HandlerReport::ofArray($payload) : null;
    }

    public function say(GameOpsConnection $connection, MatchSession $session, string $line): SayOutcome
    {
        $this->said[] = ['sessionId' => (string) $session->getKey(), 'line' => $line, 'connectionId' => (string) $connection->getKey()];

        // After recording, like every other fake method.
        $this->throwIfScripted();

        return array_shift($this->sayOutcomes) ?? SayOutcome::Sent;
    }

    private function throwIfScripted(): void
    {
        if ($this->nextFailure !== null) {
            $failure = $this->nextFailure;
            $this->nextFailure = null;

            throw $failure;
        }
    }
}
