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

namespace MTGPocket\Storage;

use PDO;
use PDOException;

/**
 * SQLite WAL storage layer for `mtgpocket-server`.
 *
 * Configures `PRAGMA journal_mode=WAL`, `PRAGMA foreign_keys=ON`, and
 * `PRAGMA busy_timeout=5000`, provides `BEGIN IMMEDIATE` transaction
 * serialization, manages versioned schema migrations (accounts, identities,
 * matches, match_events, collections, decks, ladders, card_catalog + FTS5),
 * and supports safe online backups via `VACUUM INTO`.
 */
final class SqliteStore
{
    public const int SCHEMA_VERSION = 1;

    private PDO $pdo;
    private string $path;
    private bool $inTransaction = false;

    public function __construct(string $path)
    {
        if ($path !== ':memory:') {
            $this->assertNoSymlink($path);
            $dir = dirname($path);
            if ($dir !== '' && $dir !== '.' && ! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Cannot create SQLite directory: {$dir}");
            }
        }

        $this->path = $path;
        $this->pdo = new PDO(
            $path === ':memory:' ? 'sqlite::memory:' : 'sqlite:'.$path,
            null,
            null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );

        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        if ($path !== ':memory:') {
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA synchronous = NORMAL');
        }

        $this->migrate();
    }

    public function path(): string
    {
        return $this->path;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function journalMode(): string
    {
        return strtolower((string) $this->pdo->query('PRAGMA journal_mode')->fetchColumn());
    }

    public function foreignKeysEnabled(): bool
    {
        return (int) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    }

    public function schemaVersion(): int
    {
        return (int) $this->pdo->query('PRAGMA user_version')->fetchColumn();
    }

    /**
     * Runs `$fn` inside a `BEGIN IMMEDIATE` transaction (or re-entrantly if
     * already inside a transaction), rolling back on any throwable.
     *
     * @template T
     *
     * @param callable(PDO): T $fn
     *
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->inTransaction) {
            return $fn($this->pdo);
        }

        $this->pdo->exec('BEGIN IMMEDIATE');
        $this->inTransaction = true;
        try {
            $result = $fn($this->pdo);
            $this->pdo->exec('COMMIT');
            $this->inTransaction = false;

            return $result;
        } catch (\Throwable $e) {
            if ($this->inTransaction) {
                try {
                    $this->pdo->exec('ROLLBACK');
                } catch (PDOException) {
                }
                $this->inTransaction = false;
            }

            throw $e;
        }
    }

    /**
     * Creates a consistent, self-contained online SQLite backup using
     * `VACUUM INTO` (safe under WAL mode; never copies live `-wal` files).
     */
    public function vacuumInto(string $destPath): string
    {
        if (trim($destPath) === '' || str_contains($destPath, "\0")) {
            throw new \InvalidArgumentException('Backup destination path must be a non-empty path without NUL bytes.');
        }
        $this->assertNoSymlink($destPath);
        if (file_exists($destPath)) {
            throw new \RuntimeException("Backup destination already exists: {$destPath}");
        }
        $dir = dirname($destPath);
        if ($dir !== '' && $dir !== '.' && ! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Cannot create backup directory: {$dir}");
        }

        $stmt = $this->pdo->prepare('VACUUM INTO :dest');
        $stmt->execute([':dest' => $destPath]);

        return $destPath;
    }

    // ------------------------------------------------------------------
    // Accounts & Identities
    // ------------------------------------------------------------------

    /**
     * Resolves an existing account for `(provider, externalId)`, or creates
     * a new account and binds the identity inside a `BEGIN IMMEDIATE` transaction.
     *
     * @return array{account_id: string, display_name: string, created_at: int, updated_at: int}
     */
    public function resolveOrCreateAccount(string $provider, string $externalId, string $displayName = '', ?int $now = null): array
    {
        $provider = self::assertProvider($provider);
        $externalId = trim($externalId);
        if ($externalId === '') {
            throw new \InvalidArgumentException('External identity id must not be empty.');
        }
        $ts = $now ?? time();

        return $this->transaction(function (PDO $pdo) use ($provider, $externalId, $displayName, $ts): array {
            $stmt = $pdo->prepare(
                'SELECT a.account_id, a.display_name, a.created_at, a.updated_at'
                .' FROM account_identities i JOIN accounts a ON a.account_id = i.account_id'
                .' WHERE i.provider = :provider AND i.external_id = :external_id'
            );
            $stmt->execute([':provider' => $provider, ':external_id' => $externalId]);
            $row = $stmt->fetch();
            if (is_array($row)) {
                if ($displayName !== '' && $row['display_name'] !== $displayName) {
                    $upd = $pdo->prepare('UPDATE accounts SET display_name = :name, updated_at = :ts WHERE account_id = :id');
                    $upd->execute([':name' => $displayName, ':ts' => $ts, ':id' => $row['account_id']]);
                    $row['display_name'] = $displayName;
                    $row['updated_at'] = $ts;
                }

                return [
                    'account_id' => (string) $row['account_id'],
                    'display_name' => (string) $row['display_name'],
                    'created_at' => (int) $row['created_at'],
                    'updated_at' => (int) $row['updated_at'],
                ];
            }

            $accountId = self::uuidV4();
            $pdo->prepare('INSERT INTO accounts (account_id, display_name, created_at, updated_at) VALUES (:id, :name, :created, :updated)')
                ->execute([':id' => $accountId, ':name' => $displayName, ':created' => $ts, ':updated' => $ts]);
            $pdo->prepare('INSERT INTO account_identities (provider, external_id, account_id, linked_at) VALUES (:provider, :ext, :id, :ts)')
                ->execute([':provider' => $provider, ':ext' => $externalId, ':id' => $accountId, ':ts' => $ts]);

            return [
                'account_id' => $accountId,
                'display_name' => $displayName,
                'created_at' => $ts,
                'updated_at' => $ts,
            ];
        });
    }

    /**
     * Links an additional external identity (e.g. `byond_ckey` + `discord`)
     * to an existing account. Fails closed if the identity already belongs to
     * a different account.
     */
    public function linkIdentity(string $accountId, string $provider, string $externalId, ?int $now = null): void
    {
        $provider = self::assertProvider($provider);
        $externalId = trim($externalId);
        if ($externalId === '') {
            throw new \InvalidArgumentException('External identity id must not be empty.');
        }
        $ts = $now ?? time();

        $this->transaction(function (PDO $pdo) use ($accountId, $provider, $externalId, $ts): void {
            $stmt = $pdo->prepare('SELECT account_id FROM account_identities WHERE provider = :provider AND external_id = :ext');
            $stmt->execute([':provider' => $provider, ':ext' => $externalId]);
            $existing = $stmt->fetchColumn();
            if ($existing !== false) {
                if ((string) $existing !== $accountId) {
                    throw new \RuntimeException("Identity {$provider}:{$externalId} is already bound to another account.");
                }

                return;
            }

            $pdo->prepare('INSERT INTO account_identities (provider, external_id, account_id, linked_at) VALUES (:provider, :ext, :id, :ts)')
                ->execute([':provider' => $provider, ':ext' => $externalId, ':id' => $accountId, ':ts' => $ts]);
        });
    }

    /**
     * @return array<string, string> provider => external_id
     */
    public function identitiesForAccount(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT provider, external_id FROM account_identities WHERE account_id = :id ORDER BY provider');
        $stmt->execute([':id' => $accountId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['provider']] = (string) $row['external_id'];
        }

        return $out;
    }

    public function findAccountByIdentity(string $provider, string $externalId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT account_id FROM account_identities WHERE provider = :provider AND external_id = :ext');
        $stmt->execute([':provider' => self::assertProvider($provider), ':ext' => trim($externalId)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (string) $id;
    }

    // ------------------------------------------------------------------
    // Matches & Events
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $stateSnapshot
     */
    public function saveMatch(
        string $matchId,
        string $mode,
        string $status,
        array $players,
        array $stateSnapshot,
        int $seq = 0,
        ?string $tableId = null,
        ?int $now = null,
    ): void {
        $ts = $now ?? time();
        $playersJson = json_encode($players, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stateJson = json_encode($stateSnapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->transaction(function (PDO $pdo) use ($matchId, $mode, $status, $playersJson, $stateJson, $seq, $tableId, $ts): void {
            $pdo->prepare(
                'INSERT INTO matches (match_id, mode, status, table_id, seq, players_json, state_json, created_at, updated_at)'
                .' VALUES (:id, :mode, :status, :table_id, :seq, :players, :state, :created, :updated)'
                .' ON CONFLICT(match_id) DO UPDATE SET'
                .' mode = excluded.mode, status = excluded.status, table_id = excluded.table_id,'
                .' seq = excluded.seq, players_json = excluded.players_json, state_json = excluded.state_json,'
                .' updated_at = excluded.updated_at'
            )->execute([
                ':id' => $matchId,
                ':mode' => $mode,
                ':status' => $status,
                ':table_id' => $tableId,
                ':seq' => $seq,
                ':players' => $playersJson,
                ':state' => $stateJson,
                ':created' => $ts,
                ':updated' => $ts,
            ]);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function loadMatch(string $matchId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM matches WHERE match_id = :id');
        $stmt->execute([':id' => $matchId]);
        $row = $stmt->fetch();
        if (! is_array($row)) {
            return null;
        }

        return [
            'match_id' => (string) $row['match_id'],
            'mode' => (string) $row['mode'],
            'status' => (string) $row['status'],
            'table_id' => $row['table_id'] === null ? null : (string) $row['table_id'],
            'seq' => (int) $row['seq'],
            'players' => json_decode((string) $row['players_json'], true, 512, JSON_THROW_ON_ERROR),
            'state' => json_decode((string) $row['state_json'], true, 512, JSON_THROW_ON_ERROR),
            'created_at' => (int) $row['created_at'],
            'updated_at' => (int) $row['updated_at'],
        ];
    }

    /**
     * Appends one or more match events for replay/delta persistence.
     *
     * @param list<array<string, mixed>> $events
     */
    public function appendMatchEvents(string $matchId, array $events, ?int $now = null): void
    {
        if ($events === []) {
            return;
        }
        $ts = $now ?? time();

        $this->transaction(function (PDO $pdo) use ($matchId, $events, $ts): void {
            $stmt = $pdo->prepare(
                'INSERT INTO match_events (match_id, seq, event_type, visibility, payload_json, created_at)'
                .' VALUES (:match_id, :seq, :type, :vis, :payload, :ts)'
            );
            foreach ($events as $event) {
                $stmt->execute([
                    ':match_id' => $matchId,
                    ':seq' => (int) ($event['seq'] ?? 0),
                    ':type' => (string) ($event['type'] ?? 'event'),
                    ':vis' => (string) ($event['visibility'] ?? 'public'),
                    ':payload' => json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                    ':ts' => $ts,
                ]);
            }
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function loadMatchEvents(string $matchId, ?int $afterSeq = null): array
    {
        if ($afterSeq === null) {
            $stmt = $this->pdo->prepare(
                'SELECT payload_json FROM match_events WHERE match_id = :id ORDER BY seq ASC, id ASC'
            );
            $stmt->execute([':id' => $matchId]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT payload_json FROM match_events WHERE match_id = :id AND seq > :after ORDER BY seq ASC, id ASC'
            );
            $stmt->execute([':id' => $matchId, ':after' => $afterSeq]);
        }
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = json_decode((string) $row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Collections, Decks, Ladders
    // ------------------------------------------------------------------

    public function adjustCollectionCard(string $accountId, string $cardUuid, int $delta, ?int $now = null): int
    {
        $ts = $now ?? time();

        return $this->transaction(function (PDO $pdo) use ($accountId, $cardUuid, $delta, $ts): int {
            $stmt = $pdo->prepare('SELECT quantity FROM collections WHERE account_id = :acc AND card_uuid = :card');
            $stmt->execute([':acc' => $accountId, ':card' => $cardUuid]);
            $current = $stmt->fetchColumn();
            $next = ($current === false ? 0 : (int) $current) + $delta;
            if ($next < 0) {
                throw new \InvalidArgumentException("Insufficient copies of {$cardUuid}.");
            }
            if ($next === 0) {
                $pdo->prepare('DELETE FROM collections WHERE account_id = :acc AND card_uuid = :card')
                    ->execute([':acc' => $accountId, ':card' => $cardUuid]);
            } else {
                $pdo->prepare(
                    'INSERT INTO collections (account_id, card_uuid, quantity, updated_at) VALUES (:acc, :card, :qty, :ts)'
                    .' ON CONFLICT(account_id, card_uuid) DO UPDATE SET quantity = excluded.quantity, updated_at = excluded.updated_at'
                )->execute([':acc' => $accountId, ':card' => $cardUuid, ':qty' => $next, ':ts' => $ts]);
            }

            return $next;
        });
    }

    /**
     * @return array<string, int> card_uuid => quantity
     */
    public function getCollection(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT card_uuid, quantity FROM collections WHERE account_id = :acc ORDER BY card_uuid');
        $stmt->execute([':acc' => $accountId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['card_uuid']] = (int) $row['quantity'];
        }

        return $out;
    }

    /**
     * @param array<string, int> $mainCards
     * @param array<string, int> $sideCards
     */
    public function saveDeck(
        string $deckId,
        string $accountId,
        string $name,
        string $format,
        array $mainCards,
        array $sideCards = [],
        ?string $commander = null,
        ?int $now = null,
    ): void {
        $ts = $now ?? time();
        $this->transaction(function (PDO $pdo) use ($deckId, $accountId, $name, $format, $mainCards, $sideCards, $commander, $ts): void {
            $pdo->prepare(
                'INSERT INTO decks (deck_id, account_id, name, format, commander, main_json, side_json, updated_at)'
                .' VALUES (:id, :acc, :name, :fmt, :cmd, :main, :side, :ts)'
                .' ON CONFLICT(deck_id) DO UPDATE SET'
                .' name = excluded.name, format = excluded.format, commander = excluded.commander,'
                .' main_json = excluded.main_json, side_json = excluded.side_json, updated_at = excluded.updated_at'
            )->execute([
                ':id' => $deckId,
                ':acc' => $accountId,
                ':name' => $name,
                ':fmt' => $format,
                ':cmd' => $commander,
                ':main' => json_encode($mainCards, JSON_THROW_ON_ERROR),
                ':side' => json_encode($sideCards, JSON_THROW_ON_ERROR),
                ':ts' => $ts,
            ]);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDecks(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM decks WHERE account_id = :acc ORDER BY updated_at DESC, deck_id ASC');
        $stmt->execute([':acc' => $accountId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'deck_id' => (string) $row['deck_id'],
                'account_id' => (string) $row['account_id'],
                'name' => (string) $row['name'],
                'format' => (string) $row['format'],
                'commander' => $row['commander'] === null ? null : (string) $row['commander'],
                'main' => json_decode((string) $row['main_json'], true, 512, JSON_THROW_ON_ERROR),
                'side' => json_decode((string) $row['side_json'], true, 512, JSON_THROW_ON_ERROR),
                'updated_at' => (int) $row['updated_at'],
            ];
        }

        return $out;
    }

    public function updateLadder(string $mode, string $accountId, int $rating, int $wins, int $losses, int $draws, ?int $now = null): void
    {
        $ts = $now ?? time();
        $this->transaction(function (PDO $pdo) use ($mode, $accountId, $rating, $wins, $losses, $draws, $ts): void {
            $pdo->prepare(
                'INSERT INTO ladders (mode, account_id, rating, wins, losses, draws, updated_at)'
                .' VALUES (:mode, :acc, :rating, :wins, :losses, :draws, :ts)'
                .' ON CONFLICT(mode, account_id) DO UPDATE SET'
                .' rating = excluded.rating, wins = excluded.wins, losses = excluded.losses,'
                .' draws = excluded.draws, updated_at = excluded.updated_at'
            )->execute([
                ':mode' => $mode,
                ':acc' => $accountId,
                ':rating' => $rating,
                ':wins' => $wins,
                ':losses' => $losses,
                ':draws' => $draws,
                ':ts' => $ts,
            ]);
        });
    }

    /**
     * @return list<array{account_id: string, rating: int, wins: int, losses: int, draws: int}>
     */
    public function ladderStandings(string $mode, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT account_id, rating, wins, losses, draws FROM ladders'
            .' WHERE mode = :mode ORDER BY rating DESC, wins DESC, account_id ASC LIMIT :limit'
        );
        $stmt->bindValue(':mode', $mode);
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn (array $row): array => [
            'account_id' => (string) $row['account_id'],
            'rating' => (int) $row['rating'],
            'wins' => (int) $row['wins'],
            'losses' => (int) $row['losses'],
            'draws' => (int) $row['draws'],
        ], $stmt->fetchAll());
    }

    // ------------------------------------------------------------------
    // Card Catalog + FTS5 Search
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $card
     */
    public function upsertCatalogCard(array $card): void
    {
        $uuid = (string) ($card['uuid'] ?? '');
        $name = (string) ($card['name'] ?? '');
        $setCode = strtoupper((string) ($card['setCode'] ?? $card['set_code'] ?? ''));
        if ($uuid === '' || $name === '' || $setCode === '') {
            throw new \InvalidArgumentException('Catalog card requires uuid, name, and setCode.');
        }

        $typeLine = (string) ($card['type'] ?? '');
        $oracleText = (string) ($card['text'] ?? '');
        $rarity = (string) ($card['rarity'] ?? 'common');
        $manaValue = (float) ($card['manaValue'] ?? 0.0);
        $scryfallId = isset($card['scryfallId']) && is_string($card['scryfallId']) ? $card['scryfallId'] : null;
        $layout = isset($card['layout']) && is_string($card['layout']) ? $card['layout'] : null;
        $dataJson = json_encode($card, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        $this->transaction(function (PDO $pdo) use ($uuid, $name, $setCode, $rarity, $manaValue, $typeLine, $oracleText, $scryfallId, $layout, $dataJson): void {
            $pdo->prepare(
                'INSERT INTO card_catalog (uuid, set_code, name, rarity, mana_value, type_line, oracle_text, scryfall_id, layout, data_json)'
                .' VALUES (:uuid, :set, :name, :rarity, :mv, :type, :text, :scry, :layout, :data)'
                .' ON CONFLICT(uuid) DO UPDATE SET'
                .' set_code = excluded.set_code, name = excluded.name, rarity = excluded.rarity,'
                .' mana_value = excluded.mana_value, type_line = excluded.type_line, oracle_text = excluded.oracle_text,'
                .' scryfall_id = excluded.scryfall_id, layout = excluded.layout, data_json = excluded.data_json'
            )->execute([
                ':uuid' => $uuid,
                ':set' => $setCode,
                ':name' => $name,
                ':rarity' => $rarity,
                ':mv' => $manaValue,
                ':type' => $typeLine,
                ':text' => $oracleText,
                ':scry' => $scryfallId,
                ':layout' => $layout,
                ':data' => $dataJson,
            ]);
        });
    }

    /**
     * Full-text search against `card_catalog_fts` (FTS5), returning decoded card arrays.
     *
     * @return list<array<string, mixed>>
     */
    public function searchCatalog(string $query, int $limit = 25): array
    {
        $terms = preg_split('/\s+/', trim($query)) ?: [];
        $terms = array_values(array_filter(array_map(
            static fn (string $term): string => preg_replace('/[^A-Za-z0-9_-]+/', '', $term) ?? '',
            $terms,
        ), static fn (string $term): bool => $term !== ''));

        if ($terms === []) {
            $stmt = $this->pdo->prepare('SELECT data_json FROM card_catalog ORDER BY name ASC LIMIT :limit');
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
        } else {
            $ftsQuery = implode(' AND ', array_map(static fn (string $t): string => '"'.$t.'"*', $terms));
            $stmt = $this->pdo->prepare(
                'SELECT c.data_json FROM card_catalog_fts f'
                .' JOIN card_catalog c ON c.rowid = f.rowid'
                .' WHERE card_catalog_fts MATCH :q'
                .' ORDER BY bm25(card_catalog_fts), c.name ASC LIMIT :limit'
            );
            $stmt->bindValue(':q', $ftsQuery);
            $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
            $stmt->execute();
        }

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = json_decode((string) $row['data_json'], true, 512, JSON_THROW_ON_ERROR);
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Schema Migrations
    // ------------------------------------------------------------------

    private function migrate(): void
    {
        $current = $this->schemaVersion();
        if ($current >= self::SCHEMA_VERSION) {
            return;
        }

        $this->transaction(function (PDO $pdo) use ($current): void {
            if ($current < 1) {
                $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS accounts (
    account_id TEXT PRIMARY KEY,
    display_name TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);

CREATE TABLE IF NOT EXISTS account_identities (
    provider TEXT NOT NULL,
    external_id TEXT NOT NULL,
    account_id TEXT NOT NULL REFERENCES accounts(account_id) ON DELETE CASCADE,
    linked_at INTEGER NOT NULL,
    PRIMARY KEY (provider, external_id)
);
CREATE INDEX IF NOT EXISTS idx_account_identities_account ON account_identities(account_id);

CREATE TABLE IF NOT EXISTS matches (
    match_id TEXT PRIMARY KEY,
    mode TEXT NOT NULL,
    status TEXT NOT NULL,
    table_id TEXT NULL,
    seq INTEGER NOT NULL DEFAULT 0,
    players_json TEXT NOT NULL,
    state_json TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_matches_status ON matches(status, updated_at DESC);

CREATE TABLE IF NOT EXISTS match_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    match_id TEXT NOT NULL REFERENCES matches(match_id) ON DELETE CASCADE,
    seq INTEGER NOT NULL,
    event_type TEXT NOT NULL,
    visibility TEXT NOT NULL DEFAULT 'public',
    payload_json TEXT NOT NULL,
    created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_match_events_match_seq ON match_events(match_id, seq);

CREATE TABLE IF NOT EXISTS collections (
    account_id TEXT NOT NULL REFERENCES accounts(account_id) ON DELETE CASCADE,
    card_uuid TEXT NOT NULL,
    quantity INTEGER NOT NULL CHECK(quantity > 0),
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (account_id, card_uuid)
);

CREATE TABLE IF NOT EXISTS decks (
    deck_id TEXT PRIMARY KEY,
    account_id TEXT NOT NULL REFERENCES accounts(account_id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    format TEXT NOT NULL,
    commander TEXT NULL,
    main_json TEXT NOT NULL,
    side_json TEXT NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_decks_account ON decks(account_id);

CREATE TABLE IF NOT EXISTS ladders (
    mode TEXT NOT NULL,
    account_id TEXT NOT NULL REFERENCES accounts(account_id) ON DELETE CASCADE,
    rating INTEGER NOT NULL,
    wins INTEGER NOT NULL DEFAULT 0,
    losses INTEGER NOT NULL DEFAULT 0,
    draws INTEGER NOT NULL DEFAULT 0,
    updated_at INTEGER NOT NULL,
    PRIMARY KEY (mode, account_id)
);
CREATE INDEX IF NOT EXISTS idx_ladders_mode_rating ON ladders(mode, rating DESC, wins DESC);

CREATE TABLE IF NOT EXISTS card_catalog (
    uuid TEXT PRIMARY KEY,
    set_code TEXT NOT NULL,
    name TEXT NOT NULL,
    rarity TEXT NOT NULL,
    mana_value REAL NOT NULL DEFAULT 0,
    type_line TEXT NOT NULL DEFAULT '',
    oracle_text TEXT NOT NULL DEFAULT '',
    scryfall_id TEXT NULL,
    layout TEXT NULL,
    data_json TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_card_catalog_set ON card_catalog(set_code);
CREATE INDEX IF NOT EXISTS idx_card_catalog_name ON card_catalog(name);

CREATE VIRTUAL TABLE IF NOT EXISTS card_catalog_fts USING fts5(
    name,
    type_line,
    oracle_text,
    set_code,
    content='card_catalog',
    content_rowid='rowid'
);

CREATE TRIGGER IF NOT EXISTS card_catalog_ai AFTER INSERT ON card_catalog BEGIN
    INSERT INTO card_catalog_fts(rowid, name, type_line, oracle_text, set_code)
    VALUES (new.rowid, new.name, new.type_line, new.oracle_text, new.set_code);
END;

CREATE TRIGGER IF NOT EXISTS card_catalog_ad AFTER DELETE ON card_catalog BEGIN
    INSERT INTO card_catalog_fts(card_catalog_fts, rowid, name, type_line, oracle_text, set_code)
    VALUES ('delete', old.rowid, old.name, old.type_line, old.oracle_text, old.set_code);
END;

CREATE TRIGGER IF NOT EXISTS card_catalog_au AFTER UPDATE ON card_catalog BEGIN
    INSERT INTO card_catalog_fts(card_catalog_fts, rowid, name, type_line, oracle_text, set_code)
    VALUES ('delete', old.rowid, old.name, old.type_line, old.oracle_text, old.set_code);
    INSERT INTO card_catalog_fts(rowid, name, type_line, oracle_text, set_code)
    VALUES (new.rowid, new.name, new.type_line, new.oracle_text, new.set_code);
END;
SQL);
                $pdo->exec('PRAGMA user_version = '.self::SCHEMA_VERSION);
            }
        });
    }

    private function assertNoSymlink(string $path): void
    {
        if (is_link($path)) {
            throw new \RuntimeException("Refusing symlinked SQLite path: {$path}");
        }
        foreach ([$path.'-wal', $path.'-shm'] as $sidecar) {
            if (is_link($sidecar)) {
                throw new \RuntimeException("Refusing symlinked SQLite sidecar: {$sidecar}");
            }
        }
    }

    private static function assertProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));
        if (! in_array($provider, ['discord', 'byond_ckey', 'guest_ckey', 'web'], true)) {
            throw new \InvalidArgumentException("Unsupported identity provider: {$provider}");
        }

        return $provider;
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
