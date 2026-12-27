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
use MTGPocket\Game\TextParser;

/**
 * Permanents that stay on the battlefield: size, tapping, control, attaching and transforming.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait PermanentEffects
{
    /** `cant_block_source` */
    private function effectCantBlockSource(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $fx->affected->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ["can't block o{$fx->source->id}"]];
        }
    }

    /** `must_block_source` */
    private function effectMustBlockSource(EffectContext $fx): void
    {
        if ($fx->effect['blocked'] ?? false) {
            // `Target creature blocks target creature this turn if able.`: this one is blocked by the one before.
            $blocker = $this->targetObject((string) $fx->effect['with']);
            if ($blocker?->zone === GameObject::BATTLEFIELD && $fx->affected !== null) {
                $blocker->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ["blocks o{$fx->affected->id} if able"]];
            }

            return;
        }
        if ($fx->affected !== null) {
            // `Another target creature blocks it this turn if able.`: the one before; see FightText.
            $whom = array_key_exists('with', $fx->effect) ? explode(':', (string) $fx->effect['with'])[1] ?? null : $fx->source->id;
            if ($whom !== null) {
                $fx->affected->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ["blocks o{$whom} if able"]];
            }
        }
    }

    /** `stop`: attackers become blocked, though no creature blocks them (rule 509.1h). */
    private function effectStop(EffectContext $fx): void
    {
        foreach (isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : [$fx->affected] as $object) {
            if ($object !== null && isset($this->attackers[$object->id]) && ! isset($this->blocked[$object->id])) {
                $this->blocked[$object->id] = true;
                $this->log("{$object->name()} becomes blocked.");
                $this->becameBlocked($object->id);
            }
        }
    }

    /** `leave_combat`: it stops attacking or blocking (rule 506.4). */
    private function effectLeaveCombat(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $this->removeFromCombat($fx->affected);
        }
    }

    /** `pump`, `base_pt` */
    private function effectPump(EffectContext $fx): void
    {
        // `Target spell or permanent becomes white until end of turn.`
        if (str_starts_with((string) $fx->target, 's:')) {
            $item = $this->stackItem((int) substr((string) $fx->target, 2));
            if ($item !== null && ! self::isAbility($item)) {
                $lines = array_values(preg_grep('/^'.TextParser::LASTS.'/', $fx->effect['keywords'], PREG_GREP_INVERT));
                $this->endowSpell($this->objects[$item['object']], ['lines' => $lines, 'keywords' => $lines, 'now' => $lines === $fx->effect['keywords']]);
            }

            return;
        }
        // Goblin Piledriver: `… for each other attacking Goblin.`
        if (isset($fx->effect['perAttacking'])) {
            $times = count(array_filter(array_keys($this->attackers), fn (int $id) => $id !== $fx->source->id && isset($this->objects[$id])
                && ($fx->effect['perAttacking'] === 'creature' || in_array($fx->effect['perAttacking'], $this->objects[$id]->definition()->subtypes, true))));
            $fx->effect = ['power' => $fx->effect['power'] * $times, 'toughness' => $fx->effect['toughness'] * $times] + $fx->effect;
        }
        // `… for each Aura and Equipment attached to it.`, counted as it resolves.
        if (isset($fx->effect['perAttached'])) {
            $times = count(array_filter($this->attachments($fx->source), fn (GameObject $o) => array_intersect(explode('|', $fx->effect['perAttached']), $o->definition()->subtypes) !== []));
            $fx->effect = ['power' => $fx->effect['power'] * $times, 'toughness' => $fx->effect['toughness'] * $times] + $fx->effect;
        }
        if (isset($fx->effect['xPump'])) {
            $n = isset($fx->effect['amount']) ? $fx->amount : $fx->x;
            $fx->effect = ['power' => $fx->effect['xPump'][0] * $n, 'toughness' => $fx->effect['xPump'][1] * $n] + $fx->effect;
        }
        // `Creatures target player controls gain …`: whose they are, when that is a target.
        $seat = isset($fx->effect['all']) && str_starts_with((string) $fx->target, 'p:') && isset($fx->effect['target']) ? (int) substr((string) $fx->target, 2) : null;
        $pumped = ($fx->effect['those'] ?? false) ? array_filter(array_map(fn (int $id) => $this->objects[$id], $this->handledLast()), fn (GameObject $o) => $o->zone === GameObject::BATTLEFIELD)
            : (isset($fx->effect['all']) ? array_filter($this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source), fn (GameObject $o) => $seat === null || $o->controller === $seat) : match ($fx->effect['each'] ?? null) {
                null => $fx->affected === null ? [] : [$fx->affected],
                'yours' => $this->permanents($fx->controller),
                'opponents' => array_filter($this->permanents(), fn (GameObject $o) => $o->controller !== $fx->controller),
                'without_flying' => array_filter($this->permanents(), fn (GameObject $o) => ! $this->hasKeyword($o, 'flying')),
                'attacking' => array_filter($this->permanents(), fn (GameObject $o) => isset($this->attackers[$o->id])),
                'attacking_yours' => array_filter($this->permanents($fx->controller), fn (GameObject $o) => isset($this->attackers[$o->id])),
                default => $this->permanents(),
            });
        $subtype = $fx->effect['subtype'] ?? null;
        $this->doneToGroup($fx->effect);
        foreach ($pumped as $object) {
            if (isset($fx->effect['each']) && ! $this->isCreature($object) && Selector::described($subtype) === null || (($fx->effect['other'] ?? false) && $object->id === $fx->source->id)) {
                continue;
            }
            // `If that creature would die this turn, exile it instead.`
            if ($fx->effect['exileIfDies'] ?? false) {
                $object->exileIfDies = $this->turn;
            }
            if (Selector::described($subtype) !== null ? ! $this->isOfType($object, $subtype, $fx->source)
                : $subtype !== null && ! in_array($subtype, $object->definition()->subtypes, true) && ! in_array('changeling', $object->definition()->keywords, true)) {
                continue;
            }
            // `Double its power and toughness`: +X/+X, where X is as much as each has of it (rule 701.10).
            $doubles = fn (string $what): bool => in_array($what, $fx->effect['double'] ?? [], true);
            // `Triple …`: as much again, twice.
            $times = ($fx->effect['tripled'] ?? false) ? 2 : 1;
            $effect = $this->lastingEffect(['power' => $doubles('power') ? $times * $this->power($object) : $fx->effect['power'], 'toughness' => $doubles('toughness') ? $times * $this->toughness($object) : $fx->effect['toughness'], 'keywords' => $fx->effect['keywords']] + (isset($fx->effect['base']) ? ['base' => $fx->effect['base']] : []) + (($fx->effect['animate'] ?? false) ? ['creature' => true] : []), $object, $fx);
            if ($effect !== null) {
                // `Target creature can't be the target of spells your opponents control this turn.`: opponents of who said so, whoever controls it.
                $effect['keywords'] = preg_replace('/^(untargetable \w+) opp /', '$1 seat:'.$this->opponent($fx->controller).' ', $effect['keywords']);
                $object->untilEndOfTurn[] = $effect;
            }
            $this->group[] = $object->id;
        }
        // An ability it gains now is there for what the same spell does next: `… gains "Whenever this creature is dealt damage, …"`.
        if (preg_grep('/^(?:'.TextParser::GIVEN.'|'.TextParser::BECOMES.')/', $fx->effect['keywords']) !== []) {
            $this->giveAbilities();
        }
    }

    /** `tap`, `untap` */
    private function effectTap(EffectContext $fx): void
    {
        $this->doneToGroup($fx->effect);
        // `Untap all Merfolk you control.`
        if (isset($fx->effect['all'])) {
            foreach ($this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) as $object) {
                $this->setTappedByEffect($object, $fx->effect['type'] === 'tap');
                $object->frozen = $object->frozen || ($fx->effect['freeze'] ?? false);
                $this->group[] = $object->id;
            }

            return;
        }
        // `Untap all creatures you control.` / `Tap all creatures your opponents control.`
        if (isset($fx->effect['each'])) {
            foreach ($this->permanents() as $object) {
                if ($this->isCreature($object) && ($object->controller === $fx->controller) === ($fx->effect['each'] === 'yours') && ! (($fx->effect['other'] ?? false) && $object->id === $fx->source->id)) {
                    $this->setTappedByEffect($object, $fx->effect['type'] === 'tap');
                    $this->group[] = $object->id;
                }
            }

            return;
        }
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $this->setTappedByEffect($fx->affected, $fx->effect['type'] === 'tap');
            $freeze = $fx->effect['freeze'] ?? false;
            $fx->affected->frozen = $fx->affected->frozen || (is_string($freeze) ? $this->conditionMet($freeze, $fx->source, $fx->controller) : $freeze);
            $this->putCounters($fx->affected, 'stun', (int) ($fx->effect['stun'] ?? 0), $fx->controller);
        }
    }

    /** `freeze` */
    private function effectFreeze(EffectContext $fx): void
    {
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $fx->affected->frozen = true;
        }
    }

    /** `hold`: `Lands you control don't untap during your next untap step.` */
    private function effectHold(EffectContext $fx): void
    {
        $all = $fx->effect['all'];
        foreach ($this->players as $seat => $player) {
            $theirs = match (true) {
                preg_match('/(?:^|[&{])you(?:[&}]|$)/', $all) === 1 => $seat === $fx->controller,
                preg_match('/(?:^|[&{])opp(?:[&}]|$)/', $all) === 1 => $seat !== $fx->controller,
                preg_match('/\bseat_is_(\d+)/', $all, $m) === 1 => $seat === (int) $m[1],
                default => true,
            };
            if ($theirs) {
                $player->held[] = ['all' => $all, 'seat' => $fx->controller, 'source' => $fx->source->id];
            }
        }
    }

    /**
     * What doesn't untap during this untap step of a player, of all that effects said about it.
     *
     * @return int[]
     */
    private function heldDown(int $seat): array
    {
        $ids = [];
        foreach ($this->players[$seat]->held as $held) {
            foreach ($this->selected(Selector::group($held['all']), $held['seat'], $this->objects[$held['source']] ?? null) as $object) {
                $ids[] = $object->id;
            }
        }
        $this->players[$seat]->held = [];

        return $ids;
    }

    /** `goad` */
    private function effectGoad(EffectContext $fx): void
    {
        // With one opponent, a goaded creature simply attacks each combat if able (rule 701.15b).
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $fx->affected->goadedBy = $fx->controller;
            $this->log("{$fx->affected->name()} is goaded.");
        }
    }

    /** `suspect`, or no longer (rule 701.60) */
    private function effectSuspect(EffectContext $fx): void
    {
        $suspects = match (true) {
            isset($fx->effect['all']) => $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source),
            $fx->effect['those'] ?? false => array_map(fn (int $id) => $this->objects[$id], $this->handledLast()),
            default => [$fx->affected],
        };
        $on = ! ($fx->effect['off'] ?? false);
        foreach ($suspects as $object) {
            if ($object?->zone === GameObject::BATTLEFIELD && $object->suspected !== $on && ($this->isCreature($object) && ! $this->hasKeyword($object, "can't become suspected") || ! $on)) {
                $object->suspected = $on;
                $this->log("{$object->name()} ".($on ? 'is suspected.' : 'is no longer suspected.'));
            }
        }
    }

    /** `control` */
    private function effectControl(EffectContext $fx): void
    {
        $to = match ($fx->effect['to'] ?? null) {
            null, 'owner' => $fx->controller,
            'opponent' => array_values($fx->opponents)[0] ?? $fx->controller,
            // `The player who controls the most creatures gains control of …`: nobody, when as many.
            'most' => match ($this->quantity($fx->effect['most'][0], $fx->source, $fx->controller) <=> $this->quantity($fx->effect['most'][1], $fx->source, $fx->controller)) {
                1 => $fx->controller,
                0 => null,
                default => array_values($fx->opponents)[0] ?? null,
            },
            // `Target opponent gains control of …`: that player, when they are still a legal target.
            default => str_starts_with($player = (string) ($fx->effect['to'] === 'target' ? $fx->target : ($fx->effect['with'] ?? null)), 'p:') ? (int) substr($player, 2) : null,
        };
        if ($to === null) {
            return;
        }
        // `Gain control of target noncreature spell.`
        if (str_starts_with((string) $fx->target, 's:')) {
            $this->handSpellTo((int) substr((string) $fx->target, 2), $to);

            return;
        }
        $gained = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : array_filter([$fx->affected]);
        if (isset($fx->effect['all'])) {
            $this->doneToGroup($fx->effect);
            array_push($this->group, ...array_map(fn (GameObject $o) => $o->id, array_values($gained)));
        }
        foreach ($gained as $object) {
            $this->giveControl($object, ($fx->effect['to'] ?? null) === 'owner' ? $object->owner : $to, $fx->effect['until'] ?? 'turn', $fx->source, $fx->sourceIncarnation);
        }
    }

    /** `exchange`: both change hands, or neither does (rule 701.12b). */
    private function effectExchange(EffectContext $fx): void
    {
        // `You and target opponent each gain control of all creatures the other controls until end of turn.`
        if (isset($fx->effect['every'])) {
            $this->doneToGroup($fx->effect);
            $all = array_filter($this->selected(Selector::group($fx->effect['every']), $fx->controller, $fx->source), fn (GameObject $o) => in_array("p:{$o->controller}", ["p:{$fx->controller}", $fx->target], true));
            foreach (array_map(fn (GameObject $o) => [$o, $o->controller === $fx->controller ? (int) substr((string) $fx->target, 2) : $fx->controller], $all) as [$object, $seat]) {
                $this->group[] = $object->id;
                $this->giveControl($object, $seat, $fx->effect['until'] ?? 'always', $fx->source, $fx->sourceIncarnation);
            }

            return;
        }
        $other = $fx->effect['with'] === 'self' ? $fx->self : $this->targetObject((string) $fx->effect['with']);
        [$one, $two] = [$fx->affected?->controller, $other?->controller];
        if ($one === null || $two === null || $one === $two || $fx->affected->zone !== GameObject::BATTLEFIELD || $other->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $this->giveControl($fx->affected, $two, 'always');
        $this->giveControl($other, $one, 'always');
    }

    /** `choose_target` */
    private function effectChooseTarget(EffectContext $fx): void
    {
    }

    /** `reflexive`: `When you do, …` triggers as the rest resolves, and gets its targets then (rule 603.12). */
    private function effectReflexive(EffectContext $fx): void
    {
        // `Sacrifice CARDNAME. When you do, …`: not when it was gone already.
        if (isset($fx->effect['once']) && array_filter($this->happened, fn (array $fact) => $fact[0] === $fx->effect['once'] && $fact[2] === $fx->source->id) === []) {
            return;
        }
        $effects = $this->sayingWhatWasDone(self::forX($fx->effect['effects'], $fx->x), $fx->source, $fx->controller);
        // `When you do, attach an Equipment of those just now to target creature.`: what was done before this triggered.
        $those = 'one_is_'.(implode('+', $this->handledLast()) ?: '0');
        if ($effects !== []) {
            array_walk_recursive($effects[0], function (mixed &$value) use ($those): void {
                $value = is_string($value) ? str_replace('one_is_#those', $those, $value) : $value;
            });
        }
        if ($fx->affected !== null) {
            // `When you do, it fights …`: what the first part was done to.
            $effects = array_map(fn (array $effect) => ($effect['with'] ?? null) === 'that' ? ['thatObject' => $fx->affected->id, 'thatIncarnation' => $fx->affected->incarnation] + $effect : $effect, $effects);
        }
        $triggerSource = $fx->source;
        $triggerIncarnation = $fx->sourceIncarnation ?? $fx->source->incarnation;
        if (($fx->effect['createdActor'] ?? false) && $this->lastCreatedTokens !== [] && isset($this->objects[$this->lastCreatedTokens[0]])) {
            $triggerSource = $this->objects[$this->lastCreatedTokens[0]];
            $triggerIncarnation = $triggerSource->incarnation;
        }
        $this->pendingTriggers[] = [
            'source' => $triggerSource->id,
            'incarnation' => $triggerIncarnation,
            'controller' => $fx->controller,
            'effects' => $effects,
            'kinds' => self::kindsForX(self::targetKindsOf($effects), $fx->x),
            'label' => "{$triggerSource->name()}'s ability",
            'text' => str_replace('CARDNAME', $triggerSource->name(), $fx->effect['text']),
        ] + (isset($fx->effect['modes']) ? ['modes' => $fx->effect['modes'], 'choose' => $this->modesNow($fx->effect['choose'], $fx->source, $fx->controller, $fx->x)] : [])
            + ($fx->x > 0 ? ['x' => $fx->x] : []) + ($this->exiledNow === [] ? [] : ['exiled' => array_values(array_unique($this->exiledNow))]);
    }

    /** `each_done`: `For each creature destroyed this way, its controller …`, about each of them as it was. */
    private function effectEachDone(EffectContext $fx): void
    {
        // `Those creatures gain trample …`: what the step before was done to; see ThoseText.
        [$who, $deed, $kind] = [...explode(' ', $fx->effect['did'], 3), '', ''];
        if ($who === 'it') {
            // `Choose a creature you control.`: it is chosen already, and the rest is as if it were a target.
            $steps = array_map(fn (array $effect) => ($effect['sameTarget'] ?? false) ? [$effect, $fx->target] : [$effect, null], $this->telling($fx->effect['effects'], 'prior', $this->objectOf((string) $fx->target)));
            array_unshift($this->nextSteps, ...$steps);

            return;
        }
        $done = match ($who) {
            'those', 'group' => array_filter(array_map(fn (int $id) => $this->objects[$id], $who === 'group' ? array_unique($this->group) : $this->handledLast()), fn (GameObject $o) => $deed === 'wherever' || $deed === 'cards' && $o->zone === GameObject::GRAVEYARD || $o->zone === GameObject::BATTLEFIELD
                && ($deed === '' || $this->selects($o, Selector::parse($deed), $fx->controller, $fx->source))),
            // `Put all creatures on the bottom of their owners' libraries.`
            'all' => $this->selected(Selector::group($deed), $fx->controller, $fx->source),
            // `Put a study counter on each card exiled this way.`
            'exile' => $this->exiledCards("{$deed} {$kind}", $fx->source, $fx->controller, $fx->sourceIncarnation),
            default => $this->done($deed, $kind, $fx->controller),
        };
        // `Destroy one of them at random.`
        if ($fx->effect['byLot'] ?? false) {
            $done = array_slice($this->random()->shuffleArray(array_values($done)), 0, 1);
        }
        // `Put the last chosen card into your hand.`
        if ($fx->effect['last'] ?? false) {
            $done = array_slice(array_values($done), -1);
        }
        foreach (array_reverse($done) as $object) {
            $was = $object->zone === GameObject::BATTLEFIELD || $who === 'exile' || in_array($deed, ['discarded', 'cards'], true) ? $object->incarnation : (array_key_last($object->lastKnownStatistics) ?? $object->incarnation);
            array_unshift($this->nextSteps, ...array_map(fn (array $effect) => [$effect, "o:{$object->id}:{$was}"], $fx->effect['effects']));
        }
    }

    /** `day_night`: `It becomes night.` (rule 731.1) */
    private function effectDayNight(EffectContext $fx): void
    {
        $this->becomesDay($fx->effect['to']);
    }

    /** `tap_or_untap`: its controller chooses, or neither if they `may`. What helps them more is offered first. */
    private function effectTapOrUntap(EffectContext $fx): void
    {
        $object = $fx->affected;
        if ($object?->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $said = $fx->effect['said'] ?? null;
        if ($said === null) {
            $first = $object->controller === $fx->controller ? 'untap' : 'tap';
            $this->askForWord($fx->controller, $fx->source, 'word', [$first, $first === 'tap' ? 'untap' : 'tap', ...$fx->effect['may'] ? ['neither'] : []], $fx->effect);
            $this->pendingChoice['aim'] = $fx->target;
        } elseif ($said !== 'neither') {
            $this->setTappedByEffect($object, $said === 'tap');
        }
    }

    /** `turn_door`: a door of a Room is unlocked, or `either` that or locked; its controller chooses which. */
    private function effectTurnDoor(EffectContext $fx): void
    {
        $doors = $fx->affected?->zone === GameObject::BATTLEFIELD ? self::doorsToTurn($fx->affected, $fx->effect['either']) : [];
        $said = $fx->effect['said'] ?? (count($doors) === 1 ? $doors[0] : null);
        if ($said === null && $doors !== []) {
            $this->askForWord($fx->controller, $fx->source, 'door', $doors, $fx->effect);
            $this->pendingChoice['aim'] = $fx->target;
        } elseif (in_array($said, $doors, true)) {
            $this->turnLock($fx->affected, explode(' ', $said)[1], $fx->controller);
        }
    }

    /** `prepare` */
    private function effectPrepare(EffectContext $fx): void
    {
        foreach (match (true) {
            isset($fx->effect['all']) => $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source),
            $fx->effect['those'] ?? false => array_map(fn (int $id) => $this->objects[$id], $this->handledLast()),
            $fx->effect['self'] ?? false => [$fx->self],
            default => [$fx->affected],
        } as $object) {
            $this->setPrepared($object, ! ($fx->effect['off'] ?? false));
        }
    }

    /** `saddled` */
    private function effectSaddled(EffectContext $fx): void
    {
        // `Target Mount you control becomes saddled until end of turn.`, or this one, as its ability resolves.
        $mount = ($fx->effect['self'] ?? false) ? $fx->self : $fx->affected;
        if ($mount !== null) {
            $mount->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => ['saddled']];
            $this->log("{$mount->name()} becomes saddled until end of turn.");
            $this->nowManned($mount, 'saddled');
        }
    }

    /** `crewed` */
    private function effectCrewed(EffectContext $fx): void
    {
        if ($fx->self !== null) {
            $fx->self->untilEndOfTurn[] = ['power' => 0, 'toughness' => 0, 'keywords' => [], 'creature' => true];
            $this->log("{$fx->self->name()} becomes an artifact creature until end of turn.");
            $this->nowManned($fx->self, 'crewed');
        }
    }
}
