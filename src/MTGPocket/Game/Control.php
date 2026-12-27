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

use MTGPocket\Game\Effects\EffectContext;

/**
 * Who controls a permanent while effects say so (rules 613.1b and 611.2).
 *
 * Every such effect is an entry in {@see GameObject::$controls}, the oldest
 * first. The newest that still lasts decides; without any, control goes back
 * to {@see GameObject::$borrowedFrom}, who had it before all of them.
 *
 * @since 0.8.0
 */
trait Control
{
    /**
     * A player gains control of a permanent.
     *
     * @param GameObject      $object
     * @param int             $seat
     * @param string          $until       `turn`, `next turn` (the end of that player's), `always`, as long as it is something itself (`while {selector}`), or as long as `by` is under that player's control (`controls`), on the battlefield (`stays`) or tapped (`tapped`).
     * @param GameObject|null $by          What it comes from, for the last three.
     * @param int|null        $incarnation Of `by`, as the ability was put on the stack.
     *
     * @return void
     */
    private function giveControl(GameObject $object, int $seat, string $until, ?GameObject $by = null, ?int $incarnation = null): void
    {
        $effect = ['seat' => $seat, 'until' => $until, 'by' => $by?->id ?? 0, 'incarnation' => $incarnation ?? $by?->incarnation ?? 0] + ($until === 'next turn' ? ['since' => $this->turn] : []);
        // It never begins when what it waits for is over already (rule 611.2b).
        if ($object->zone !== GameObject::BATTLEFIELD || ! $this->controlLasts($object, $effect) || $object->controls === [] && $object->controller === $seat) {
            return;
        }
        $object->borrowedFrom ??= $object->controller;
        $object->controls[] = $effect;
        $this->controlledBy($object, $seat, match ($until) {
            'turn' => ' until end of turn',
            'next turn' => ' until the end of their next turn',
            default => '',
        });
    }

    /** `scramble`: a player at random gains control of each nonland permanent, and all of them untap. */
    private function effectScramble(EffectContext $fx): void
    {
        $all = array_values($this->selected(Selector::group('permanent&not:land'), $fx->controller, $fx->source));
        $seats = array_keys($this->players);
        $given = array_map(fn (): int => $seats[$this->random()->getInt(0, count($seats) - 1)], $all);
        foreach ($all as $i => $object) {
            $this->giveControl($object, $given[$i], 'always', $fx->source);
        }
        foreach ($all as $object) {
            $this->setTappedByEffect($object, false);
        }
    }

    /**
     * Whether an effect that gives control of a permanent still lasts.
     *
     * @param GameObject $object
     * @param array      $effect
     *
     * @return bool
     */
    private function controlLasts(GameObject $object, array $effect): bool
    {
        if (in_array($effect['until'], ['turn', 'next turn', 'always'], true)) {
            return true;
        }
        // `for as long as that creature is enchanted`
        if (str_starts_with($effect['until'], 'while ')) {
            return $this->selects($object, Selector::described(substr($effect['until'], 6)), $effect['seat'], $object);
        }
        $by = $this->objects[$effect['by']] ?? null;

        return $by !== null && $by->zone === GameObject::BATTLEFIELD && $by->incarnation === $effect['incarnation'] && match ($effect['until']) {
            'aura' => $by->attachedTo === $object->id,
            'controls' => $by->controller === $effect['seat'],
            'controls tapped' => $by->controller === $effect['seat'] && $by->tapped,
            'tapped' => $by->tapped,
            default => true,
        };
    }

    /**
     * Ends what no longer lasts, and gives every permanent to who controls it now.
     *
     * `You control enchanted creature.`: the Aura's controller has it while the Aura is on it.
     *
     * @return void
     */
    private function updateControl(): void
    {
        foreach ($this->permanents() as $aura) {
            $host = $aura->attachedTo === null ? null : ($this->objects[$aura->attachedTo] ?? null);
            if (($aura->definition()->aura['control'] ?? false) && $host?->zone === GameObject::BATTLEFIELD
                && ! in_array([$aura->id, $aura->incarnation], array_map(fn (array $effect) => [$effect['by'], $effect['incarnation']], $host->controls), true)) {
                $host->borrowedFrom ??= $host->controller;
                $host->controls[] = ['seat' => $aura->controller, 'until' => 'aura', 'by' => $aura->id, 'incarnation' => $aura->incarnation];
            }
        }
        // What one of them controls may be what gives control of another.
        for ($round = 0; $round < 10; $round++) {
            $changed = false;
            foreach ($this->permanents() as $object) {
                if ($object->controls === []) {
                    continue;
                }
                $object->controls = array_values(array_filter($object->controls, fn (array $effect) => $this->controlLasts($object, $effect)));
                $newest = end($object->controls);
                $seat = match (true) {
                    $newest === false => (int) $object->borrowedFrom,
                    $newest['until'] === 'aura' => $this->objects[$newest['by']]->controller,
                    default => $newest['seat'],
                };
                if ($newest === false) {
                    $object->borrowedFrom = null;
                }
                if ($seat !== $object->controller) {
                    $this->controlledBy($object, $seat, '', $newest === false);
                    $changed = true;
                }
            }
            if (! $changed) {
                return;
            }
        }
    }

    /** `… until end of turn` and `… until the end of your next turn`, in the cleanup step. */
    private function endControlThisTurn(): void
    {
        foreach ([...$this->permanents(), ...$this->phasedOut()] as $object) {
            $kept = array_values(array_filter($object->controls, fn (array $effect) => $effect['until'] !== 'turn'
                && ($effect['until'] !== 'next turn' || $effect['seat'] !== $this->active || $effect['since'] === $this->turn)));
            if ($kept === $object->controls) {
                continue;
            }
            $object->controls = $kept;
            if ($kept === []) {
                [$seat, $object->borrowedFrom] = [(int) $object->borrowedFrom, null];
                $this->controlledBy($object, $seat, '', true);
            }
        }
        $this->updateControl();
    }

    /** Hands a permanent over: it leaves combat, and has to wait before it can attack or be tapped (rules 506.4 and 302.6). */
    private function controlledBy(GameObject $object, int $seat, string $howLong = '', bool $back = false): void
    {
        if ($object->controller === $seat) {
            return;
        }
        $this->removeFromCombat($object);
        $object->controller = $seat;
        $object->sick = true;
        if (! $back) {
            $this->happens('taken', $seat, $object);
        }
        $this->tell('one:handed', $seat, $object);
        $this->log($back ? "{$object->name()} returns to {$this->players[$seat]->name}'s control." : "{$this->players[$seat]->name} gains control of {$object->name()}{$howLong}.");
    }
}
