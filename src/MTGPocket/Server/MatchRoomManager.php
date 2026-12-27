<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Server;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameRecord;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tutorial\PracticeBot;
use MTGPocket\Tutorial\StarterDecks;

/**
 * Hosts live in-memory `MTGPocket\Game` instances backed by {@see SqliteStore}
 * WAL persistence, handles the canonical v1 internal & public endpoints, and
 * broadcasts per-seat redacted `GameView` + `GameEvent` updates to WebSocket
 * subscribers.
 */
final class MatchRoomManager
{
    /** @var array<string, array{game: Game, mode: string, table_id: ?string, practice: bool, seq: int, players: list<array<string, mixed>>}> */
    private array $rooms = [];

    /** @var array<string, array<string, array{seat: ?int, send: \Closure(array<string, mixed>): void}>> */
    private array $subscribers = [];

    private ProtocolAdapterInterface $protocol;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @var \Closure(): string */
    private \Closure $random;

    public function __construct(
        private readonly SqliteStore $store,
        private readonly SessionMint $sessions,
        ?ProtocolAdapterInterface $protocol = null,
        ?callable $clock = null,
        ?callable $random = null,
    ) {
        $this->protocol = $protocol ?? new DefaultProtocolAdapter();
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->random = $random !== null ? \Closure::fromCallable($random) : static fn (): string => bin2hex(random_bytes(16));
    }

    /**
     * `POST /internal/v1/sessions/mint`
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function mintSession(array $body, string $wsBaseUrl = 'ws://127.0.0.1:45304', string $uiBaseUrl = '/mtg'): array
    {
        $ckey = isset($body['ckey']) && is_string($body['ckey']) ? $body['ckey'] : null;
        $discordId = isset($body['discord_id']) && is_string($body['discord_id']) ? $body['discord_id'] : null;
        $tableId = isset($body['tableId']) && is_string($body['tableId']) ? $body['tableId'] : null;
        $displayName = isset($body['displayName']) && is_string($body['displayName']) ? $body['displayName'] : '';

        $minted = $this->sessions->mint($ckey, $discordId, $tableId, $displayName);

        return $minted + [
            'wsUrl' => rtrim($wsBaseUrl, '/').'/ws/v1/matches',
            'uiUrl' => rtrim($uiBaseUrl, '/'),
        ];
    }

    /**
     * `POST /internal/v1/matches/create`
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function createMatch(array $body): array
    {
        $mode = is_string($body['mode'] ?? null) && $body['mode'] !== '' ? strtolower(trim($body['mode'])) : 'casual';
        $life = is_int($body['life'] ?? null) ? $body['life'] : ($mode === 'commander' ? 40 : 20);
        $tableId = isset($body['tableId']) && is_string($body['tableId']) ? $body['tableId'] : null;
        $practice = (bool) ($body['practice'] ?? false);
        $seatsInput = is_array($body['seats'] ?? null) ? array_values($body['seats']) : [];

        if (count($seatsInput) < 1 || count($seatsInput) > 6) {
            throw new \InvalidArgumentException('Match creation requires 1 (practice) or 2 to 6 seats.');
        }

        if (count($seatsInput) === 1) {
            $practice = true;
            $seatsInput[] = [
                'id' => PracticeBot::ID,
                'name' => PracticeBot::NAME,
                'cards' => StarterDecks::cards(StarterDecks::BOT),
            ];
        }

        $matchId = substr(($this->random)(), 0, 12);
        $seed = ($this->random)();

        $gameSeats = [];
        $playersMeta = [];
        foreach ($seatsInput as $idx => $seat) {
            if (! is_array($seat)) {
                throw new \InvalidArgumentException("Invalid seat payload at index {$idx}.");
            }
            $id = (string) ($seat['account_id'] ?? $seat['id'] ?? $seat['ckey'] ?? $seat['discord_id'] ?? '');
            if ($id === '') {
                throw new \InvalidArgumentException("Seat {$idx} requires id/account_id/ckey.");
            }
            $name = (string) ($seat['name'] ?? $seat['displayName'] ?? $id);
            $cards = isset($seat['cards']) && is_array($seat['cards']) && $seat['cards'] !== []
                ? $seat['cards']
                : StarterDecks::cards($idx === 0 ? StarterDecks::PLAYER : StarterDecks::BOT);

            $gameSeats[] = [
                'id' => $id,
                'name' => $name,
                'cards' => $cards,
                'commander' => $seat['commander'] ?? null,
                'side' => is_array($seat['side'] ?? null) ? $seat['side'] : [],
                'deckMin' => is_int($seat['deckMin'] ?? null) ? $seat['deckMin'] : 40,
            ];
            $playersMeta[] = [
                'seat' => $idx,
                'id' => $id,
                'name' => $name,
                'deckName' => (string) ($seat['deckName'] ?? ($idx === 0 ? StarterDecks::PLAYER_DECK : StarterDecks::BOT_DECK)),
            ];
        }

        $game = count($gameSeats) === 2
            ? Game::start($matchId, $gameSeats, $seed, $life)
            : Game::startMultiplayer($matchId, $gameSeats, $seed, $life);
        if (($body['rulesStrict'] ?? false) === true && method_exists($game, 'setRulesMode')) {
            $game->setRulesMode(Game::RULES_STRICT);
        }
        if (method_exists($game, 'enableEvents')) {
            $game->enableEvents(true);
            $game->drainEvents();
        }
        if ($practice && ($botSeat = $game->seatOf(PracticeBot::ID)) !== null) {
            PracticeBot::play($game, $botSeat);
        }

        $seq = property_exists($game, 'eventSeq') ? (int) $game->eventSeq : 0;
        $this->rooms[$matchId] = [
            'game' => $game,
            'mode' => $mode,
            'table_id' => $tableId,
            'practice' => $practice,
            'seq' => $seq,
            'players' => $playersMeta,
        ];

        $this->persistRoom($matchId, [[
            'seq' => $seq,
            'turn' => $game->turn,
            'step' => $game->step->value,
            'type' => 'match_created',
            'visibility' => 'public',
            'mode' => $mode,
        ]]);

        return [
            'matchId' => $matchId,
            'mode' => $mode,
            'seq' => $seq,
            'tableId' => $tableId,
            'players' => $playersMeta,
            'summary' => $this->summary($matchId),
        ];
    }

    /**
     * `GET /internal/v1/matches/{id}/summary`
     *
     * @return array<string, mixed>
     */
    public function summary(string $matchId): array
    {
        $room = $this->requireRoom($matchId);
        $game = $room['game'];

        return [
            'matchId' => $matchId,
            'mode' => $room['mode'],
            'tableId' => $room['table_id'],
            'seq' => $room['seq'],
            'stage' => $game->stage,
            'turn' => $game->turn,
            'step' => $game->step->value,
            'activeSeat' => $game->active,
            'winner' => $game->winner,
            'waitingOn' => array_values($game->waitingOn()),
            'players' => array_values(array_map(static fn ($p, int $s): array => [
                'seat' => $s,
                'id' => $p->id,
                'name' => $p->name,
                'life' => $p->life,
                'poison' => $p->poison,
                'lost' => $p->lost,
            ], $game->players, array_keys($game->players))),
        ];
    }

    /**
     * `GET /api/v1/matches`
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveMatches(): array
    {
        $list = [];
        foreach (array_keys($this->rooms) as $matchId) {
            $list[] = $this->summary($matchId);
        }

        return $list;
    }

    /**
     * `GET /api/v1/matches/{id}/view`
     *
     * @return array<string, mixed>
     */
    public function view(string $matchId, ?string $playerId = null, ?int $seatOverride = null): array
    {
        $room = $this->requireRoom($matchId);
        $seat = $seatOverride ?? ($playerId !== null ? $this->resolveSeat($room['game'], $playerId) : null);

        return $this->protocol->viewForSeat($room['game'], $seat, $room['seq']);
    }

    /**
     * Resolves a seat index for `$playerId`, checking direct seat ID match first
     * and falling back to linked SQLite account identities (`discord` / `byond_ckey`).
     */
    public function resolveSeat(Game $game, string $playerId): ?int
    {
        $seat = $game->seatOf($playerId);
        if ($seat !== null) {
            return $seat;
        }

        // If $playerId is an account_id UUID, check if any seated player resolves to that account.
        foreach ($game->players as $idx => $player) {
            $pid = $player->id;
            if (str_starts_with($pid, 'd:') && ctype_digit(substr($pid, 2))) {
                if ($this->store->findAccountByIdentity('discord', substr($pid, 2)) === $playerId) {
                    return $idx;
                }
            } elseif ($this->store->findAccountByIdentity('byond_ckey', strtolower($pid)) === $playerId) {
                return $idx;
            }
        }

        // If $playerId is `d:<discord_id>` or a ckey, check if its account_id is seated.
        $accountId = null;
        if (str_starts_with($playerId, 'd:') && ctype_digit(substr($playerId, 2))) {
            $accountId = $this->store->findAccountByIdentity('discord', substr($playerId, 2));
        } else {
            $accountId = $this->store->findAccountByIdentity('byond_ckey', strtolower($playerId));
        }

        return $accountId !== null ? $game->seatOf($accountId) : null;
    }

    /**
     * `POST /internal/v1/matches/{id}/command` (and WebSocket command frame).
     *
     * @param array<string, mixed> $command
     *
     * @return array{view: array<string, mixed>, events: list<array<string, mixed>>, seq: int, summary: array<string, mixed>}
     */
    public function handleCommand(string $matchId, string $playerId, array $command): array
    {
        $room = &$this->requireRoom($matchId);
        $game = $room['game'];
        $seat = $this->resolveSeat($game, $playerId);
        if ($seat === null) {
            throw new GameException('You are not seated in this match.');
        }

        if (isset($command['expectedSeq']) && (int) $command['expectedSeq'] !== $room['seq']) {
            throw new \RuntimeException("Stale command sequence: expected {$room['seq']}, got {$command['expectedSeq']}.");
        }

        $seq = $room['seq'];
        $events = $this->protocol->dispatch($game, $seat, $command, $seq);
        if ($room['practice'] && ($botSeat = $game->seatOf(PracticeBot::ID)) !== null) {
            PracticeBot::play($game, $botSeat);
        }
        $room['seq'] = $seq;

        $this->persistRoom($matchId, $events);
        $this->broadcast($matchId, $events);

        return [
            'seq' => $room['seq'],
            'events' => $events,
            'view' => $this->protocol->viewForSeat($game, $seat, $room['seq']),
            'summary' => $this->summary($matchId),
        ];
    }

    /**
     * `GET /internal/v1/matches/{id}/replay`
     *
     * @return array{matchId: string, seq: int, transcript: string, events: list<array<string, mixed>>}
     */
    public function replay(string $matchId): array
    {
        $room = $this->requireRoom($matchId);

        return [
            'matchId' => $matchId,
            'seq' => $room['seq'],
            'transcript' => GameRecord::render($room['game'], ['Match' => $matchId, 'Mode' => $room['mode']]),
            'events' => $this->store->loadMatchEvents($matchId),
        ];
    }

    /**
     * Registers a WebSocket subscriber for a match and returns its subscriber id.
     *
     * @param callable(array<string, mixed>): void $send
     */
    public function subscribe(string $matchId, ?string $playerId, callable $send): string
    {
        $room = $this->requireRoom($matchId);
        $seat = $playerId !== null ? $room['game']->seatOf($playerId) : null;
        $subId = bin2hex(random_bytes(8));
        $this->subscribers[$matchId][$subId] = [
            'seat' => $seat,
            'send' => \Closure::fromCallable($send),
        ];

        ($this->subscribers[$matchId][$subId]['send'])([
            'type' => 'snapshot',
            'view' => $this->protocol->viewForSeat($room['game'], $seat, $room['seq']),
        ]);

        return $subId;
    }

    public function unsubscribe(string $matchId, string $subscriberId): void
    {
        unset($this->subscribers[$matchId][$subscriberId]);
        if (($this->subscribers[$matchId] ?? []) === []) {
            unset($this->subscribers[$matchId]);
        }
    }

    /**
     * @return array{game: Game, mode: string, table_id: ?string, practice: bool, seq: int, players: list<array<string, mixed>>}
     */
    private function &requireRoom(string $matchId): array
    {
        if (! isset($this->rooms[$matchId])) {
            $loaded = $this->store->loadMatch($matchId);
            if ($loaded === null) {
                throw new \OutOfBoundsException("Match not found: {$matchId}");
            }
            $state = (array) $loaded['state'];
            $game = Game::fromArray((array) ($state['game'] ?? $state));
            if (method_exists($game, 'enableEvents')) {
                $game->enableEvents(true);
                $game->eventSeq = (int) $loaded['seq'];
            }
            $this->rooms[$matchId] = [
                'game' => $game,
                'mode' => (string) $loaded['mode'],
                'table_id' => $loaded['table_id'],
                'practice' => (bool) ($state['practice'] ?? false),
                'seq' => (int) $loaded['seq'],
                'players' => (array) $loaded['players'],
            ];
        }

        return $this->rooms[$matchId];
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function persistRoom(string $matchId, array $events): void
    {
        $room = $this->rooms[$matchId];
        $now = ($this->clock)();
        $this->store->saveMatch(
            $matchId,
            $room['mode'],
            $room['game']->stage,
            $room['players'],
            ['game' => $room['game']->toArray(), 'practice' => $room['practice']],
            $room['seq'],
            $room['table_id'],
            $now,
        );
        $this->store->appendMatchEvents($matchId, $events, $now);
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function broadcast(string $matchId, array $events): void
    {
        $subs = $this->subscribers[$matchId] ?? [];
        if ($subs === []) {
            return;
        }
        $room = $this->rooms[$matchId];
        foreach ($subs as $sub) {
            $subEvents = class_exists('MTGPocket\\Game\\Protocol\\GameEvent')
                ? \MTGPocket\Game\Protocol\GameEvent::redactForSeat($events, $sub['seat'])
                : $events;
            ($sub['send'])([
                'type' => 'update',
                'seq' => $room['seq'],
                'events' => $subEvents,
                'view' => $this->protocol->viewForSeat($room['game'], $sub['seat'], $room['seq']),
            ]);
        }
    }
}
