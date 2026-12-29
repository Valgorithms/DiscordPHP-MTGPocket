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

use MTGPocket\Arena\Looks;
use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;
use MTGPocket\Game\GameRecord;
use MTGPocket\Game\Protocol\GameEvent;
use MTGPocket\Storage\SqliteStore;
use MTGPocket\Tutorial\PracticeBot;
use MTGPocket\Tutorial\StarterDecks;
use MTGPocket\Tutorial\Tutorial;

/**
 * Hosts live in-memory `MTGPocket\Game` instances backed by {@see SqliteStore}
 * WAL persistence, handles the canonical v1 internal & public endpoints, and
 * broadcasts per-seat redacted `GameView` + `GameEvent` updates to WebSocket
 * subscribers.
 */
final class MatchRoomManager
{
    /** How long a finished game stays in memory, and any other that nobody touches: all of them are in the store. */
    private const int KEEP_FINISHED = 600;
    private const int KEEP_IDLE = 21_600;

    /** How long a table waits for a second player. */
    private const int KEEP_WAITING = 3600;

    /** @var array<string, array{game: Game, mode: string, table_id: ?string, practice: bool, seq: int, players: list<array<string, mixed>>, begun: array<int, array>, touched: int, battle: array{id: string, name: string}|null, results: array<int, array<string, mixed>>|null, recent: list<list<array<string, mixed>>>}> */
    private array $rooms = [];

    /** @var array<string, array{body: array<string, mixed>, seat: array<string, mixed>, mode: string, touched: int}> Tables with one player, waiting for another. */
    private array $waiting = [];

    /** @var array<string, array<string, array{player: ?string, send: \Closure(array<string, mixed>): void}>> */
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
        private readonly ?ArenaPlayers $players = null,
        private readonly ?CardAssetCache $assets = null,
    ) {
        $this->protocol = $protocol ?? new DefaultProtocolAdapter();
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): int => time();
        $this->random = $random !== null ? \Closure::fromCallable($random) : static fn (): string => bin2hex(random_bytes(16));
    }

    /**
     * `POST /internal/v1/sessions/mint`.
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
     * `POST /internal/v1/matches/create`.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    public function createMatch(array $body): array
    {
        foreach (array_intersect(['practice', 'rulesStrict'], array_keys(array_filter($body, is_int(...)))) as $flag) {
            $body[$flag] = $body[$flag] !== 0; // A game world writes true and false as 1 and 0.
        }
        $mode = is_string($body['mode'] ?? null) && $body['mode'] !== '' ? strtolower(trim($body['mode'])) : 'casual';
        $life = is_int($body['life'] ?? null) ? $body['life'] : ($mode === 'commander' ? 40 : 20);
        $tableId = isset($body['tableId']) && is_string($body['tableId']) ? $body['tableId'] : null;
        $practice = (bool) ($body['practice'] ?? false);
        $seatsInput = is_array($body['seats'] ?? null) ? array_values($body['seats']) : [];

        if (count($seatsInput) < 1 || count($seatsInput) > 6) {
            throw new \InvalidArgumentException('Match creation requires 1 (practice) or 2 to 6 seats.');
        }

        $this->forget();
        if (count($seatsInput) === 1 && ($body['practice'] ?? null) === false) {
            return $this->openTable($body, (array) $seatsInput[0], $mode);
        }

        $battle = null;
        if (is_string($body['battle'] ?? null) && count($seatsInput) === 1 && $this->players !== null) {
            $practice = true;
            $opponent = $this->players->opponent(self::seatId((array) $seatsInput[0]), $body['battle']);
            $battle = ['id' => $body['battle'], 'name' => $opponent['name']];
            $seatsInput[] = ['id' => PracticeBot::ID] + $opponent;
        } elseif (count($seatsInput) === 1) {
            $practice = true;
            $seatsInput[] = [
                'id' => PracticeBot::ID,
                'name' => PracticeBot::NAME,
                'cards' => StarterDecks::cards(StarterDecks::BOT),
            ];
        }

        $matchId = is_string($body['matchId'] ?? null) ? $body['matchId'] : substr(($this->random)(), 0, 12);
        $seed = ($this->random)();

        $gameSeats = [];
        $playersMeta = [];
        foreach ($seatsInput as $idx => $seat) {
            if (! is_array($seat)) {
                throw new \InvalidArgumentException("Invalid seat payload at index {$idx}.");
            }
            $id = self::seatId($seat);
            if ($id === '') {
                throw new \InvalidArgumentException("Seat {$idx} requires id/account_id/ckey.");
            }
            if (in_array($id, array_column($gameSeats, 'id'), true)) {
                throw new \InvalidArgumentException('A player can take only one seat of a game.');
            }
            $name = (string) ($seat['name'] ?? $seat['displayName'] ?? $id);
            $seat = $this->withOwnDeck($seat);
            $cards = isset($seat['cards']) && is_array($seat['cards']) && $seat['cards'] !== []
                ? $seat['cards']
                : StarterDecks::cards($idx === 0 ? StarterDecks::PLAYER : StarterDecks::BOT);
            // What a request says of a player's own cards is not asked: their record knows what they unlocked.
            $back = $id === PracticeBot::ID ? $opponent['back'] ?? null : null;
            if ($id !== PracticeBot::ID && $this->players !== null) {
                ['back' => $back, 'pictures' => $pictures] = $this->players->looks($id);
                $cards = array_map(static fn (mixed $card): mixed => is_array($card) ? Looks::dress($card, $pictures) : $card, $cards);
            }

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
                'back' => $back,
            ];

            if ($this->assets !== null) {
                $this->assets->warmCards(array_values(array_filter($cards, is_array(...))));
                if (is_string($back) && $back !== '') {
                    $this->assets->enqueueWarm([['size' => 'small', 'face' => 'cardback', 'id' => $back]]);
                }
            }
        }

        $game = count($gameSeats) === 2
            ? Game::start($matchId, $gameSeats, $seed, $life)
            : Game::startMultiplayer($matchId, $gameSeats, $seed, $life);
        if (($body['rulesStrict'] ?? false) === true && method_exists($game, 'setRulesMode')) {
            $game->setRulesMode(Game::RULES_STRICT);
        }
        foreach ($seatsInput as $idx => $seat) {
            if (is_int($seat['life'] ?? null)) {
                $game->players[$idx]->life = $game->players[$idx]->lifeMark = $seat['life'];
            }
        }
        if (method_exists($game, 'enableEvents')) {
            $game->enableEvents(true);
            $game->drainEvents();
        }
        if ($practice && ($botSeat = $game->seatOf(PracticeBot::ID)) !== null) {
            PracticeBot::play($game, $botSeat);
            $game->drainEvents();
        }

        $seq = property_exists($game, 'eventSeq') ? (int) $game->eventSeq : 0;
        $this->rooms[$matchId] = [
            'game' => $game,
            'mode' => $mode,
            'table_id' => $tableId,
            'practice' => $practice,
            'seq' => $seq,
            'players' => $playersMeta,
            'begun' => [],
            'touched' => ($this->clock)(),
            'battle' => $battle,
            'results' => null,
            'recent' => [],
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

    /** Opens a table for one player and waits for another; see {@see join()}. */
    private function openTable(array $body, array $seat, string $mode): array
    {
        $id = self::seatId($seat);
        if ($id === '') {
            throw new \InvalidArgumentException('Seat 0 requires id/account_id/ckey.');
        }
        // One open table for each player: a new one takes the place of the last.
        foreach ($this->waiting as $other => $table) {
            if ($this->isSame(self::seatId($table['seat']), $id)) {
                $this->closeTable($other);
            }
        }
        // The deck they have now, so that no later change of it stops whoever joins.
        $seat = $this->withOwnDeck($seat);
        $matchId = substr(($this->random)(), 0, 12);
        $this->waiting[$matchId] = ['body' => $body, 'seat' => $seat, 'mode' => $mode, 'touched' => ($this->clock)()];

        return [
            'matchId' => $matchId,
            'mode' => $mode,
            'seq' => 0,
            'waiting' => true,
            'tableId' => is_string($body['tableId'] ?? null) ? $body['tableId'] : null,
            'players' => [['seat' => 0, 'id' => $id, 'name' => self::seatName($seat)]],
            'summary' => $this->summary($matchId),
        ];
    }

    /**
     * A seat with the deck its player uses, unless it brings cards of its own.
     *
     * @param array<string, mixed> $seat
     *
     * @return array<string, mixed>
     */
    private function withOwnDeck(array $seat): array
    {
        return isset($seat['cards']) || $this->players === null || self::seatId($seat) === PracticeBot::ID ? $seat : $seat + $this->players->seat(self::seatId($seat));
    }

    /** Writes down who won a game that has just ended, and pays for it. Practice games count for nothing. */
    private function settle(string $matchId): void
    {
        $room = &$this->rooms[$matchId];
        $game = $room['game'];
        if ($this->players === null || $game->stage !== Game::OVER || $room['results'] !== null || ($room['practice'] && $room['battle'] === null)) {
            return;
        }
        $room['results'] = [];
        foreach ($game->players as $seat => $player) {
            if ($player->id === PracticeBot::ID) {
                continue;
            }
            try {
                $result = $this->players->finished($player->id, $game->winner === null ? null : $game->winner === $seat, $game->turn, $room['battle']['id'] ?? null);
            } catch (\Throwable $e) {
                // The game is over all the same.
                error_log('[mtgpocket-server] '.$e);
                $result = null;
            }
            if ($result !== null) {
                $room['results'][$seat] = $result;
            }
        }
    }

    /** Takes a table away that still waits, and says so to whoever looks at it. */
    private function closeTable(string $matchId): void
    {
        unset($this->waiting[$matchId]);
        foreach ($this->subscribers[$matchId] ?? [] as $sub) {
            ($sub['send'])(['type' => 'closed', 'matchId' => $matchId]);
        }
        unset($this->subscribers[$matchId]);
    }

    /**
     * `POST /api/v1/matches/{id}/join`: takes the free seat of a table and starts the game.
     * Whoever has a seat there already just gets back to it.
     *
     * @param string               $matchId
     * @param array<string, mixed> $seat    As in `seats` of {@see createMatch()}.
     *
     * @return array<string, mixed> The view of the player who joined.
     */
    public function join(string $matchId, array $seat): array
    {
        $id = self::seatId($seat);
        if ($id === '') {
            throw new \InvalidArgumentException('Who joins?');
        }
        $table = $this->waiting[$matchId] ?? null;
        if ($table === null) {
            if ($this->resolveSeat($this->requireRoom($matchId)['game'], $id) === null) {
                throw new GameException('Both seats at that table are taken. You can watch the game.');
            }

            return $this->view($matchId, $id);
        }
        if (! $this->isSame(self::seatId($table['seat']), $id)) {
            unset($this->waiting[$matchId]);
            try {
                $this->createMatch(['matchId' => $matchId, 'seats' => [$table['seat'], $seat]] + $table['body']);
            } catch (\Throwable $e) {
                $this->waiting[$matchId] = $table;

                throw $e;
            }
            $this->broadcast($matchId, []);
        }

        return $this->view($matchId, $id);
    }

    /** @param array<string, mixed> $seat */
    private static function seatId(array $seat): string
    {
        return (string) ($seat['account_id'] ?? $seat['id'] ?? $seat['ckey'] ?? $seat['discord_id'] ?? '');
    }

    /** @param array<string, mixed> $seat */
    private static function seatName(array $seat): string
    {
        return (string) ($seat['name'] ?? $seat['displayName'] ?? self::seatId($seat));
    }

    /** Whether two ids are one person: the same id, or two that belong to one account. */
    private function isSame(string $one, string $other): bool
    {
        return $one === $other || $this->accountOf($one) === $this->accountOf($other);
    }

    private function accountOf(string $id): string
    {
        return (str_starts_with($id, 'd:') && ctype_digit(substr($id, 2))
            ? $this->store->findAccountByIdentity('discord', substr($id, 2))
            : $this->store->findAccountByIdentity('byond_ckey', strtolower($id))) ?? $id;
    }

    /** Lets go of games that are over or that nobody plays any more. They are loaded again when someone asks for them. */
    private function forget(): void
    {
        $now = ($this->clock)();
        foreach ($this->rooms as $matchId => $room) {
            $keep = $room['game']->stage === Game::OVER ? self::KEEP_FINISHED : self::KEEP_IDLE;
            if (! isset($this->subscribers[$matchId]) && $now - $room['touched'] > $keep) {
                unset($this->rooms[$matchId]);
            }
        }
        foreach ($this->waiting as $matchId => $table) {
            if ($now - $table['touched'] > self::KEEP_WAITING) {
                $this->closeTable($matchId);
            }
        }
    }

    /**
     * `GET /internal/v1/matches/{id}/summary`.
     *
     * @return array<string, mixed>
     */
    public function summary(string $matchId): array
    {
        if (($table = $this->waiting[$matchId] ?? null) !== null) {
            return [
                'matchId' => $matchId,
                'mode' => $table['mode'],
                'tableId' => is_string($table['body']['tableId'] ?? null) ? $table['body']['tableId'] : null,
                'seq' => 0,
                'stage' => 'waiting',
                'practice' => false,
                'winner' => null,
                'waitingOn' => [],
                'players' => [['seat' => 0, 'id' => self::seatId($table['seat']), 'name' => self::seatName($table['seat'])]],
            ];
        }
        $room = $this->requireRoom($matchId);
        $game = $room['game'];

        return [
            'matchId' => $matchId,
            'practice' => $room['practice'],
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
     * `GET /api/v1/matches`: tables that wait for a player, then games that go on.
     *
     * @param string|null $playerId For whom: says which of them are theirs.
     *
     * @return list<array<string, mixed>>
     */
    public function listActiveMatches(?string $playerId = null): array
    {
        $this->forget();
        $list = [];
        foreach ($this->waiting as $matchId => $table) {
            $yours = $playerId !== null && $this->isSame(self::seatId($table['seat']), $playerId);
            $list[] = $this->summary((string) $matchId) + ['yourSeat' => $yours ? 0 : null, 'joinable' => ! $yours];
        }
        foreach ($this->rooms as $matchId => $room) {
            if ($room['game']->stage !== Game::OVER) {
                $list[] = $this->summary((string) $matchId) + ['yourSeat' => $playerId === null ? null : $this->resolveSeat($room['game'], $playerId), 'joinable' => false];
            }
        }

        return $list;
    }

    /**
     * `GET /api/v1/matches/{id}/view`.
     *
     * @return array<string, mixed>
     */
    public function view(string $matchId, ?string $playerId = null, ?int $seatOverride = null): array
    {
        if (isset($this->waiting[$matchId])) {
            $summary = $this->summary($matchId);

            return [
                'protocolVersion' => DefaultProtocolAdapter::PROTOCOL_VERSION,
                'viewerSeat' => $playerId !== null && $this->isSame($summary['players'][0]['id'], $playerId) ? 0 : null,
            ] + $summary;
        }
        $room = $this->requireRoom($matchId);
        $game = $room['game'];
        $own = $seatOverride ?? ($playerId !== null ? $this->resolveSeat($game, $playerId) : null);
        $view = $this->protocol->viewForSeat($game, $own === null ? null : $this->seatPlayed($game, $own), $room['seq']);

        return $this->withPrompt($room, $own, $view);
    }

    /** The seat a player decides for now: another's while they control that player, otherwise their own. */
    private function seatPlayed(Game $game, int $own): int
    {
        return isset($game->players[$own]) && $game->stage !== Game::OVER ? $game->seatPlayedBy($game->players[$own]->id) ?? $own : $own;
    }

    /**
     * Adds what the player is asked, and takes out what is only for the engine.
     *
     * @param array<string, mixed> $room
     * @param array<string, mixed> $view
     *
     * @return array<string, mixed>
     */
    private function withPrompt(array $room, ?int $own, array $view): array
    {
        $game = $room['game'];
        $view['seq'] = $room['seq'];
        $view['practice'] = $room['practice'];
        $view['battle'] = $room['battle'];
        $view['result'] = $own === null ? null : $room['results'][$own] ?? null;
        $view['recentEvents'] = RecentEvents::forSeat($room['recent'], $own);
        $backs = array_column($room['players'], 'back', 'seat');
        foreach ($view['players'] as &$player) {
            $player['back'] = $backs[$player['seat']] ?? null;
        }
        unset($player);
        // The choice as the engine keeps it names cards and effects no player should see.
        if (is_array($view['pendingChoice'] ?? null)) {
            $view['pendingChoice'] = array_intersect_key($view['pendingChoice'], ['type' => true, 'seat' => true]);
        }
        unset($view['legalActions']['choiceOptions']);
        $view['prompt'] = null;
        if ($own === null || ! isset($game->players[$own])) {
            return $view;
        }
        $seat = $this->seatPlayed($game, $own);
        $view['ownSeat'] = $own;
        if (($by = $game->decidesFor($seat)) !== $own) {
            $view['legalActions'] = ['canPass' => false, 'plays' => [], 'abilities' => [], 'attackCandidates' => [], 'blockCandidates' => []];
            $view['decision'] = null;
            $view['prompt'] = ['id' => 'steered', 'decision' => null, 'kind' => 'wait', 'text' => "{$game->players[$by]->name} makes your decisions now.", 'options' => [], 'min' => 0, 'max' => 0, 'ordered' => false, 'buttons' => [], 'freeText' => null, 'cancel' => false];

            return $view;
        }
        $view['prompt'] = PromptView::forSeat($game, $seat, $room['begun'][$seat] ?? null);
        if ($room['practice'] && $game->stage !== Game::OVER) {
            $view['prompt']['tip'] = self::tip($game, $seat, $room['begun'][$seat] ?? null);
        }
        if ($seat !== $own) {
            $view['prompt']['text'] = "You make {$game->players[$seat]->name}'s decisions now. {$view['prompt']['text']}";
        }

        return $view;
    }

    /** The bot's tip for a beginner, in the words of these screens. */
    private static function tip(Game $game, int $seat, ?array $begun): ?string
    {
        $tip = Tutorial::tip($game, $seat, $game->decision($seat), $begun === null ? [] : ['cast' => true]);

        return $tip === null ? null : ucfirst(preg_replace('/\bthe bot\b/', 'your opponent', strtr($tip, ['**' => '', 'The ✅ cards' => 'The cards with a green edge'])));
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
     * @throws StaleCommand  When it was made for an older state of the game.
     * @throws GameException When the rules do not allow it; nothing changes.
     *
     * @return array{view: array<string, mixed>, events: list<array<string, mixed>>, seq: int, summary: array<string, mixed>}
     */
    public function handleCommand(string $matchId, string $playerId, array $command): array
    {
        // Screens send the command alone, or beside its envelope.
        if (is_array($command['command'] ?? null)) {
            $command = $command['command'];
        }
        $type = $command['type'] ?? null;
        if (isset($this->waiting[$matchId])) {
            if ($type !== 'concede' || ! $this->isSame(self::seatId($this->waiting[$matchId]['seat']), $playerId)) {
                throw new GameException('The game has not started. It waits for a second player.');
            }
            $view = ['stage' => 'closed', 'viewerSeat' => null] + $this->view($matchId, $playerId);
            $summary = ['stage' => 'closed'] + $this->summary($matchId);
            $this->closeTable($matchId);

            return ['seq' => 0, 'events' => [], 'view' => $view, 'summary' => $summary];
        }

        $room = &$this->requireRoom($matchId);
        $game = $room['game'];
        $own = $this->resolveSeat($game, $playerId);
        if ($own === null) {
            throw new GameException('You are not seated in this match.');
        }
        if (isset($command['expectedSeq']) && $command['expectedSeq'] !== $room['seq']) {
            throw new StaleCommand('The game has moved on. Look again and choose.');
        }
        unset($command['expectedSeq']);
        $room['touched'] = ($this->clock)();
        // What another player decides for you is theirs to do, except to give up.
        $seat = in_array($type, ['concede', 'set_auto_pass'], true) ? $own : $this->seatPlayed($game, $own);
        if ($seat !== $own || ! in_array($type, ['concede', 'set_auto_pass'], true)) {
            if ($game->decidesFor($seat) !== $own) {
                throw new GameException('Another player makes your decisions now.');
            }
        }

        $begun = $room['begun'][$seat] ?? null;
        try {
            $move = PlayerMoves::read($game, $seat, $command, $begun);
            $this->remember($room, $seat, $begun);
            if ($move === null) {
                $this->broadcast($matchId, [], $own);

                return ['seq' => $room['seq'], 'events' => [], 'view' => $this->view($matchId, $playerId), 'summary' => $this->summary($matchId)];
            }
            $seq = $room['seq'];
            $events = $this->protocol->dispatch($game, $seat, $move, $seq);
            if ($room['practice'] && ($botSeat = $game->seatOf(PracticeBot::ID)) !== null) {
                PracticeBot::play($game, $botSeat);
                $events = [...$events, ...$game->drainEvents()];
            }
        } catch (StaleCommand $e) {
            throw $e;
        } catch (GameException $e) {
            // Start over rather than keep a pick that cannot be used.
            $this->remember($room, $seat, null);

            throw $e;
        } catch (\Throwable $e) {
            // The game may have stopped halfway: go on from what was saved last.
            unset($room, $this->rooms[$matchId]);

            throw $e;
        }
        // Each change has a number of its own, also one that no event tells of.
        $game->eventSeq = $room['seq'] = max($seq, $game->eventSeq, $room['seq'] + 1);
        $room['begun'] = array_filter($room['begun'], fn (array $begun, int $of) => PlayerMoves::stillAsked($game, $of, $begun), ARRAY_FILTER_USE_BOTH);

        $room['recent'] = RecentEvents::add($room['recent'], $game, $events);

        $this->settle($matchId);
        $this->persistRoom($matchId, $events);
        $this->broadcast($matchId, $events);

        return [
            'seq' => $room['seq'],
            'events' => GameEvent::redactForSeat($events, $own),
            'view' => $this->view($matchId, $playerId),
            'summary' => $this->summary($matchId),
        ];
    }

    /** @param array<string, mixed> $room */
    private function remember(array &$room, int $seat, ?array $begun): void
    {
        if ($begun === null) {
            unset($room['begun'][$seat]);
        } else {
            $room['begun'][$seat] = $begun;
        }
    }

    /**
     * `GET /internal/v1/matches/{id}/replay`.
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
        $view = $this->view($matchId, $playerId);
        $subId = bin2hex(random_bytes(8));
        $this->subscribers[$matchId][$subId] = ['player' => $playerId, 'send' => \Closure::fromCallable($send)];
        ($this->subscribers[$matchId][$subId]['send'])(['type' => 'snapshot', 'seq' => $view['seq'] ?? 0, 'view' => $view]);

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
                'begun' => [],
                'touched' => ($this->clock)(),
                'battle' => $state['battle'] ?? null,
                'results' => $state['results'] ?? null,
                'recent' => [],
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
            ['game' => $room['game']->toArray(), 'practice' => $room['practice'], 'battle' => $room['battle'], 'results' => $room['results']],
            $room['seq'],
            $room['table_id'],
            $now,
        );
        $this->store->appendMatchEvents($matchId, $events, $now);
    }

    /**
     * Shows the game to everyone who looks at it, each with their own view.
     *
     * @param list<array<string, mixed>> $events
     * @param int|null                   $onlySeat Only to the screens of this seat, for what nobody else sees.
     */
    private function broadcast(string $matchId, array $events, ?int $onlySeat = null): void
    {
        $room = $this->rooms[$matchId];
        foreach ($this->subscribers[$matchId] ?? [] as $sub) {
            // Looked up anew: whoever watched a table may have taken a seat since.
            $seat = $sub['player'] === null ? null : $this->resolveSeat($room['game'], $sub['player']);
            if ($onlySeat !== null && $seat !== $onlySeat) {
                continue;
            }
            ($sub['send'])([
                'type' => 'update',
                'seq' => $room['seq'],
                'events' => GameEvent::redactForSeat($events, $seat),
                'view' => $this->view($matchId, $sub['player']),
            ]);
        }
    }
}
