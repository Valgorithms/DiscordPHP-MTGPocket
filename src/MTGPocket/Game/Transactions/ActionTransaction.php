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

namespace MTGPocket\Game\Transactions;

use MTGPocket\Game\Game;
use MTGPocket\Game\GameException;

/**
 * Snapshot-based atomic transaction helper implementing CR 734 (Handling
 * Illegal Actions): captures authoritative {@see Game::toArray()} state before
 * a multi-step spell cast or ability activation and cleanly restores it on
 * cancellation or failed payment with zero partial state corruption.
 *
 * @since 0.9.0
 */
final class ActionTransaction
{
    private const string OPEN = 'open';
    private const string COMMITTED = 'committed';
    private const string ROLLED_BACK = 'rolled_back';

    private string $status = self::OPEN;

    /**
     * @param array<string, mixed> $snapshot
     */
    private function __construct(
        private readonly array $snapshot,
    ) {
    }

    /**
     * Begins a new transaction by snapshotting `$game`.
     */
    public static function begin(Game $game): self
    {
        return new self($game->toArray());
    }

    /**
     * Executes `$fn($game)` inside a transaction; if it throws a
     * {@see GameException}, rolls back and returns the clean pre-action `Game`.
     *
     * @param callable(Game): void $fn
     *
     * @return array{ok: bool, game: Game, error: ?string}
     */
    public static function run(Game $game, callable $fn): array
    {
        $tx = self::begin($game);
        try {
            $fn($game);
            $tx->commit();

            return ['ok' => true, 'game' => $game, 'error' => null];
        } catch (GameException $e) {
            return ['ok' => false, 'game' => $tx->rollback(), 'error' => $e->getMessage()];
        }
    }

    /**
     * Marks the transaction as committed (cannot be rolled back afterward).
     */
    public function commit(): void
    {
        if ($this->status !== self::OPEN) {
            throw new \LogicException("Cannot commit transaction in state '{$this->status}'.");
        }
        $this->status = self::COMMITTED;
    }

    /**
     * Rolls back the transaction, returning a freshly rehydrated {@see Game}
     * identical to the pre-transaction snapshot.
     */
    public function rollback(): Game
    {
        if ($this->status !== self::OPEN) {
            throw new \LogicException("Cannot rollback transaction in state '{$this->status}'.");
        }
        $this->status = self::ROLLED_BACK;

        return Game::fromArray($this->snapshot);
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    public function isCommitted(): bool
    {
        return $this->status === self::COMMITTED;
    }

    public function isRolledBack(): bool
    {
        return $this->status === self::ROLLED_BACK;
    }

    /**
     * Returns the raw pre-transaction snapshot array.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        return $this->snapshot;
    }
}
