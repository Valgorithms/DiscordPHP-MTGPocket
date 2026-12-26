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

    /** Whether a standing rule about some permanents is about this one, `$entering` when it is only just there and its own rule is not yet. */
    private function isAmong(string $sort, GameObject $object, bool $entering = false): bool
    {
        foreach ($this->standing($sort) as [$ruler, $which]) {
            if (! ($entering && $ruler === $object) && $this->selects($object, Selector::group($this->countedOut($which, $ruler, $ruler->controller)), $ruler->controller, $ruler)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a standing rule about players, `any`, `opp` or `you`, is about this one. */
    private function isRuled(string $sort, int $seat): bool
    {
        return array_filter($this->standing($sort), fn (array $rule) => $rule[1] === 'any' || $rule[1] === ($rule[0]->controller === $seat ? 'you' : 'opp')) !== [];
    }

    /** Whether what one player controls can't have another sacrifice permanents (`sacrifice`) or discard cards (`discard`). */
    private function isSpared(string $deed, int $seat, int $by): bool
    {
        return $seat !== $by && $this->isRuled("spared {$deed}", $seat);
    }

    /** Whether a permanent can be sacrificed at all, whatever for. */
    private function canBeSacrificed(GameObject $object): bool
    {
        return ! $this->hasKeyword($object, "can't be sacrificed") && ! $this->isAmong('unsacrificed', $object);
    }

    /** Whether the ward of a permanent doesn't trigger, or it has lost it. */
    private function wardSleeps(GameObject $object): bool
    {
        return $this->isAmong('ward sleeps', $object) || $this->hasKeyword($object, self::NO_WARD);
    }

    /** Whether a creature may be tapped for its abilities although it has just come: haste, or as though it had it. */
    private function actsAtOnce(GameObject $object): bool
    {
        return $this->hasKeyword($object, 'haste') || $this->isAmong('hasty', $object);
    }

    /** Whether a player's spells and abilities pass by the hexproof of a permanent, or of the players that player plays against. */
    private function passesHexproof(int $seat, ?GameObject $object = null): bool
    {
        foreach ($this->standing('unguarded') as [$ruler, $rule]) {
            [$by, $which] = explode(' ', $rule, 2);
            if (($by === 'any' || $ruler->controller === $seat) && ($which === 'players' ? $object === null : $object !== null && $this->selects($object, Selector::group($which), $ruler->controller, $ruler))) {
                return true;
            }
        }

        return false;
    }

    /** `You don't lose the game for having 0 or less life.` */
    private function livesOn(int $seat): bool
    {
        return $this->isRuled('lives on', $seat);
    }

    /** `Each opponent can't draw more than one card each turn.`, `Players can't draw cards.` */
    private function drawsNoMore(int $seat): bool
    {
        return $this->isRuled('draws none', $seat) || $this->players[$seat]->drawnTurn === $this->turn && $this->players[$seat]->drawn > 0 && $this->isRuled('draws one', $seat);
    }

    /**
     * `No more than one creature can attack each combat.`
     *
     * @param string $who `attackers` or `blockers`.
     */
    public function mostInCombat(string $who): int
    {
        $most = PHP_INT_MAX;
        foreach ($this->standing("most {$who}") as [$ruler, $rule]) {
            [$whom, $n] = explode(' ', $rule);
            $most = $whom === 'any' || $ruler->controller === $this->defender() ? min($most, (int) $n) : $most;
        }

        return $most;
    }

    /** How many lands a player may play this turn. */
    private function landsEachTurn(int $seat): int
    {
        $lands = 1 + count(array_filter($this->rulers($seat), fn (GameObject $o) => $this->hasKeyword($o, 'additional land')));
        foreach ($this->standing('more lands') as [$ruler, $rule]) {
            [$whose, $n] = explode(' ', $rule);
            $lands += $whose === 'any' || $ruler->controller === $seat ? (int) $n : 0;
        }

        return $lands;
    }

    /** `Enchanted land can't be enchanted by other Auras.`, `CARDNAME can't be equipped.` */
    private function mayNotWear(GameObject $host, GameObject $attached): bool
    {
        if ($attached->definition()->isAura()) {
            return $this->hasKeyword($host, "can't be enchanted")
                || $this->hasKeyword($host, "can't be enchanted by other Auras") && ! str_contains($attached->definition()->text, "can't be enchanted by other Auras");
        }

        if (! $attached->definition()->isEquipment()) {
            return false;
        }
        // `CARDNAME can be attached only to a legendary creature.`
        foreach (preg_grep('/^attached only to \{/', $attached->definition()->keywords) as $only) {
            if (! $this->isOfType($host, substr($only, strlen('attached only to ')), $attached)) {
                return true;
            }
        }

        return $this->hasKeyword($host, "can't be equipped");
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

    /**
     * Whether a spell or ability can't cost this: `Players can't pay life or sacrifice creatures to cast spells or activate abilities.`
     *
     * @param string          $what      `life` or `sacrifice`.
     * @param GameObject|null $object    What would be sacrificed.
     * @param bool            $makesMana Whether it is for a mana ability.
     *
     * @return bool
     */
    private function isUnpaid(string $what, ?GameObject $object = null, bool $makesMana = false): bool
    {
        if ($what === 'sacrifice' && $object !== null && ! $this->canBeSacrificed($object)) {
            return true;
        }
        // What is paid while something resolves is neither cast nor activated.
        if ($this->applying || $this->pendingChoice !== null) {
            return false;
        }
        foreach ($this->standing("unpaid {$what}") as [$ruler, $rule]) {
            [$when, $which] = explode(' ', $rule, 2);
            if (! ($makesMana && $when === 'nomana') && ($object === null || $this->selects($object, Selector::group($which), $ruler->controller, $ruler))) {
                return true;
            }
        }

        return false;
    }
}
