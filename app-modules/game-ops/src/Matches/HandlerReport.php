<?php

declare(strict_types=1);

namespace Konventix\GameOps\Matches;

use Carbon\CarbonImmutable;

/**
 * One handler event, normalised (spec §5.2). Scores are maps won per entrant
 * ULID. `toArray()`/`ofArray()` are the only shape a queued job carries, so
 * no raw webhook body ever reaches the queue. `occurredAt` keeps its
 * microseconds: a job's unique id is built from it.
 */
final readonly class HandlerReport
{
    /**
     * @param  array<string, int>  $scores
     * @param  list<array{name: string, scores: array<string, int>}>  $maps
     * @param  array{steam_id64: string, player_name: string, message: string, team_chat: bool}|null  $chat  only for `ChatLine`; `steam_id64` is '' for a console line (TMT2's own `say`)
     */
    public function __construct(
        public HandlerReportKind $kind,
        public array $scores,
        public ?string $winnerEntrantId,
        public array $maps,
        public CarbonImmutable $occurredAt,
        public ?array $chat = null,
    ) {}

    /**
     * @return array{kind: string, scores: array<string, int>, winnerEntrantId: ?string, maps: list<array{name: string, scores: array<string, int>}>, occurredAt: string, chat: array{steam_id64: string, player_name: string, message: string, team_chat: bool}|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'scores' => $this->scores,
            'winnerEntrantId' => $this->winnerEntrantId,
            'maps' => $this->maps,
            'occurredAt' => $this->occurredAt->format('Y-m-d\TH:i:s.uP'),
            'chat' => $this->chat,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function ofArray(array $data): self
    {
        /** @var array<string, int> $scores */
        $scores = array_map(intval(...), (array) ($data['scores'] ?? []));

        /** @var list<array{name: string, scores: array<string, int>}> $maps */
        $maps = array_values(array_map(
            static fn (array $map): array => [
                'name' => (string) $map['name'],
                'scores' => array_map(intval(...), (array) $map['scores']),
            ],
            (array) ($data['maps'] ?? []),
        ));

        $chat = is_array($data['chat'] ?? null) ? $data['chat'] : null;

        return new self(
            kind: HandlerReportKind::from((string) $data['kind']),
            scores: $scores,
            winnerEntrantId: isset($data['winnerEntrantId']) ? (string) $data['winnerEntrantId'] : null,
            maps: $maps,
            occurredAt: CarbonImmutable::parse((string) $data['occurredAt']),
            chat: $chat === null ? null : [
                'steam_id64' => (string) ($chat['steam_id64'] ?? ''),
                'player_name' => (string) ($chat['player_name'] ?? ''),
                'message' => (string) ($chat['message'] ?? ''),
                'team_chat' => ($chat['team_chat'] ?? false) === true,
            ],
        );
    }
}
