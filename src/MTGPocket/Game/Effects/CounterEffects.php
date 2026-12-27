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
            $this->putCounters($fx->affected, '+1/+1', $fx->amount, $fx->controller);
        }
    }

    /** `missing_counter`: one at random of the kinds that are not on it yet. */
    private function effectMissingCounter(EffectContext $fx): void
    {
        $kinds = $fx->self === null ? [] : array_values(array_filter($fx->effect['kinds'], fn (string $kind) => $fx->self->counter($kind) === 0));
        if ($kinds !== []) {
            $this->putCounters($fx->self, $this->random()->shuffleArray($kinds)[0], 1, $fx->controller);
        }
    }

    /** `monstrosity` */
    private function effectMonstrosity(EffectContext $fx): void
    {
        if ($fx->affected !== null && ! $fx->affected->monstrous) {
            $this->putCounters($fx->affected, '+1/+1', $fx->amount, $fx->controller);
            $fx->affected->monstrous = true;
            $this->log("{$fx->affected->name()} becomes monstrous.");
            $this->trigger($fx->affected, 'monstrous', $fx->affected->controller, null, $fx->amount);
        }
    }

    /** `fading` */
    private function effectFading(EffectContext $fx): void
    {
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            if ($fx->affected->counter('fade') > 0) {
                $this->takeOff($fx->affected, 'fade', 1);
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
            $this->takeOff($fx->affected, 'time', 1);
            if ($fx->affected->counter('time') === 0) {
                $this->log("The last time counter leaves {$fx->affected->name()}.");
                $this->sacrifice($fx->affected);
            }
        }
    }

    /** `training` */
    private function effectTraining(EffectContext $fx): void
    {
        // Training: another attacking creature has greater power.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD && array_filter(array_keys($this->attackers), fn (int $id) => $id !== $fx->affected->id && $this->power($this->objects[$id]) > $this->power($fx->affected)) !== []) {
            $this->putCounters($fx->affected, '+1/+1', 1, $fx->controller);
            $this->log("Training: {$fx->affected->name()} gets a +1/+1 counter.");
            $this->tell('one:trained', $fx->affected->controller, $fx->affected);
        }
    }

    /** `renown` */
    private function effectRenown(EffectContext $fx): void
    {
        if ($fx->affected !== null && ! $fx->affected->renowned) {
            $this->putCounters($fx->affected, '+1/+1', $fx->amount, $fx->controller);
            $fx->affected->renowned = true;
            $this->log("{$fx->affected->name()} becomes renowned.");
            $this->tell('one:renowned', $fx->affected->controller, $fx->affected);
        }
    }

    /** `graft` */
    private function effectGraft(EffectContext $fx): void
    {
        $to = $this->objects[(int) ($fx->effect['to'] ?? -1)] ?? null;
        if ($fx->affected !== null && $to !== null && $to->zone === GameObject::BATTLEFIELD && $fx->affected->counter('+1/+1') > 0) {
            $this->takeOff($fx->affected, '+1/+1', 1);
            $this->putCounters($to, '+1/+1', 1, $fx->controller);
            $this->log("{$fx->affected->name()} moves a +1/+1 counter onto {$to->name()}.");
        }
    }

    /** `counters` */
    private function effectCounters(EffectContext $fx): void
    {
        $this->doneToGroup($fx->effect);
        // Evolve (rule 702.100): `Whenever CARDNAME evolves, …` waits for this.
        if (($fx->effect['evolves'] ?? false) && $fx->affected?->zone === GameObject::BATTLEFIELD) {
            $this->putCounters($fx->affected, '+1/+1', $fx->amount, $fx->controller);
            $this->tell('one:evolved', $fx->affected->controller, $fx->affected);

            return;
        }
        // Zabaz, the Glimmerwasp.
        if (($fx->effect['modular'] ?? false) && $fx->affected?->zone === GameObject::BATTLEFIELD && $fx->amount > 0) {
            $more = array_filter($this->standing('modular more'), fn (array $rule) => $rule[0]->controller === $fx->affected->controller && $this->isCreature($fx->affected));
            $this->putCounters($fx->affected, '+1/+1', $fx->amount + count($more), $fx->controller);

            return;
        }
        // `Put a -1/-1 counter on each attacking creature.`
        if (isset($fx->effect['all'])) {
            $all = $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source);
            // `… for each creature …, equal to the difference`: counted for each of them before any gets its counters.
            $own = isset($fx->effect['ofItsOwn']) ? array_map(fn (GameObject $object) => $this->quantity($fx->effect['ofItsOwn'], $object, $fx->controller), $all) : [];
            foreach ($all as $at => $object) {
                $this->putCounters($object, $fx->effect['kind'] ?? '+1/+1', $own[$at] ?? $fx->amount, $fx->controller);
                $this->group[] = $object->id;
            }

            return;
        }
        if (($fx->effect['each'] ?? null) === 'yours') {
            foreach ($this->permanents($fx->controller) as $object) {
                if ((isset($fx->effect['subtype']) ? ($this->isOfType($object, $fx->effect['subtype'], $fx->source) || Selector::described($fx->effect['subtype']) === null && in_array('changeling', $object->definition()->keywords, true)) : $this->isCreature($object))
                    && (! ($fx->effect['other'] ?? false) || $object->id !== $fx->source->id)
                    && (! isset($fx->effect['withKeyword']) || $this->hasKeyword($object, $fx->effect['withKeyword']))
                    && (! isset($fx->effect['withCounter']) || $object->counter('+1/+1') > 0)) {
                    $this->putCounters($object, '+1/+1', $fx->amount, $fx->controller);
                    $this->group[] = $object->id;
                }
            }

            return;
        }
        if (($fx->effect['each'] ?? null) === 'attacking') {
            foreach ($this->permanents() as $object) {
                if (isset($this->attackers[$object->id]) && (! ($fx->effect['other'] ?? false) || $object->id !== $fx->source->id)) {
                    $this->putCounters($object, '+1/+1', $fx->amount, $fx->controller);
                    $this->group[] = $object->id;
                }
            }

            return;
        }
        // `Put a -1/-1 counter on each creature (your opponents control).`
        if (in_array($fx->effect['each'] ?? null, ['all', 'opponents'], true)) {
            foreach ($this->permanents() as $object) {
                if ($this->isCreature($object) && ($fx->effect['each'] === 'all' || $object->controller !== $fx->controller) && (! ($fx->effect['other'] ?? false) || $object->id !== $fx->source->id)) {
                    $this->putCounters($object, $fx->effect['kind'] ?? '+1/+1', $fx->amount, $fx->controller);
                    $this->group[] = $object->id;
                }
            }

            return;
        }
        // Each lore counter put on a Saga starts its chapter (rule 714.2b).
        if ($fx->affected !== null && ($fx->effect['kind'] ?? '') === 'lore' && $this->keywordAmount($fx->affected, 'saga') > 0) {
            $this->addLore($fx->affected, $fx->amount, $fx->controller);

            return;
        }
        // `Exile target card from a graveyard. Put a memory counter on it.`: the card it is in exile.
        $object = $fx->affected ?? $this->cardJustExiled($fx->effect, $fx->target);
        if ($object !== null) {
            $this->putCounters($object, $fx->effect['kind'] ?? '+1/+1', $fx->amount, $fx->controller);
        }
    }

    /** `remove_counters`: so many (or all) of a kind, or of any; `upto` as many as their player likes. */
    private function effectRemoveCounters(EffectContext $fx): void
    {
        if (isset($fx->effect['upto'])) {
            $this->removeUpTo($fx->effect, $fx);

            return;
        }
        foreach ($this->withCounters($fx->effect, $fx) as $object) {
            $taken = $this->takeCounters($object, $fx->effect['kind'] ?? '+1/+1', ($fx->effect['amount'] ?? 1) === 'all' ? null : $fx->amount, $fx->controller);
            if ($taken !== []) {
                $this->log("{$object->name()} loses ".self::countersListed($taken).'.');
            }
        }
    }

    /** Takes off as many counters as their player likes, asked for each kind on each object or on the player targeted; then all at once. */
    private function removeUpTo(array $effect, EffectContext $fx): void
    {
        if (! isset($effect['asks'])) {
            [$effect['asks'], $effect['moves'], $effect['amount']] = [[], [], $fx->amount];
            $has = str_starts_with((string) $fx->target, 'p:') && ! isset($effect['all'])
                ? [$fx->target => array_filter(['poison' => $this->players[(int) substr($fx->target, 2)]->poison, 'energy' => $this->players[(int) substr($fx->target, 2)]->energy])]
                : array_map(fn (GameObject $object) => array_filter($object->counters), array_column(array_map(fn (GameObject $object) => [$object->id, $object], $this->withCounters($effect, $fx)), 1, 0));
            foreach ($has as $id => $counters) {
                foreach ($counters as $kind => $n) {
                    if (in_array($effect['kind'], ['any', (string) $kind], true)) {
                        $effect['asks'][] = [$id, (string) $kind, $n];
                    }
                }
            }
        } elseif (isset($effect['said'])) {
            [$id, $kind] = array_shift($effect['asks']);
            $effect['moves'][] = [$id, $kind, (int) $effect['said']];
            unset($effect['said']);
        }
        $left = $effect['amount'] - array_sum(array_column($effect['moves'], 2));
        if ($effect['asks'] !== [] && $left > 0) {
            $this->askForWord($fx->controller, $fx->source, 'moved', array_map(strval(...), range(0, min($left, $effect['asks'][0][2]))), $effect);
            $this->pendingChoice['aim'] = $fx->target;

            return;
        }
        foreach ($effect['moves'] as [$id, $kind, $n]) {
            if ($n < 1) {
                continue;
            }
            if (is_string($id)) {
                $player = $this->players[(int) substr($id, 2)];
                $player->{$kind} = max(0, $player->{$kind} - $n);
                $this->log("{$player->name} loses {$n} {$kind} counter".($n === 1 ? '' : 's').'.');
            } elseif (($taken = $this->takeCounters($this->objects[$id], $kind, $n, $fx->controller)) !== []) {
                $this->log("{$this->objects[$id]->name()} loses ".self::countersListed($taken).'.');
            }
        }
    }

    /** `double_counters`: as many again as it has (rule 701.10e), of a kind or of each. */
    private function effectDoubleCounters(EffectContext $fx): void
    {
        foreach ($this->withCounters($fx->effect, $fx) as $object) {
            $kind = $fx->effect['kind'] ?? '+1/+1';
            $has = array_filter($kind === 'any' ? $object->counters : [$kind => $object->counter($kind)]);
            foreach ($has as $each => $n) {
                $this->putCounters($object, (string) $each, $n, $fx->controller);
                $this->log("{$object->name()} now has {$object->counter((string) $each)} {$each} counters.");
            }
        }
    }

    /**
     * `move_counters`: from the card itself, from a target chosen before, from
     * its target onto the card (`aimed`), from all of a group, or those of what
     * died, which are put on another as they were (rule 122.8). How many of
     * `any` number, or of `some`, its player is asked for each kind on each.
     */
    private function effectMoveCounters(EffectContext $fx): void
    {
        if (in_array($fx->effect['amount'], ['any', 'some'], true) || str_starts_with((string) $fx->effect['from'], 'all ')) {
            $this->moveAnyNumber($fx->effect, $fx);

            return;
        }
        $onto = $fx->effect['from'] === 'aimed' ? $fx->self : $fx->affected;
        $from = match ($fx->effect['from']) {
            'aimed' => $fx->affected,
            'self' => $fx->self,
            'chosen' => ($fx->effect['with'] ?? null) === null ? null : $this->targetObject($fx->effect['with']),
            // `Sacrifice CARDNAME: Put CARDNAME's counters on …`: itself, where no trigger says which one.
            'that' => $fx->source,
            default => $this->objects[(int) $fx->effect['from']] ?? null,
        };
        // Onto itself, or onto nothing: they stay where they are.
        if ($from === null || $onto === null || $from->id === $onto->id) {
            return;
        }
        $moved = (is_int($fx->effect['from']) || $fx->effect['from'] === 'that') && $from->zone !== GameObject::BATTLEFIELD ? $this->countersOf($from)
            : $this->takeCounters($from, $fx->effect['kind'] ?? '+1/+1', $fx->effect['amount'] === 'all' ? null : $fx->amount, $fx->controller);
        foreach ($moved as $kind => $n) {
            $this->putCounters($onto, (string) $kind, $n, $fx->controller);
        }
        if ($moved !== []) {
            $this->log("{$onto->name()} gets ".self::countersListed($moved)." from {$from->name()}.");
        }
    }

    /** Moves as many counters as their player likes, asked for each kind on each permanent; then all are moved at once. */
    private function moveAnyNumber(array $effect, EffectContext $fx): void
    {
        $from = (string) $effect['from'];
        $onto = $from === 'aimed' || str_starts_with($from, 'all ') ? $fx->self : $fx->affected;
        if ($onto === null || $onto->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        if (! isset($effect['asks'])) {
            $sources = match (true) {
                str_starts_with($from, 'all ') => $this->selected(Selector::group(substr($from, 4)), $fx->controller, $fx->source),
                $from === 'aimed' => [$fx->affected],
                $from === 'self' => [$fx->self],
                default => [($effect['with'] ?? null) === null ? null : $this->targetObject($effect['with'])],
            };
            [$effect['asks'], $effect['moves']] = [[], []];
            foreach ($sources as $source) {
                foreach ($source === null || $source->id === $onto->id || $source->zone !== GameObject::BATTLEFIELD ? [] : array_filter($source->counters) as $kind => $n) {
                    if (in_array($effect['kind'], ['any', (string) $kind], true)) {
                        $effect['asks'][] = [$source->id, (string) $kind, $n];
                    }
                }
            }
            if ($effect['amount'] === 'all') {
                [$effect['moves'], $effect['asks']] = [$effect['asks'], []];
            }
        } elseif (isset($effect['said'])) {
            [$id, $kind] = array_shift($effect['asks']);
            $effect['moves'][] = [$id, $kind, (int) $effect['said']];
            unset($effect['said']);
        }
        if ($effect['asks'] !== []) {
            [$id, $kind, $most] = $effect['asks'][0];
            // `One or more`: the last has to be something, when nothing else was.
            $least = $effect['amount'] === 'some' && count($effect['asks']) === 1 && array_sum(array_column($effect['moves'], 2)) === 0 ? 1 : 0;
            $this->askForWord($fx->controller, $fx->source, 'moved', array_map(strval(...), range($least, $most)), $effect);
            $this->pendingChoice['aim'] = $fx->target;

            return;
        }
        $gets = [];
        foreach ($effect['moves'] as [$id, $kind, $n]) {
            foreach ($n > 0 && ($source = $this->objects[$id])->zone === GameObject::BATTLEFIELD ? $this->takeCounters($source, $kind, $n, $fx->controller) : [] as $one => $taken) {
                $gets[$one] = ($gets[$one] ?? 0) + $taken;
            }
        }
        foreach ($gets as $kind => $n) {
            $this->putCounters($onto, (string) $kind, $n, $fx->controller);
        }
        if ($gets !== []) {
            $this->log("{$onto->name()} gets ".self::countersListed($gets).'.');
        }
    }

    /**
     * The permanents an effect about counters is about.
     *
     * @param array         $effect
     * @param EffectContext $fx
     *
     * @return GameObject[]
     */
    private function withCounters(array $effect, EffectContext $fx): array
    {
        return array_filter(
            isset($effect['all']) ? $this->selected(Selector::group($effect['all']), $fx->controller, $fx->source) : [$fx->affected],
            fn (?GameObject $object) => $object !== null && ($object->zone === GameObject::BATTLEFIELD || $this->isSuspended($object)
                // Darigaaz Reincarnated: `if this card is exiled with an egg counter on it, remove an egg counter from it`
                || $object->zone === GameObject::EXILE && self::isFaceUp($object))
        );
    }

    /**
     * `two +1/+1 counters and a flying counter`, for the log.
     *
     * @param array<string, int> $counters
     *
     * @return string
     */
    private static function countersListed(array $counters): string
    {
        return implode(' and ', array_map(fn (int $n, string $kind) => "{$n} {$kind} counter".($n === 1 ? '' : 's'), $counters, array_map(strval(...), array_keys($counters))));
    }

    /** `endure` */
    private function effectEndure(EffectContext $fx): void
    {
        // Endure N: counters while it's here, else an N/N Spirit; a target that became illegal does nothing.
        if (isset($fx->effect['target']) || ($fx->effect['sameTarget'] ?? false)) {
            if ($fx->affected !== null) {
                $this->putCounters($fx->affected, '+1/+1', $fx->amount, $fx->controller);
            }
        } elseif ($fx->source->zone === GameObject::BATTLEFIELD) {
            $this->putCounters($fx->source, '+1/+1', $fx->amount, $fx->controller);
        } else {
            $this->createToken(Tokens::creature(['Spirit'], ['W'], (string) $fx->amount, (string) $fx->amount), $fx->controller);
        }
    }

    /** `proliferate` */
    private function effectProliferate(EffectContext $fx): void
    {
        // `Proliferate twice.`
        for ($times = isset($fx->effect['amount']) ? $fx->amount : 1; $times > 0; $times--) {
            $this->proliferate($fx->controller, $fx->opponents);
        }
    }

    /**
     * Proliferate (rule 701.27): your permanents' counters grow (not -1/-1,
     * stun or age); your opponents' -1/-1 and stun counters, and each player's
     * poison (opponents) or energy (you).
     *
     * @param int   $seat
     * @param int[] $opponents
     */
    private function proliferate(int $seat, array $opponents): void
    {
        // `If you would proliferate, proliferate twice instead.`
        $times = 2 ** min(6, count(array_filter($this->permanents($seat), fn (GameObject $o) => $this->hasKeyword($o, 'proliferates twice'))));
        for ($i = 0; $i < $times; $i++) {
            $this->proliferateOnce($seat, $opponents);
        }
    }

    /** @param int[] $opponents */
    private function proliferateOnce(int $seat, array $opponents): void
    {
        foreach ($this->permanents() as $object) {
            $yours = $object->controller === $seat;
            foreach (array_keys($object->counters) as $kind) {
                if ($yours !== in_array($kind, ['-1/-1', 'stun', 'age'], true)) {
                    $this->putCounters($object, $kind, 1, $seat);
                }
            }
        }
        foreach ($opponents as $other) {
            $this->players[$other]->poison += $this->players[$other]->poison > 0 ? $this->playerCountersBecome(1, 'poison', $seat, $other) : 0;
        }
        $this->players[$seat]->energy += $this->players[$seat]->energy > 0 ? $this->playerCountersBecome(1, 'energy', $seat, $seat) : 0;
        $this->log("{$this->players[$seat]->name} proliferates.");
        $this->tell('did:proliferated', $seat);
    }

    /** `tally`: for each kind of counter on something (or for one kind), its player puts another on it or takes one off. */
    private function effectTally(EffectContext $fx): void
    {
        $effect = $fx->effect;
        if ($fx->affected?->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $effect['asks'] ??= $effect['kind'] === 'any' ? array_map(strval(...), array_keys(array_filter($fx->affected->counters))) : [$effect['kind']];
        if (isset($effect['said'])) {
            $kind = array_shift($effect['asks']);
            if ($effect['said'] === 'more') {
                $this->putCounters($fx->affected, $kind, 1, $fx->controller);
            } else {
                $this->takeCounters($fx->affected, $kind, 1, $fx->controller);
            }
            unset($effect['said']);
        }
        if ($effect['asks'] !== []) {
            $this->askForWord($fx->controller, $fx->source, 'tally', ['more', 'less'], $effect);
            $this->pendingChoice['aim'] = $fx->target;
        }
    }

    /**
     * `more_of_each`: another counter of each kind that a permanent or player has, or with `single` of one that its player chooses.
     * With `from` it is a kind that some of those have and it does not.
     */
    private function effectMoreOfEach(EffectContext $fx): void
    {
        $player = str_starts_with((string) $fx->target, 'p:') ? $this->players[(int) substr((string) $fx->target, 2)] : null;
        if ($player === null && $fx->affected?->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $has = $player !== null ? array_filter(['poison' => $player->poison, 'energy' => $player->energy]) : array_filter($fx->affected->counters);
        $kinds = array_map(strval(...), array_keys($has));
        if (isset($fx->effect['from'])) {
            $all = array_map(fn (GameObject $object) => array_keys(array_filter($object->counters)), array_filter($this->permanents(), fn (GameObject $object) => $this->objectFits($object, $fx->effect['from'], null, $fx->source)));
            $kinds = array_values(array_diff(array_unique(array_map(strval(...), array_merge(...array_values($all)))), $kinds));
        }
        if ($fx->effect['single'] ?? false) {
            if (! isset($fx->effect['said']) && count($kinds) > 1) {
                $this->askForWord($fx->controller, $fx->source, 'counter', $kinds, $fx->effect);
                $this->pendingChoice['aim'] = $fx->target;

                return;
            }
            $kinds = array_intersect($kinds, [$fx->effect['said'] ?? $kinds[0] ?? null]);
        }
        foreach ($kinds as $kind) {
            if ($player !== null) {
                $player->{$kind} += $this->playerCountersBecome(1, $kind, $fx->controller, $player->seat);
            } else {
                $this->putCounters($fx->affected, $kind, 1, $fx->controller);
            }
        }
    }

    /** `scavenge` */
    private function effectScavenge(EffectContext $fx): void
    {
        // The game picks your strongest creature for the counters.
        $creatures = array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->isCreature($o));
        usort($creatures, fn (GameObject $a, GameObject $b) => $this->power($b) <=> $this->power($a));
        if ($creatures !== [] && $fx->amount > 0) {
            $this->putCounters($creatures[0], '+1/+1', $fx->amount, $fx->controller);
            $this->log("{$creatures[0]->name()} gets {$fx->amount} +1/+1 counter".($fx->amount === 1 ? '' : 's').' (scavenge).');
        }
    }

    /** `backup` */
    private function effectBackup(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $this->putCounters($fx->affected, '+1/+1', $fx->amount, $fx->controller);
            if ($fx->affected->id !== $fx->source->id) {
                $fx->affected->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => $fx->effect['keywords'] ?? []];
                $this->giveAbilities();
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
        if (($land = $fx->affected) === null || $land->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $land->awakened = $land->earthbent = true;
        $this->putCounters($land, '+1/+1', $fx->amount, $fx->controller);
        $this->log("{$this->players[$fx->controller]->name} earthbends {$fx->amount}: {$land->name()} becomes a 0/0 creature with haste that is still a land.");
        $this->bends('earth', $fx->controller);
    }

    /** `bolster` */
    private function effectBolster(EffectContext $fx): void
    {
        $creatures = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->isCreature($o)));
        if ($creatures !== []) {
            usort($creatures, fn (GameObject $a, GameObject $b) => $this->toughness($a) <=> $this->toughness($b));
            $this->putCounters($creatures[0], '+1/+1', $fx->amount, $fx->controller);
            $this->log("{$this->players[$fx->controller]->name} bolsters {$fx->amount}: {$creatures[0]->name()}.");
        }
    }

    /** `level` */
    private function effectLevel(EffectContext $fx): void
    {
        if ($fx->self !== null) {
            $this->putCounters($fx->self, 'level', 1, $fx->controller);
        }
    }

    /** `charge` */
    private function effectCharge(EffectContext $fx): void
    {
        if ($fx->self !== null && $fx->amount > 0) {
            $this->putCounters($fx->self, 'charge', $fx->amount, $fx->controller);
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

    /** `solve`: a Case is solved, once and for as long as it stays (rule 719.3). */
    private function effectSolve(EffectContext $fx): void
    {
        if ($fx->self === null || $this->classLevel($fx->self) > 1) {
            return;
        }
        $harness = (bool) ($fx->effect['harness'] ?? false);
        $fx->self->counters['class'] = 2;
        $this->bonusSources = $this->bonuses = null;
        $this->log("{$fx->self->name()} is ".($harness ? 'harnessed.' : 'solved.'));
        if ($harness) {
            return;
        }
        foreach ($this->watchers($fx->self->controller) as $object) {
            $this->trigger($object, 'you_solve', $object->controller);
        }
    }
}
