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
use MTGPocket\Game\Selector;
use MTGPocket\Game\Tokens;

/**
 * Counters on permanents and players, and levels.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait CounterEffects
{
    /** `adapt` */
    private function effectAdapt(EffectContext $fx): void
    {
        if ($fx->affected !== null && $fx->affected->counter('+1/+1') === 0) {
            $fx->affected->addCounters('+1/+1', $fx->amount);
        }
    }

    /** `monstrosity` */
    private function effectMonstrosity(EffectContext $fx): void
    {
        if ($fx->affected !== null && ! $fx->affected->monstrous) {
            $fx->affected->addCounters('+1/+1', $fx->amount);
            $fx->affected->monstrous = true;
            $this->log("{$fx->affected->name()} becomes monstrous.");
            $this->trigger($fx->affected, 'monstrous', $fx->affected->controller);
        }
    }

    /** `fading` */
    private function effectFading(EffectContext $fx): void
    {
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            if ($fx->affected->counter('fade') > 0) {
                $fx->affected->addCounters('fade', -1);
                $this->log("A fade counter is removed from {$fx->affected->name()}.");
            } elseif ($fx->affected->controller === $fx->controller) {
                // The trigger's controller cannot sacrifice a permanent now controlled by someone else.
                $this->log("{$this->players[$fx->controller]->name} sacrifices {$fx->affected->name()} (fading).");
                $this->sacrifice($fx->affected);
            }
        }
    }

    /** `vanishing` */
    private function effectVanishing(EffectContext $fx): void
    {
        if ($fx->affected !== null && $fx->affected->counter('time') > 0) {
            $fx->affected->addCounters('time', -1);
            if ($fx->affected->counter('time') === 0) {
                $this->log("The last time counter leaves {$fx->affected->name()}.");
                $this->moveTo($fx->affected, GameObject::GRAVEYARD);
            }
        }
    }

    /** `training` */
    private function effectTraining(EffectContext $fx): void
    {
        // Training: another attacking creature has greater power.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD && array_filter(array_keys($this->attackers), fn (int $id) => $id !== $fx->affected->id && $this->power($this->objects[$id]) > $this->power($fx->affected)) !== []) {
            $fx->affected->addCounters('+1/+1', 1);
            $this->log("Training: {$fx->affected->name()} gets a +1/+1 counter.");
        }
    }

    /** `renown` */
    private function effectRenown(EffectContext $fx): void
    {
        if ($fx->affected !== null && ! $fx->affected->renowned) {
            $fx->affected->addCounters('+1/+1', $fx->amount);
            $fx->affected->renowned = true;
            $this->log("{$fx->affected->name()} becomes renowned.");
        }
    }

    /** `graft` */
    private function effectGraft(EffectContext $fx): void
    {
        $to = $this->objects[(int) ($fx->effect['to'] ?? -1)] ?? null;
        if ($fx->affected !== null && $to !== null && $to->zone === GameObject::BATTLEFIELD && $fx->affected->counter('+1/+1') > 0) {
            $fx->affected->addCounters('+1/+1', -1);
            $to->addCounters('+1/+1', 1);
            $this->log("{$fx->affected->name()} moves a +1/+1 counter onto {$to->name()}.");
        }
    }

    /** `counters` */
    private function effectCounters(EffectContext $fx): void
    {
        // `Put a -1/-1 counter on each attacking creature.`
        if (isset($fx->effect['all'])) {
            foreach ($this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) as $object) {
                $object->addCounters($fx->effect['kind'] ?? '+1/+1', $fx->amount);
            }

            return;
        }
        if (($fx->effect['each'] ?? null) === 'yours') {
            foreach ($this->permanents($fx->controller) as $object) {
                if ((isset($fx->effect['subtype']) ? ($this->isOfType($object, $fx->effect['subtype'], $fx->source) || Selector::described($fx->effect['subtype']) === null && in_array('changeling', $object->definition()->keywords, true)) : $this->isCreature($object))
                    && (! ($fx->effect['other'] ?? false) || $object->id !== $fx->source->id)
                    && (! isset($fx->effect['withKeyword']) || $this->hasKeyword($object, $fx->effect['withKeyword']))
                    && (! isset($fx->effect['withCounter']) || $object->counter('+1/+1') > 0)) {
                    $object->addCounters('+1/+1', $fx->amount);
                }
            }

            return;
        }
        if (($fx->effect['each'] ?? null) === 'attacking') {
            foreach ($this->permanents() as $object) {
                if (isset($this->attackers[$object->id]) && (! ($fx->effect['other'] ?? false) || $object->id !== $fx->source->id)) {
                    $object->addCounters('+1/+1', $fx->amount);
                }
            }

            return;
        }
        // `Put a -1/-1 counter on each creature (your opponents control).`
        if (in_array($fx->effect['each'] ?? null, ['all', 'opponents'], true)) {
            foreach ($this->permanents() as $object) {
                if ($this->isCreature($object) && ($fx->effect['each'] === 'all' || $object->controller !== $fx->controller) && (! ($fx->effect['other'] ?? false) || $object->id !== $fx->source->id)) {
                    $object->addCounters($fx->effect['kind'] ?? '+1/+1', $fx->amount);
                }
            }

            return;
        }
        // Each lore counter put on a Saga starts its chapter (rule 714.2b).
        if ($fx->affected !== null && ($fx->effect['kind'] ?? '') === 'lore' && $this->keywordAmount($fx->affected, 'saga') > 0) {
            for ($i = 0; $i < $fx->amount; $i++) {
                $this->addLore($fx->affected);
            }

            return;
        }
        $fx->affected?->addCounters($fx->effect['kind'] ?? '+1/+1', $fx->amount);
    }

    /** `remove_counters`: of a kind, or of any: what hurts from its controller's own, what helps from others'. */
    private function effectRemoveCounters(EffectContext $fx): void
    {
        $from = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : array_filter([$fx->affected]);
        foreach ($from as $object) {
            for ($left = $fx->amount; $left > 0; $left--) {
                $kind = $fx->effect['kind'] ?? '+1/+1';
                if ($kind === 'any') {
                    $kinds = array_keys(array_filter($object->counters));
                    $harmful = array_intersect($kinds, ['-1/-1', 'stun', 'finality', 'age', 'doom']);
                    $kinds = $object->controller === $fx->controller ? [...$harmful, ...array_diff($kinds, $harmful)] : [...array_diff($kinds, $harmful), ...$harmful];
                    $kind = $kinds[0] ?? null;
                }
                if ($kind === null || $object->counter($kind) === 0) {
                    break;
                }
                $object->addCounters($kind, -1);
            }
        }
    }

    /** `double_counters` */
    private function effectDoubleCounters(EffectContext $fx): void
    {
        // Rule 701.10e: put as many +1/+1 counters on it as it already has.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD && $fx->affected->counter('+1/+1') > 0) {
            $fx->affected->addCounters('+1/+1', $fx->affected->counter('+1/+1'));
            $this->log("{$fx->affected->name()} now has {$fx->affected->counter('+1/+1')} +1/+1 counters.");
        }
    }

    /** `endure` */
    private function effectEndure(EffectContext $fx): void
    {
        // Endure N: counters while it's here, else an N/N Spirit; a target that became illegal does nothing.
        if (isset($fx->effect['target']) || ($fx->effect['sameTarget'] ?? false)) {
            $fx->affected?->addCounters('+1/+1', $fx->amount);
        } elseif ($fx->source->zone === GameObject::BATTLEFIELD) {
            $fx->source->addCounters('+1/+1', $fx->amount);
        } else {
            $this->createToken(Tokens::creature(['Spirit'], ['W'], (string) $fx->amount, (string) $fx->amount), $fx->controller);
        }
    }

    /** `proliferate` */
    private function effectProliferate(EffectContext $fx): void
    {
        // Proliferate (rule 701.27): your permanents' counters grow (not -1/-1, stun or age); your opponents' -1/-1 and stun counters,
        // and each player's poison (opponents) or energy (you).
        foreach ($this->permanents() as $object) {
            $yours = $object->controller === $fx->controller;
            foreach (array_keys($object->counters) as $kind) {
                if ($yours !== in_array($kind, ['-1/-1', 'stun', 'age'], true)) {
                    $object->addCounters($kind, 1);
                }
            }
        }
        foreach ($fx->opponents as $seat) {
            $this->players[$seat]->poison += $this->players[$seat]->poison > 0 ? 1 : 0;
        }
        $this->players[$fx->controller]->energy += $this->players[$fx->controller]->energy > 0 ? 1 : 0;
        $this->log("{$this->players[$fx->controller]->name} proliferates.");
    }

    /** `scavenge` */
    private function effectScavenge(EffectContext $fx): void
    {
        // The game picks your strongest creature for the counters.
        $creatures = array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->isCreature($o));
        usort($creatures, fn (GameObject $a, GameObject $b) => $this->power($b) <=> $this->power($a));
        if ($creatures !== [] && $fx->amount > 0) {
            $creatures[0]->addCounters('+1/+1', $fx->amount);
            $this->log("{$creatures[0]->name()} gets {$fx->amount} +1/+1 counter".($fx->amount === 1 ? '' : 's').' (scavenge).');
        }
    }

    /** `backup` */
    private function effectBackup(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $fx->affected->addCounters('+1/+1', $fx->amount);
            if ($fx->affected->id !== $fx->source->id) {
                $keywords = array_values(array_diff($fx->source->definition()->keywords, ['backup']));
                $fx->affected->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => $keywords];
            }
        }
    }

    /** `empower` */
    private function effectEmpower(EffectContext $fx): void
    {
        $this->empowerJace($fx->controller, $fx->amount);
    }

    /** `earthbend` */
    private function effectEarthbend(EffectContext $fx): void
    {
        // Earthbend (TLA): awaken, and `When it dies or is exiled, return it to the battlefield tapped.`
        if (($land = $this->awaken($fx->controller, $fx->amount)) !== null) {
            $land->earthbent = true;
        }
    }

    /** `bolster` */
    private function effectBolster(EffectContext $fx): void
    {
        $creatures = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->isCreature($o)));
        if ($creatures !== []) {
            usort($creatures, fn (GameObject $a, GameObject $b) => $this->toughness($a) <=> $this->toughness($b));
            $creatures[0]->addCounters('+1/+1', $fx->amount);
            $this->log("{$this->players[$fx->controller]->name} bolsters {$fx->amount}: {$creatures[0]->name()}.");
        }
    }

    /** `level` */
    private function effectLevel(EffectContext $fx): void
    {
        $fx->self?->addCounters('level', 1);
    }

    /** `charge` */
    private function effectCharge(EffectContext $fx): void
    {
        if ($fx->self !== null && $fx->amount > 0) {
            $fx->self->addCounters('charge', $fx->amount);
            $this->log("{$fx->self->name()} gets {$fx->amount} charge counters.");
        }
    }

    /** `class_level` */
    private function effectClassLevel(EffectContext $fx): void
    {
        if ($fx->self !== null) {
            $fx->self->counters['class'] = $fx->amount;
            $this->log("{$fx->self->name()} becomes level {$fx->amount}.");
            $this->trigger($fx->self, "class_level_{$fx->amount}", $fx->self->controller);
        }
    }
}
