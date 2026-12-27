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
 * Explicit CR 601.2a–i transactional casting state machine:
 *
 *   ANNOUNCE -> MODES -> TARGETS -> DIVISIONS -> TOTAL_COST
 *     -> MANA_WINDOW (CR 601.2g) -> PAY_COSTS (CR 601.2h)
 *     -> COMMITTED | ROLLED_BACK (CR 734)
 *
 * Wraps {@see ActionTransaction} so that mana abilities activated during the
 * CR 601.2g window (tapped lands, mana dorks, treasures) are cleanly rewound
 * if the player cancels or fails final cost payment.
 *
 * @since 0.9.0
 */
final class CastingSession
{
    public const string ANNOUNCE = 'ANNOUNCE';
    public const string MODES = 'MODES';
    public const string TARGETS = 'TARGETS';
    public const string DIVISIONS = 'DIVISIONS';
    public const string TOTAL_COST = 'TOTAL_COST';
    public const string MANA_WINDOW = 'MANA_WINDOW';
    public const string PAY_COSTS = 'PAY_COSTS';
    public const string COMMITTED = 'COMMITTED';
    public const string ROLLED_BACK = 'ROLLED_BACK';

    private string $phase = self::ANNOUNCE;

    /** @var int[] */
    private array $modes = [];

    /** @var string[] */
    private array $targets = [];

    /** @var array<string, int> */
    private array $divisions = [];

    private int $x = 0;

    /** @var string|array<string, mixed> */
    private string|array $how;

    private readonly ActionTransaction $tx;

    private ?string $rollbackReason = null;

    /**
     * @param Game                        $game
     * @param int                         $seat
     * @param int                         $cardId
     * @param string|array<string, mixed> $how
     */
    private function __construct(
        private Game $game,
        public readonly int $seat,
        public readonly int $cardId,
        string|array $how = '',
    ) {
        $this->how = $how;
        $this->tx = ActionTransaction::begin($game);
    }

    /**
     * CR 601.2a: Begins a casting session by announcing a spell.
     *
     * @param string|array<string, mixed> $how
     */
    public static function announce(Game $game, int $seat, int $cardId, string|array $how = ''): self
    {
        if (! isset($game->players[$seat])) {
            throw new GameException('Unknown player seat.');
        }
        if (! isset($game->objects[$cardId])) {
            throw new GameException('Unknown card object.');
        }

        return new self($game, $seat, $cardId, $how);
    }

    public function phase(): string
    {
        return $this->phase;
    }

    public function game(): Game
    {
        return $this->game;
    }

    public function rollbackReason(): ?string
    {
        return $this->rollbackReason;
    }

    /**
     * CR 601.2b: Chooses modes and/or X value.
     *
     * @param int[] $modes
     */
    public function chooseModes(array $modes = [], int $x = 0): self
    {
        $this->assertPhase([self::ANNOUNCE, self::MODES]);
        if ($x < 0) {
            throw new GameException('Chosen X cannot be negative.');
        }
        $this->modes = array_values(array_map('intval', $modes));
        $this->x = $x;
        $this->phase = self::TARGETS;

        return $this;
    }

    /**
     * CR 601.2c: Declares targets.
     *
     * @param string[] $targets
     */
    public function chooseTargets(array $targets = []): self
    {
        $this->assertPhase([self::ANNOUNCE, self::MODES, self::TARGETS]);
        $this->targets = array_values(array_map('strval', $targets));
        $this->phase = self::DIVISIONS;

        return $this;
    }

    /**
     * CR 601.2d: Declares divisions/distributions among targets.
     *
     * @param array<string, int> $divisions
     */
    public function chooseDivisions(array $divisions = []): self
    {
        $this->assertPhase([self::TARGETS, self::DIVISIONS]);
        $this->divisions = array_map('intval', $divisions);
        $this->phase = self::TOTAL_COST;

        return $this;
    }

    /**
     * CR 601.2f -> 601.2g: Locks total cost and opens the interactive mana-ability window.
     */
    public function openManaWindow(): self
    {
        $this->assertPhase([self::ANNOUNCE, self::MODES, self::TARGETS, self::DIVISIONS, self::TOTAL_COST]);
        $this->phase = self::MANA_WINDOW;

        return $this;
    }

    /**
     * CR 601.2g: Activates a mana ability during the casting mana window.
     *
     * Supports both explicit activated mana abilities (`Game::isManaAbility`)
     * and basic/land tap-for-mana permanents (`CardDefinition::$manaAbility`).
     *
     * @throws GameException If not in MANA_WINDOW or the object has no usable mana ability.
     */
    public function activateManaAbility(int $objectId, ?int $abilityIndex = null, ?string $color = null): self
    {
        $this->assertPhase([self::MANA_WINDOW]);
        $object = $this->game->objects[$objectId] ?? null;
        if ($object === null || $object->controller !== $this->seat) {
            throw new GameException('You do not control that mana source.');
        }

        if ($abilityIndex !== null) {
            $ability = $object->definition()->activated[$abilityIndex] ?? null;
            if ($ability === null || ! Game::isManaAbility($ability)) {
                throw new GameException('Only mana abilities may be activated during CR 601.2g.');
            }
            $this->game->activate($this->seat, $objectId, $abilityIndex);

            return $this;
        }

        $manaAbility = $object->definition()->manaAbility;
        if ($manaAbility === null || $object->tapped) {
            throw new GameException('That permanent cannot be tapped for mana right now.');
        }
        $colors = (array) ($manaAbility['colors'] ?? []);
        $chosen = $color ?? ($colors[0] ?? 'C');
        if ($colors !== [] && ! in_array($chosen, $colors, true)) {
            throw new GameException("That source cannot produce {$chosen} mana.");
        }

        $object->tapped = true;
        $this->game->players[$this->seat]->manaPool->add($chosen, (int) ($manaAbility['count'] ?? 1));

        return $this;
    }

    /**
     * CR 601.2h–i: Pays costs and commits the spell to the stack.
     * On {@see GameException}, automatically rolls back via CR 734 and returns `false`.
     */
    public function payAndCommit(): bool
    {
        $this->assertPhase([self::TOTAL_COST, self::MANA_WINDOW]);
        $this->phase = self::PAY_COSTS;

        try {
            $this->game->cast($this->seat, $this->cardId, $this->x, $this->targets, $this->how);
            $this->tx->commit();
            $this->phase = self::COMMITTED;

            return true;
        } catch (GameException $e) {
            $this->game = $this->tx->rollback();
            $this->phase = self::ROLLED_BACK;
            $this->rollbackReason = $e->getMessage();

            return false;
        }
    }

    /**
     * Explicitly cancels the casting session and rolls back all intermediate
     * state (including mana abilities activated in CR 601.2g).
     */
    public function cancel(string $reason = 'Cancelled by player.'): Game
    {
        if ($this->phase === self::COMMITTED || $this->phase === self::ROLLED_BACK) {
            throw new \LogicException("Cannot cancel CastingSession in terminal phase '{$this->phase}'.");
        }
        $this->game = $this->tx->rollback();
        $this->phase = self::ROLLED_BACK;
        $this->rollbackReason = $reason;

        return $this->game;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return [
            'phase' => $this->phase,
            'seat' => $this->seat,
            'cardId' => $this->cardId,
            'x' => $this->x,
            'modes' => $this->modes,
            'targets' => $this->targets,
            'divisions' => $this->divisions,
            'rollbackReason' => $this->rollbackReason,
        ];
    }

    /**
     * @param string[] $allowed
     */
    private function assertPhase(array $allowed): void
    {
        if (! in_array($this->phase, $allowed, true)) {
            throw new \LogicException("Invalid CastingSession transition from '{$this->phase}'.");
        }
    }
}
