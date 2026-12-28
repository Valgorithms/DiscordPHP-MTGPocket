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

namespace MTGPocket\Game;

/**
 * Passing until something happens: a player who holds an instant does not have
 * to pass in every step just because they could cast it. It ends when an
 * opponent does something that this player could respond to, when they are
 * attacked, when what they waited for on the stack is done in their own main
 * phase, in their next main phase, and with anything they do themselves.
 * Whatever they are asked is asked as always.
 *
 * @since 0.9.0
 */
trait Passing
{
    /** @var array<int, array{turn: int, seen: list<int>, waited: bool, attacked: bool}> Seat => what there was when they began to pass. */
    private array $passing = [];

    /**
     * Passes priority, and goes on passing until something happens.
     *
     * @param int $seat
     *
     * @throws GameException When it is not theirs to pass.
     *
     * @return void
     */
    public function passUntilSomethingHappens(int $seat): void
    {
        $before = $this->passing;
        $this->passing[$seat] = [
            'turn' => $this->turn,
            'seen' => array_column($this->stack, 'id'),
            'waited' => $this->stack !== [],
            'attacked' => $this->isAttacked($seat),
        ];
        try {
            $this->pass($seat);
        } catch (GameException $e) {
            $this->passing = $before;

            throw $e;
        }
    }

    public function stopPassing(int $seat): void
    {
        unset($this->passing[$seat]);
    }

    public function isPassing(int $seat): bool
    {
        return isset($this->passing[$seat]);
    }

    /** Whether a player who could do something now passes all the same. When not, they are no longer passing. */
    private function goesOnPassing(int $seat): bool
    {
        $since = $this->passing[$seat] ?? null;
        if ($since === null) {
            return false;
        }
        if ($this->attackers === []) {
            $since['attacked'] = $this->passing[$seat]['attacked'] = false;
        }
        $theirs = array_column(array_filter($this->stack, fn (array $item) => $item['controller'] !== $seat), 'id');
        $ownMain = $seat === $this->active && $this->step->isMain() && $this->stack === [];
        if (array_diff($theirs, $since['seen']) !== []
            || (! $since['attacked'] && $this->isAttacked($seat))
            || ($ownMain && ($since['waited'] || $this->turn !== $since['turn']))
            || $this->hasToCast($seat) !== null) {
            unset($this->passing[$seat]);

            return false;
        }

        return true;
    }

    private function isAttacked(int $seat): bool
    {
        return $seat !== $this->active && $this->attackers !== [];
    }

    /** @return array<int, array{turn: int, seen: list<int>, waited: bool, attacked: bool}> */
    private static function restoredPassing(array $data): array
    {
        $passing = [];
        foreach ($data as $seat => $since) {
            $passing[(int) $seat] = [
                'turn' => (int) ($since['turn'] ?? 0),
                'seen' => array_values(array_map(intval(...), (array) ($since['seen'] ?? []))),
                'waited' => (bool) ($since['waited'] ?? false),
                'attacked' => (bool) ($since['attacked'] ?? false),
            ];
        }

        return $passing;
    }
}
