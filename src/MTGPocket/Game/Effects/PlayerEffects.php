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

    /** `extort` */
    private function effectExtort(EffectContext $fx): void
    {
        if (($payment = $this->payFor($fx->controller, '{W/B}')) === null) {
            return;
        }
        if ($this->pay($fx->controller, $payment, ['kind' => 'resolution'])) {
            $this->pendingChoice['nestedSteps'] = [[['type' => 'paid_extort'], null]];

            return;
        }
        $this->effectPaidExtort($fx);
    }

    /** `paid_extort` */
    private function effectPaidExtort(EffectContext $fx): void
    {
        foreach ($fx->opponents as $seat) {
            $this->players[$seat]->life--;
            $this->lostLife($seat, 1);
        }
        $this->gainLife($fx->controller, count($fx->opponents));
        $this->log("{$this->players[$fx->controller]->name} extorts.");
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

    /** `poison` */
    private function effectPoison(EffectContext $fx): void
    {
        foreach ($this->whoLoses($fx->effect, $fx->target, $fx->controller) as $seat) {
            $this->players[$seat]->poison += $got = $this->playerCountersBecome($fx->amount, 'poison', $fx->controller);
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
            $this->players[$seat]->life -= $fx->amount;
            $this->lostLife($seat, $fx->amount);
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
    }

    /**
     * `mana`: of one or more of `colors`, which its controller chooses: all of `one` color, a color for each
     * (`any`, or `other` ones), or one of `each`.
     */
    private function effectMana(EffectContext $fx): void
    {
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
        $this->addsMana(array_fill(0, $how === 'one' ? $fx->amount : 1, $said ?? $colors[0]), $fx);
        $left = $how === 'one' ? 0 : $fx->amount - 1;
        if ($left > 0) {
            $then = ['amount' => $left, 'colors' => $how === 'other' ? array_values(array_diff($colors, [$said])) : $colors] + array_diff_key($fx->effect, ['said' => true, 'among' => true]);
            $this->nextSteps[] = [$then, null];
        }
    }

    /**
     * Adds mana to the pool of the controller of what adds it, limited as the card says.
     *
     * @param string[]      $mana
     * @param EffectContext $fx
     *
     * @return void
     */
    private function addsMana(array $mana, EffectContext $fx): void
    {
        $player = $this->players[$fx->controller];
        ['only' => $only, 'riders' => $riders, 'stays' => $stays] = $fx->effect + ['only' => null, 'riders' => [], 'stays' => false];
        foreach (array_count_values($mana) as $type => $amount) {
            $only === null && $riders === [] && ! $stays ? $player->manaPool->add((string) $type, $amount)
                : $player->manaPool->addLimited((string) $type, $amount, $fx->source->id, $only, $riders, $stays);
        }
        $this->log("{$player->name} adds ".implode('', array_map(fn (string $type) => "{{$type}}", $mana)).'.');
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
        $this->players[$fx->controller]->energy += $this->playerCountersBecome($fx->amount, 'energy', $fx->controller);
        $this->log("{$this->players[$fx->controller]->name} gets {$fx->amount} energy.");
        if ($fx->amount > 0) {
            $this->announce('you_get_energy', $this->watchers($fx->controller));
        }
    }

    /** `extra_land` */
    private function effectExtraLand(EffectContext $fx): void
    {
        // One more land drop this turn: as if one fewer land had been played (reset each turn).
        $this->players[$fx->controller]->landsPlayed -= $fx->effect['amount'] ?? 1;
    }
}
