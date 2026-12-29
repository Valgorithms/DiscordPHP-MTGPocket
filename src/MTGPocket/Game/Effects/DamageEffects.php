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

/**
 * Dealing, doubling, sharing and preventing damage.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait DamageEffects
{
    /** `damage` */
    private function effectDamage(EffectContext $fx): void
    {
        // `Target creature you control deals damage equal to its power to …`: that creature, with `amount` times its power.
        $host = $fx->source->attachedTo === null ? null : $this->objects[$fx->source->attachedTo] ?? null;
        $dealer = $this->objects[$fx->effect['dealer'] ?? -1] ?? (($fx->effect['dealtBy'] ?? null) === 'worn' && $host !== null ? $host : $fx->source);
        if (is_array($fx->effect['with'] ?? null)) {
            // `They each deal damage equal to their power to target creature.`: all at once.
            $dealers = array_filter(array_map($this->targetObject(...), $fx->effect['with']), fn (?GameObject $one) => $one?->zone === GameObject::BATTLEFIELD && $this->isCreature($one));
            // `Each of those creatures deals damage equal to its power to CARDNAME.`
            $hit = $fx->target ?? (isset($fx->effect['toSource']) && $fx->source->zone === GameObject::BATTLEFIELD ? "o:{$fx->source->id}" : null);
            $this->startDamageBatch($hit === null ? [] : array_map(fn (GameObject $one) => [$one, $hit, $fx->effect['amount'] * max(0, $this->power($one)), false], array_values($dealers)));

            return;
        }
        if (array_key_exists('with', $fx->effect)) {
            $dealer = $this->striker($fx->effect['with'] ?? null, $fx->controller);
            $loyal = ($fx->effect['stat'] ?? null) === 'loyalty';
            if ($dealer?->zone !== GameObject::BATTLEFIELD || ! ($loyal ? $dealer->definition()->isPlaneswalker() : $this->isCreature($dealer))) {
                return;
            }
            $fx->amount = $fx->effect['amount'] * ($loyal ? $dealer->counter('loyalty') : max(0, $this->power($dealer)));
        }
        $each = $fx->effect['each'] ?? null;
        $hits = isset($fx->effect['all']) ? array_map(fn (GameObject $o) => "o:{$o->id}", $this->selected(Selector::group($fx->effect['all']), $fx->controller, $dealer)) : match ($each) {
            'opponent' => array_map(fn (int $seat) => "p:{$seat}", $fx->opponents),
            'player' => array_map(fn (int $seat) => "p:{$seat}", $this->turnOrderSeats()),
            // `… deals 2 damage to enchanted artifact's controller.`, `enchanted creature deals 1 damage to its owner`
            'wearer' => $host === null ? [] : ["p:{$host->controller}"],
            'wearer_owner' => $host === null ? [] : ["p:{$host->owner}"],
            'creature', 'creature_other', 'creature_without_flying', 'creature_with_flying', 'creature_opponents' => array_map(
                fn (GameObject $o) => "o:{$o->id}",
                $this->selected($each === 'creature_other' ? ['and', ['creature', 'other']] : Selector::kind($each), $fx->controller, $dealer),
            ),
            // `… deals 1 damage to the player or planeswalker it's attacking.`
            'attacked' => isset($fx->effect['attacked']) ? [$fx->effect['attacked']] : [],
            // `… deals 2 damage to each creature blocking it.`
            'itself' => [],
            // `… deals 1 damage to that creature.`: the creature it blocked or was blocked by.
            'that' => ($that = $this->objects[(int) ($fx->effect['that'] ?? -1)] ?? null) !== null && $that->zone === GameObject::BATTLEFIELD ? ["o:{$that->id}"] : [],
            // `… deals 3 damage to that creature's controller.`, `Target creature deals damage equal to its power to itself.`
            default => isset($fx->effect['toSource']) ? ($fx->source->zone === GameObject::BATTLEFIELD ? ["o:{$fx->source->id}"] : []) : (isset($fx->effect['you']) ? ["p:{$fx->controller}"] : (isset($fx->effect['toController']) ? ($fx->affected === null ? [] : ["p:{$fx->affected->controller}"]) : (isset($fx->effect['thatObject']) || isset($fx->effect['self']) || isset($fx->effect['enchanted']) ? (isset($fx->effect['with']) ? ["o:{$dealer->id}"] : ($fx->affected === null ? [] : ["o:{$fx->affected->id}"])) : [$fx->target]))),
        };
        if (isset($fx->effect['who'])) {
            $hits = array_filter($hits, fn (string $hit) => $this->conditionMet($fx->effect['who'], $fx->source, (int) substr($hit, 2)));
        }
        $this->makeCertain($fx->effect['certain'] ?? false, $fx);
        $damage = [];
        foreach ($hits as $hit) {
            // `It can't be regenerated.`: its regeneration shields are gone.
            if (($fx->effect['noRegen'] ?? false) && ($hurt = $this->targetObject((string) $hit)) !== null) {
                $hurt->shields = 0;
            }
            $damage[] = $dealer !== $fx->source ? [$dealer, (string) $hit, $fx->amount, false] : [$fx->source, (string) $hit, $fx->amount, false, $fx->source->zone === GameObject::BATTLEFIELD ? $fx->source->controller : $fx->controller, $fx->sourceIncarnation ?? $fx->source->incarnation];
            if (($fx->effect['exileIfDies'] ?? false) && ($hurt = $this->targetObject((string) $hit)) !== null && ($fx->effect['exileIfDies'] === true || $this->isCreature($hurt))) {
                $hurt->exileIfDies = $this->turn;
            }
        }
        // `Each creature you control deals damage equal to its power to target creature.`: all at once.
        if (isset($fx->effect['dealers'])) {
            $dealers = $this->selected(Selector::described($fx->effect['dealers']) ?? '', $fx->controller, $fx->source);
            if ($fx->effect['spares'] ?? false) {
                $dealers = array_filter($dealers, fn (GameObject $one) => $one !== $fx->affected);
            }
            $deals = fn (GameObject $one, string $hit) => [$one, $hit, ($fx->effect['byPower'] ?? false) ? max(0, $this->power($one)) : $fx->amount, false];
            if ($each === 'its host') {
                $dealers = array_filter($dealers, fn (GameObject $one) => ($this->objects[$one->attachedTo] ?? null)?->zone === GameObject::BATTLEFIELD);
            }
            $damage = $each === 'its host' ? array_map(fn (GameObject $one) => $deals($one, "o:{$one->attachedTo}"), array_values($dealers)) : ($each === 'itself' ? array_map(fn (GameObject $one) => $deals($one, "o:{$one->id}"), array_values($dealers))
                : array_merge(...array_map(fn (string $hit) => array_map(fn (GameObject $one) => $deals($one, $hit), array_values($dealers)), array_map('strval', array_column($damage, 1)))));
        }
        $this->startDamageBatch($damage);
    }

    /** `double_damage_turn` */
    private function effectDoubleDamageTurn(EffectContext $fx): void
    {
        $this->damageEffects[] = ['id' => $this->nextDamageEffectId++, 'controller' => $fx->controller, 'expiresTurn' => $this->turn, 'factor' => 2];
    }

    /** `prevent_dealing` */
    private function effectPreventDealing(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $fx->affected->preventDealing = $this->turn;
            $this->log("Damage {$fx->affected->name()} would deal is prevented this turn.");
        }
    }

    /** `fog` */
    private function effectFog(EffectContext $fx): void
    {
        $this->fogTurn = $this->turn;
        $this->log('Combat damage is prevented this turn.');
    }

    /** Whichever creature deals its power as damage: a target, or the one that was chosen just now. */
    private function striker(?string $with, int $controller): ?GameObject
    {
        return match ($with) {
            null => null,
            'picked' => $this->done('chosen', '{any}', $controller)[0] ?? null,
            default => $this->targetObject($with),
        };
    }

    /** `no_prevention` */
    private function effectNoPrevention(EffectContext $fx): void
    {
        $this->unpreventableTurn = $this->turn;
        $this->log("Damage can't be prevented this turn.");
    }

    /** `fight` */
    private function effectFight(EffectContext $fx): void
    {
        // `it fights target creature`: the source itself.
        $fighter = ($fx->effect['selfFight'] ?? false) ? $fx->source : $this->striker($fx->effect['with'] ?? null, $fx->controller);
        $foe = $fx->affected;
        if (isset($fx->effect['pair'])) {
            // `Those creatures fight each other`: the two there are, and none when there are more or fewer.
            $both = array_values(array_filter($this->done('entered', $fx->effect['pair'], $fx->controller), fn (GameObject $one) => $one->zone === GameObject::BATTLEFIELD));
            [$fighter, $foe] = count($both) === 2 ? $both : [null, null];
        }
        if ($fighter !== null && $foe !== null && $fighter->zone === GameObject::BATTLEFIELD && $foe->zone === GameObject::BATTLEFIELD && $this->isCreature($fighter)) {
            // `Each of those creatures deals damage equal to its toughness to the other.`: that is no fight.
            $stat = $fx->effect['stat'] ?? null;
            $much = fn (GameObject $one): int => max(0, $stat === 'toughness' ? $this->toughness($one) : $this->power($one));
            $damage = [[$fighter, "o:{$foe->id}", $much($fighter), false]];
            if ($fx->effect['mutual'] && $this->isCreature($foe)) {
                $damage[] = [$foe, "o:{$fighter->id}", $much($foe), false];
            }
            $this->startDamageBatch($damage);
            if ($stat !== null) {
                $this->log("{$fighter->name()} and {$foe->name()} deal damage equal to their {$stat} to each other.");

                return;
            }
            $this->log("{$fighter->name()} ".($fx->effect['mutual'] ? 'fights' : 'deals damage equal to its power to')." {$foe->name()}.");
            foreach ($fx->effect['mutual'] && $this->isCreature($foe) ? [$fighter, $foe] : [] as $one) {
                $this->tell('one:fought', $one->controller, $one);
            }
        }
    }

    /** `divided` */
    private function effectDivided(EffectContext $fx): void
    {
        if ($fx->target !== null && $fx->target !== '-') {
            $this->startDamageBatch([[$fx->source, $fx->target, intdiv($fx->effect['total'], $fx->effect['sharing']) + ($fx->effect['slot'] === 0 ? $fx->effect['total'] % $fx->effect['sharing'] : 0), false, $fx->controller, $fx->sourceIncarnation ?? $fx->source->incarnation]]);
        }
    }

    /** `self_damage` */
    private function effectSelfDamage(EffectContext $fx): void
    {
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $amount = $fx->effect['amount'] ?? $this->power($fx->affected);
            $this->startDamageBatch([[$fx->affected, "o:{$fx->affected->id}:{$fx->affected->incarnation}", $amount, false]]);
        }
    }

    /** `regenerate` */
    private function effectRegenerate(EffectContext $fx): void
    {
        // `Regenerate each creature you control.`
        $objects = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : array_filter([$fx->affected]);
        foreach ($objects as $object) {
            $object->shields += $object->zone === GameObject::BATTLEFIELD ? 1 : 0;
        }
    }

    /** `prevent` */
    private function effectPrevent(EffectContext $fx): void
    {
        $shielded = ($fx->effect['you'] ?? false) ? "p:{$fx->controller}" : ($fx->affected !== null ? "o:{$fx->affected->id}" : ($fx->target === null ? null : implode(':', array_slice(explode(':', $fx->target), 0, 2))));
        if ($shielded !== null) {
            $this->prevent[$shielded] = ($fx->effect['amount'] ?? 0) === 'all' ? PHP_INT_MAX : ($this->prevent[$shielded] ?? 0) + $fx->amount;
            if ($fx->effect['gain'] ?? false) {
                $this->preventGain[$shielded] = $fx->controller;
            }
        }
    }
}
