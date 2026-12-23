<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * What enters tapped, what untaps during someone else's untap step, and how
 * many cards a hand may have, as {@see StandingText} writes it.
 *
 * @since 0.8.0
 */
trait Standing
{
    /**
     * What the standing rules of one sort say now.
     *
     * @param string $sort The first words of the keyword.
     *
     * @return array<int, array{0: GameObject, 1: string}> Whose rule, and the rest of it, in the order they came.
     */
    private function standing(string $sort): array
    {
        $rules = [];
        foreach ($this->rulers() as $ruler) {
            foreach ($this->keywords($ruler) as $word) {
                if (str_starts_with($word, "{$sort} ")) {
                    $rules[] = [$ruler, substr($word, strlen($sort) + 1)];
                }
            }
        }

        return $rules;
    }

    /** Whether something else says that a permanent enters tapped; a rule is not there yet for the one that has it. */
    private function entersTappedByRule(GameObject $object): bool
    {
        foreach ($this->standing('enter tapped') as [$ruler, $which]) {
            if ($ruler !== $object && $this->selects($object, Selector::group($which), $ruler->controller, $ruler)) {
                return true;
            }
        }

        return false;
    }

    /** `Untap all permanents you control during each other player's untap step.` */
    private function untapAlong(): void
    {
        $untap = [];
        foreach ($this->standing('untaps along') as [$ruler, $which]) {
            if ($ruler->controller !== $this->active) {
                $untap += array_column(array_map(fn (GameObject $o) => [$o->id, $o], $this->selected(Selector::group($which), $ruler->controller, $ruler)), 1, 0);
            }
        }
        // All at once, and once each.
        foreach ($untap as $object) {
            $this->setTappedByEffect($object, false);
        }
    }

    /** How many cards a player may have in hand as their turn ends, or null when there is no maximum. */
    private function maximumHandSize(int $seat): ?int
    {
        foreach ($this->rulers() as $ruler) {
            if ($ruler->controller === $seat && $this->hasKeyword($ruler, 'no maximum hand size') || $this->hasKeyword($ruler, 'players have no maximum hand size')) {
                return null;
            }
        }
        $size = GamePlayer::HAND_SIZE;
        foreach ($this->standing('hand size') as [$ruler, $rule]) {
            [$whose, $how, $n] = explode(' ', $rule, 3);
            if ($whose === 'you' && $ruler->controller !== $seat || $whose === 'opp' && $ruler->controller === $seat) {
                continue;
            }
            $n = ctype_digit($n) ? (int) $n : $this->quantity($n, $ruler, $ruler->controller);
            $size = match ($how) {
                'more' => $size + $n,
                'less' => $size - $n,
                default => $n,
            };
        }

        return max(0, $size);
    }
}
