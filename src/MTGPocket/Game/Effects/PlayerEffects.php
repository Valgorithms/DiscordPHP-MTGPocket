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

namespace MTGPocket\Game\Effects;

use MTGPocket\Game\GameObject;

/**
 * What happens to a player: life, energy, mana, turns and land drops.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait PlayerEffects
{
    /** `gain_life` */
    private function effectGainLife(EffectContext $fx): void
    {
        if ($fx->effect['perOpponent'] ?? false) {
            $fx->amount *= count($fx->opponents);
        }
        if (isset($fx->effect['each'])) {
            foreach (array_filter($this->turnOrderSeats(), fn (int $seat) => $fx->effect['each'] === 'player' || in_array($seat, $fx->opponents, true)) as $seat) {
                $this->gainLife($seat, $fx->amount);
            }

            return;
        }
        if (isset($fx->effect['toController'])) {
            $this->gainLife(str_starts_with((string) $fx->target, 'o:') ? ($this->objects[(int) explode(':', (string) $fx->target)[1]] ?? null)?->controller ?? $fx->controller : $fx->controller, $fx->amount);

            return;
        }
        $this->gainLife((isset($fx->effect['target']) || isset($fx->effect['player'])) && str_starts_with((string) $fx->target, 'p:') ? (int) substr((string) $fx->target, 2) : $fx->controller, $fx->amount);
    }

    /**
     * Who loses life or the game, or gets poison counters.
     *
     * @param array       $effect
     * @param string|null $target
     * @param int         $controller
     *
     * @return int[]
     */
    private function whoLoses(array $effect, ?string $target, int $controller): array
    {
        return match (true) {
            ($effect['each'] ?? null) === 'player' => array_keys($this->players),
            isset($effect['each']) => array_filter(array_keys($this->players), fn (int $seat) => $seat !== $controller),
            isset($effect['you']) => [$controller],
            // "Its controller loses 2 life": whoever controlled the target; for a countered spell, see the counter effect.
            isset($effect['toController']) => [str_starts_with((string) $target, 'p:') ? (int) substr((string) $target, 2) : $this->objects[(int) explode(':', (string) $target)[1]]->controller],
            default => [(int) substr((string) $target, 2)],
        };
    }

    /** `life_becomes`: gained or lost, as much as it takes (rule 119.5). */
    private function effectLifeBecomes(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $this->lifeBecomes($seat, $fx->amount);
        }
    }

    /** `swap_life`: the controller's, or that of the target before (`with`), and that of a target (rule 701.12c); or a player's with a `stat` of the permanent itself. */
    private function effectSwapLife(EffectContext $fx): void
    {
        $other = $fx->target === null ? $fx->controller : (int) substr($fx->target, 2);
        if (isset($fx->effect['stat'])) {
            if ($fx->self === null) {
                return;
            }
            [$life, $stat] = [$this->players[$other]->life, $fx->effect['stat'] === 'power' ? $this->power($fx->self) : $this->toughness($fx->self)];
            if ($life === $stat || $this->cantTurnInto($other, $stat)) {
                return;
            }
            $this->lifeBecomes($other, $stat);
            $fx->self->untilEndOfTurn[] = [
                'power' => 0, 'toughness' => 0, 'keywords' => [], 'base' => $fx->effect['stat'] === 'power' ? [$life, null] : [null, $life],
                'lasts' => ['until' => 'always', 'seat' => $fx->controller, 'by' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation ?? $fx->source->incarnation],
                'ts' => $this->timestampClock()->next(),
            ];

            return;
        }
        $one = array_key_exists('with', $fx->effect) ? $fx->effect['with'] : "p:{$fx->controller}";
        if (($fx->effect['each'] ?? null) === 'opponent') {
            $other = 1 - $fx->controller;
        } elseif ($one === null || $fx->target === null) {
            return;
        }
        $one = (int) substr($one, 2);
        [$mine, $theirs] = [$this->players[$one]->life, $this->players[$other]->life];
        if ($this->cantTurnInto($one, $theirs) || $this->cantTurnInto($other, $mine)) {
            return;
        }
        $this->lifeBecomes($one, $theirs);
        $this->lifeBecomes($other, $mine);
    }

    /** Someone who can't gain life can't exchange it for more, nor for anything if it can't change. */
    private function cantTurnInto(int $seat, int $life): bool
    {
        return $life > $this->players[$seat]->life ? $this->cantGainLife($seat) : $life < $this->players[$seat]->life && $this->lifeIsFixed($seat);
    }

    private function lifeBecomes(int $seat, int $life): void
    {
        $change = $life - $this->players[$seat]->life;
        if ($change < 0) {
            $this->losesLife($seat, -$change);
        } else {
            $this->gainLife($seat, $change);
        }
    }

    /** `poison` */
    private function effectPoison(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $this->players[$seat]->poison += $got = $this->playerCountersBecome($fx->amount, 'poison', $fx->controller, $seat);
            $this->log("{$this->players[$seat]->name} gets ".($got === 1 ? 'a poison counter' : "{$got} poison counters").'.');
        }
    }

    /** `lose_game` */
    private function effectLoseGame(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            if (! $this->players[$seat]->lost && ! $this->cantLose($seat)) {
                $this->lose($this->players[$seat], "is beaten by {$fx->source->name()}");
            }
        }
    }

    /** `lose_life` */
    private function effectLoseLife(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $this->losesLife($seat, $fx->amount);
        }
    }

    /** `ring` */
    private function effectRing(EffectContext $fx): void
    {
        $this->temptWithRing($fx->controller);
    }

    /** `add_mana` */
    private function effectAddMana(EffectContext $fx): void
    {
        $this->addsMana(array_fill(0, max(0, $fx->amount), (string) $fx->effect['color']), $fx);
        if ($fx->effect['bends'] ?? false) {
            $this->bends('fire', $fx->controller);
        }
    }

    /**
     * `mana`: of one or more of `colors`, which its controller chooses: all of `one` color, a color for each
     * (`any`, or `other` ones), or one of `each`.
     */
    private function effectMana(EffectContext $fx): void
    {
        if (isset($fx->effect['costOf'])) {
            $of = $this->objects[$fx->source->attachedTo ?? -1] ?? null;
            preg_match_all('/\{([^}]+)\}/', (string) ($of?->printed()->card['manaCost'] ?? ''), $m);
            foreach (array_diff($m[1], ['X', 'Y', 'Z']) as $symbol) {
                // Of a hybrid symbol its player chooses a half.
                $colors = preg_grep('/^[WUBRGC]$/', explode('/', $symbol)) ?: ['C'];
                $this->nextSteps[] = [['type' => 'mana', 'amount' => ctype_digit($symbol) ? (int) $symbol : 1, 'colors' => array_values($colors), 'how' => 'one'], null];
            }

            return;
        }
        $colors = isset($fx->effect['among']) ? $this->colorsAmong($fx->effect['among'], $fx->source, $fx->controller) : $fx->effect['colors'];
        $how = $fx->effect['how'];
        if ($colors === [] || $fx->amount <= 0) {
            return;
        }
        if ($how === 'each') {
            $this->addsMana(isset($fx->effect['fixed']) ? array_merge(...$fx->effect['fixed']) : $colors, $fx);

            return;
        }
        $said = $fx->effect['said'] ?? null;
        if ($said === null && count($colors) > 1) {
            $this->askForWord($fx->controller, $fx->source, 'mana', $colors, ['amount' => $fx->amount] + $fx->effect);

            return;
        }
        $left = $how === 'one' ? 0 : $fx->amount - 1;
        $batch = $how === 'one' ? $fx->amount : (int) ($fx->effect['eachColor'] ?? 1);
        $made = $this->addsMana(array_fill(0, $batch, $said ?? $colors[0]), $fx, $left <= 0);
        if ($left > 0) {
            $then = ($made === [] ? [] : ['tapped' => ['made' => $made] + $fx->effect['tapped']]) + ['amount' => $left, 'colors' => $how === 'other' ? array_values(array_diff($colors, [$said])) : $colors] + array_diff_key($fx->effect, ['said' => true, 'among' => true]);
            $this->nextSteps[] = [$then, null];
        }
    }

    /**
     * Adds mana to the pool of the controller of what adds it, limited as the card says.
     *
     * @param string[]      $mana
     * @param EffectContext $fx
     * @param bool          $all  Whether that is the last of it.
     *
     * @return string[] What was tapped for so far, when others say something of that; see ManaSources::tappedByHand().
     */
    private function addsMana(array $mana, EffectContext $fx, bool $all = true): array
    {
        $player = $this->players[$fx->controller];
        $made = [];
        if (($taps = $fx->effect['tapped'] ?? null) !== null && $mana !== []) {
            // `it produces {B} instead of any other type and amount`; one of any color stays what was chosen.
            $mana = count($taps['makes'] ?? []) === 1 ? array_fill(0, count($mana), $taps['makes'][0]) : $mana;
            $mana = $taps['one'] ? array_slice($mana, 0, $taps['made'] === [] ? 1 : 0) : $mana;
            $made = [...$taps['made'], ...$mana];
            $mana = array_merge(...array_fill(0, $taps['times'], $mana));
            foreach ($all ? $taps['adds'] : [] as ['if' => $if, 'adds' => $more]) {
                if ($if === null || in_array($if, $made, true)) {
                    $this->nextSteps[] = [['type' => 'mana', 'amount' => 1, 'colors' => $more === 'same' ? array_values(array_unique($made)) : $more, 'how' => 'one'], null];
                }
            }
        }
        ['only' => $only, 'riders' => $riders, 'stays' => $stays] = $fx->effect + ['only' => null, 'riders' => [], 'stays' => false];
        foreach (array_count_values($mana) as $type => $amount) {
            $only === null && $riders === [] && ! $stays && ! self::isSnow($fx->source) ? $player->manaPool->add((string) $type, $amount)
                : $player->manaPool->addLimited((string) $type, $amount, $fx->source->id, $only, $riders, $stays);
        }
        $this->log("{$player->name} adds ".implode('', array_map(fn (string $type) => "{{$type}}", $mana)).'.');

        return $made;
    }

    /** `double_mana`: `Double the amount of each type of unspent mana you have.` */
    private function effectDoubleMana(EffectContext $fx): void
    {
        $pool = $this->players[$fx->controller]->manaPool;
        foreach ($pool->amounts() as $type => $amount) {
            // What is added is like any other mana, whatever the mana that was there can be spent on.
            $pool->add($type, $amount);
        }
        $this->log("{$this->players[$fx->controller]->name} now has {$pool->total()} unspent mana.");
    }

    /** `drain_pool`: `Each player loses all unspent mana.` */
    private function effectDrainPool(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $this->players[$seat]->manaPool->empty();
        }
    }

    /** `slow`: the speed of a player who is faster than everyone else goes down by one, never below 1. */
    private function effectShedCounters(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $player = $this->players[$seat];
            [$player->poison, $player->energy] = [0, 0];
            $this->log("{$player->name} loses all counters.");
            // For as long as what says so remains on the battlefield, whoever controls it.
            if ($fx->source->zone === GameObject::BATTLEFIELD && $fx->source->incarnation === ($fx->sourceIncarnation ?? $fx->source->incarnation)) {
                $this->putInCommand($seat, $fx->source->definition()->name, 'Emblem', "You can't get counters.", ['lasts' => 'stays', 'since' => $this->turn, 'with' => [$fx->source->id, $fx->source->incarnation]]);
            }
        }
    }

    /** `slow` */
    private function effectSlow(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $player = $this->players[$seat];
            if ($player->speed > max(1, $this->players[$this->opponent($seat)]->speed)) {
                $player->speed--;
                $this->log("{$player->name}'s speed is {$player->speed}.");
            }
        }
    }

    /** `exchange_zones`: the cards of a hand and those of a graveyard or library trade places, all at once. */
    private function effectExchangeZones(EffectContext $fx): void
    {
        $with = $fx->effect['with'];
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $player = $this->players[$seat];
            [$hand, $others] = [$player->hand, $player->{$with}];
            foreach ($hand as $id) {
                $this->moveTo($this->objects[$id], $with);
            }
            foreach ($others as $id) {
                $this->moveTo($this->objects[$id], GameObject::HAND);
            }
            $this->log("{$player->name} exchanges their hand and {$with}.");
        }
    }

    /** `end_turn` */
    private function effectEndTurn(EffectContext $fx): void
    {
        $this->endingTurn = true;
    }

    /** `counted`: that this ability resolved, or was done, for the count `times`. */
    private function effectCounted(EffectContext $fx): void
    {
        $this->happens("{$fx->effect['deed']} ".($fx->sourceIncarnation ?? $fx->source->incarnation), $fx->controller, $fx->source);
    }

    /** `energy` */
    private function effectEnergy(EffectContext $fx): void
    {
        $this->players[$fx->controller]->energy += $this->playerCountersBecome($fx->amount, 'energy', $fx->controller, $fx->controller);
        $this->log("{$this->players[$fx->controller]->name} gets {$fx->amount} energy.");
        if ($fx->amount > 0) {
            $this->announce('you_get_energy', $this->watchers($fx->controller));
            $this->tell('did:energized', $fx->controller, null, ['amount' => $fx->amount]);
        }
    }

    /** `extra_land` */
    private function effectExtraLand(EffectContext $fx): void
    {
        // One more land drop this turn: as if one fewer land had been played (reset each turn).
        $this->players[$fx->controller]->landsPlayed -= isset($fx->effect['amount']) ? $fx->amount : 1;
    }

    /** `ignore_search_ban` (Leonin Arbiter): allows the activating player to ignore this permanent's search ban this turn. */
    private function effectIgnoreSearchBan(EffectContext $fx): void
    {
        $this->happened[] = ['ignored_search_ban', $fx->controller, $fx->self->id, ''];
        $this->log("{$this->players[$fx->controller]->name} ignores {$fx->self->name()}'s search restriction until end of turn.");
    }
}
