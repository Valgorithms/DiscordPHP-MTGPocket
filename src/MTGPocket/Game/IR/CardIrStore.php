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

namespace MTGPocket\Game\IR;

/**
 * Fast compiled-IR cache backed by SQLite (WAL) or a JSON bundle file,
 * keyed by `(cardKey, oracleHash, schemaVersion)` with automatic miss fallback
 * to {@see CardIrCompiler}.
 *
 * @since 0.9.0
 */
final class CardIrStore
{
    private ?\PDO $pdo = null;

    /** @var array<string, array<string, mixed>> */
    private array $jsonIndex = [];

    private ?string $jsonPath = null;

    private int $hits = 0;
    private int $misses = 0;

    private function __construct(
        private readonly CardIrCompiler $compiler,
    ) {
    }

    /**
     * Opens or initializes a SQLite-backed IR store.
     */
    public static function sqlite(string $path, ?CardIrCompiler $compiler = null): self
    {
        $dir = dirname($path);
        if ($path !== ':memory:' && ! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        $store = new self($compiler ?? new CardIrCompiler());
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        if ($path !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode=WAL;');
        }
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS card_ir (
                card_key TEXT PRIMARY KEY,
                name TEXT NOT NULL,
                oracle_hash TEXT NOT NULL,
                schema_version INTEGER NOT NULL,
                ir_json TEXT NOT NULL
            )'
        );
        $store->pdo = $pdo;

        return $store;
    }

    /**
     * Opens or initializes a JSON-file-backed IR bundle store.
     */
    public static function json(string $path, ?CardIrCompiler $compiler = null): self
    {
        $store = new self($compiler ?? new CardIrCompiler());
        $store->jsonPath = $path;
        if (is_file($path)) {
            $decoded = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            if (is_array($decoded) && isset($decoded['cards']) && is_array($decoded['cards'])) {
                $store->jsonIndex = $decoded['cards'];
            }
        }

        return $store;
    }

    /**
     * Stores a validated {@see CardIr} record.
     */
    public function put(CardIr $ir): void
    {
        $payload = $ir->toArray();
        if ($this->pdo !== null) {
            $stmt = $this->pdo->prepare(
                'INSERT OR REPLACE INTO card_ir (card_key, name, oracle_hash, schema_version, ir_json)
                 VALUES (:key, :name, :hash, :ver, :json)'
            );
            $stmt->execute([
                ':key' => $ir->cardKey,
                ':name' => $ir->name,
                ':hash' => $ir->oracleHash,
                ':ver' => $ir->schemaVersion,
                ':json' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);

            return;
        }

        $this->jsonIndex[$ir->cardKey] = $payload;
    }

    /**
     * Flushes an in-memory JSON bundle store to disk atomically.
     */
    public function flush(): void
    {
        if ($this->jsonPath === null) {
            return;
        }
        $dir = dirname($this->jsonPath);
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $envelope = [
            'schemaVersion' => IrSchema::SCHEMA_VERSION,
            'count' => count($this->jsonIndex),
            'cards' => $this->jsonIndex,
        ];
        $tmp = $this->jsonPath.'.tmp.'.getmypid();
        file_put_contents($tmp, json_encode($envelope, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        rename($tmp, $this->jsonPath);
    }

    /**
     * Fetches a cached {@see CardIr} matching `$cardKey` (and optional `$oracleHash` + current schema version).
     */
    public function get(string $cardKey, ?string $oracleHash = null): ?CardIr
    {
        if ($this->pdo !== null) {
            $stmt = $this->pdo->prepare('SELECT oracle_hash, schema_version, ir_json FROM card_ir WHERE card_key = :key');
            $stmt->execute([':key' => $cardKey]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (! is_array($row)) {
                return null;
            }
            if ((int) $row['schema_version'] !== IrSchema::SCHEMA_VERSION) {
                return null;
            }
            if ($oracleHash !== null && (string) $row['oracle_hash'] !== $oracleHash) {
                return null;
            }

            return CardIr::fromArray(json_decode((string) $row['ir_json'], true, flags: JSON_THROW_ON_ERROR));
        }

        $row = $this->jsonIndex[$cardKey] ?? null;
        if (! is_array($row)) {
            return null;
        }
        if (($row['schemaVersion'] ?? null) !== IrSchema::SCHEMA_VERSION) {
            return null;
        }
        if ($oracleHash !== null && ($row['oracleHash'] ?? null) !== $oracleHash) {
            return null;
        }

        return CardIr::fromArray($row);
    }

    /**
     * Returns the cached {@see CardIr} on `(cardKey, oracleHash)` hit, or
     * compiles and caches it on miss.
     *
     * @param array<string, mixed> $cardData
     */
    public function getOrCompile(array $cardData): CardIr
    {
        $oracleHash = CardIrCompiler::oracleHash($cardData);
        $candidateKey = (string) ($cardData['uuid'] ?? $cardData['key'] ?? '');
        if ($candidateKey !== '') {
            $cached = $this->get($candidateKey, $oracleHash);
            if ($cached !== null) {
                $this->hits++;

                return $cached;
            }
        }

        $this->misses++;
        $compiled = $this->compiler->compile($cardData);
        $this->put($compiled);

        return $compiled;
    }

    /**
     * @return array{hits: int, misses: int, stored: int}
     */
    public function stats(): array
    {
        $stored = $this->pdo !== null
            ? (int) $this->pdo->query('SELECT COUNT(*) FROM card_ir')->fetchColumn()
            : count($this->jsonIndex);

        return [
            'hits' => $this->hits,
            'misses' => $this->misses,
            'stored' => $stored,
        ];
    }
}
