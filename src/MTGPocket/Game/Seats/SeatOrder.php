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

namespace MTGPocket\Game\Seats;

use MTGPocket\Game\Game;

/**
 * Pure N-player seat & APNAP topology helper (CR 101.4, CR 800).
 *
 * Supports 2 to N seats (including 4-player Commander/Brawl pods) with zero
 * hardcoded `seat === 0 ? 1 : 0` or `[0, 1]` assumptions.
 *
 * @since 0.9.0
 */
final readonly class SeatOrder
{
    /** @var int[] */
    private array $seats;

    /** @var array<int, true> */
    private array $eliminated;

    /**
     * @param int[] $seats      Ordered seat IDs in clockwise turn order (e.g. `[0, 1, 2, 3]`).
     * @param int[] $eliminated Seats that have lost / left the game.
     */
    public function __construct(array $seats, array $eliminated = [])
    {
        if ($seats === []) {
            throw new \InvalidArgumentException('SeatOrder requires at least one seat.');
        }
        $normalized = array_values(array_map('intval', $seats));
        if (count(array_unique($normalized)) !== count($normalized)) {
            throw new \InvalidArgumentException('SeatOrder seats must be unique.');
        }
        foreach ($normalized as $s) {
            if ($s < 0) {
                throw new \InvalidArgumentException('Seat IDs must be non-negative integers.');
            }
        }
        $this->seats = $normalized;

        $elim = [];
        foreach ($eliminated as $e) {
            $elim[(int) $e] = true;
        }
        $this->eliminated = $elim;
    }

    /**
     * Builds a {@see SeatOrder} directly from a {@see Game} instance.
     */
    public static function fromGame(Game $game): self
    {
        $seats = [];
        $eliminated = [];
        foreach ($game->players as $seat => $player) {
            $seats[] = (int) $seat;
            if ($player->lost) {
                $eliminated[] = (int) $seat;
            }
        }

        return new self($seats, $eliminated);
    }

    /**
     * Total number of seats in the match (including eliminated seats).
     */
    public function seatCount(): int
    {
        return count($this->seats);
    }

    /**
     * All seats still in the game, in turn order.
     *
     * @return int[]
     */
    public function activeSeats(): array
    {
        return array_values(array_filter(
            $this->seats,
            fn (int $seat): bool => ! isset($this->eliminated[$seat]),
        ));
    }

    /**
     * Whether `$seat` is a valid seat in this match.
     */
    public function isValidSeat(int $seat): bool
    {
        return in_array($seat, $this->seats, true);
    }

    /**
     * Returns the next active seat clockwise after `$fromSeat` (wrapping around),
     * or `null` if no active seats remain.
     */
    public function nextActiveSeat(int $fromSeat): ?int
    {
        $idx = array_search($fromSeat, $this->seats, true);
        if ($idx === false) {
            throw new \InvalidArgumentException("Unknown seat {$fromSeat}.");
        }
        $total = count($this->seats);
        for ($offset = 1; $offset <= $total; $offset++) {
            $candidate = $this->seats[($idx + $offset) % $total];
            if (! isset($this->eliminated[$candidate])) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * CR 101.4 APNAP order starting from `$activeSeat` and proceeding clockwise
     * through all active seats.
     *
     * @return int[]
     */
    public function apnapOrder(int $activeSeat): array
    {
        $idx = array_search($activeSeat, $this->seats, true);
        if ($idx === false) {
            throw new \InvalidArgumentException("Unknown seat {$activeSeat}.");
        }
        $total = count($this->seats);
        $order = [];
        for ($offset = 0; $offset < $total; $offset++) {
            $seat = $this->seats[($idx + $offset) % $total];
            if (! isset($this->eliminated[$seat])) {
                $order[] = $seat;
            }
        }

        return $order;
    }

    /**
     * All active opponents of `$seat` in clockwise turn order starting after `$seat`.
     *
     * @return int[]
     */
    public function opponentsOf(int $seat): array
    {
        return array_values(array_filter(
            $this->apnapOrder($seat),
            static fn (int $other): bool => $other !== $seat,
        ));
    }

    /**
     * All active defending players that `$attackerSeat` can attack (CR 508.1a / 802).
     *
     * @return int[]
     */
    public function attackableDefenders(int $attackerSeat): array
    {
        return $this->opponentsOf($attackerSeat);
    }

    /**
     * Parses a player target token (`p:<N>`) into a validated seat ID, or `null`.
     */
    public function parsePlayerTarget(string $target): ?int
    {
        if (preg_match('/^p:(\d+)$/D', $target, $m) !== 1) {
            return null;
        }
        $seat = (int) $m[1];

        return $this->isValidSeat($seat) ? $seat : null;
    }

    /**
     * Formats a validated seat ID into a player target token (`p:<N>`).
     */
    public function formatPlayerTarget(int $seat): string
    {
        if (! $this->isValidSeat($seat)) {
            throw new \InvalidArgumentException("Unknown seat {$seat}.");
        }

        return "p:{$seat}";
    }

    /**
     * Returns a new {@see SeatOrder} with `$seat` marked as eliminated.
     */
    public function withEliminated(int $seat): self
    {
        if (! $this->isValidSeat($seat)) {
            throw new \InvalidArgumentException("Unknown seat {$seat}.");
        }

        return new self($this->seats, [...array_keys($this->eliminated), $seat]);
    }
}
