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

use MTGPocket\Game\Game;
use MTGPocket\Game\GameObject;
use MTGPocket\Game\Selector;
use MTGPocket\Game\Step;

/**
 * Moving objects between zones: destroy, exile, sacrifice, bounce and return.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait ZoneEffects
{
    /** `sacrifice` */
    private function effectSacrifice(EffectContext $fx): void
    {
        if (isset($fx->effect['all'])) {
            foreach (array_filter($this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source), fn (GameObject $o) => $o->controller === $fx->controller) as $object) {
                $this->log("{$this->players[$object->controller]->name} sacrifices {$object->name()}.");
                $this->sacrifice($object);
            }

            return;
        }
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD && (! ($fx->effect['ifYours'] ?? false) || $fx->affected->controller === $fx->controller)) {
            $this->log("{$this->players[$seat = $fx->affected->controller]->name} sacrifices {$fx->affected->name()}.");
            $this->sacrifice($fx->affected);
            if (isset($fx->effect['draws'])) {
                $this->draw($seat, $fx->effect['draws']);
            }
        }
    }

    /** `exploit` */
    private function effectExploit(EffectContext $fx): void
    {
        // The game exploits a token or a creature with total power and toughness 2 or less.
        $fodder = $fx->affected === null ? null : $this->weakest($fx->controller, fn (GameObject $o) => $o->id !== $fx->affected->id && $this->isCreature($o) && $this->canBeSacrificed($o));
        if ($fodder !== null && ($fodder->definition()->isToken() || $this->power($fodder) + $this->toughness($fodder) <= 2)) {
            $this->log("{$fx->affected->name()} exploits {$fodder->name()}.");
            $this->happens("exploited by {$fx->affected->id}/{$fx->affected->incarnation}", $fx->controller, $fodder);
            $this->sacrifice($fodder);
            $this->trigger($fx->affected, 'exploits', $fx->controller);
            $this->tell('one:exploits', $fx->controller, $fx->affected, ['to' => $fodder]);
        }
    }

    /** `destroy`, `exile` */
    private function effectDestroy(EffectContext $fx): void
    {
        if (isset($fx->effect['all'])) {
            $doomed = $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source);
            if ($fx->effect['type'] === 'destroy') {
                // All at once: what one of them makes indestructible stays, also if that one goes first.
                $doomed = array_values(array_filter($doomed, fn (GameObject $object) => ! $this->hasKeyword($object, 'indestructible')));
                $this->withDeathObservers($doomed, fn (GameObject $object) => $this->destroy($object, ! ($fx->effect['noRegen'] ?? false)));
            } elseif (! ($fx->effect['until'] ?? false) || $fx->self?->zone === GameObject::BATTLEFIELD) {
                foreach ($doomed as $object) {
                    $this->moveTo($object, GameObject::EXILE);
                    if ($fx->effect['until'] ?? false) {
                        $fx->self->holding[] = $object->id;
                    }
                }
            }
            // `You gain 1 life for each creature exiled this way.`: those that left the battlefield.
            if (isset($fx->effect['gainEach'])) {
                $gone = count(array_filter($doomed, fn (GameObject $object) => $object->zone !== GameObject::BATTLEFIELD));
                if ($gone > 0) {
                    $this->gainLife($fx->controller, $gone * (int) $fx->effect['gainEach']);
                }
            }

            return;
        }
        if ($fx->effect['type'] === 'destroy') {
            $this->destroy($fx->affected, ! ($fx->effect['noRegen'] ?? false));

            return;
        }
        if (str_starts_with((string) $fx->target, 's:')) {
            $this->fromTheStack((string) $fx->target, GameObject::EXILE);

            return;
        }
        if ($fx->affected?->zone === GameObject::STACK) {
            // `Whenever you cast your first spell each turn, exile it, …`
            foreach ($this->stack as $item) {
                if (! self::isAbility($item) && $item['object'] === $fx->affected->id) {
                    $this->fromTheStack("s:{$item['id']}", GameObject::EXILE);

                    return;
                }
            }
            // No longer there: the spell that is resolving right now, which exiles itself.
        }
        // "… until this leaves the battlefield": nothing is exiled if it already has (rule 610.3c).
        if ($fx->effect['until'] ?? false) {
            if ($fx->self === null || $fx->self->zone !== GameObject::BATTLEFIELD || $fx->affected === null) {
                return;
            }
            $this->moveTo($fx->affected, GameObject::EXILE);
            $fx->self->holding[] = $fx->affected->id;
            if ($fx->effect['until'] === 'hand') {
                $fx->affected->exiledBy = 'held:hand';
            }

            return;
        }
        $this->moveTo($fx->affected, GameObject::EXILE);
    }

    /** `airbend` */
    private function effectAirbend(EffectContext $fx): void
    {
        // Airbend (TLA): exiled; its owner may cast it for {2} for as long as it remains exiled (see Game::castCost()).
        $object = str_starts_with((string) $fx->target, 's:') ? $this->fromTheStack((string) $fx->target, GameObject::EXILE) : $fx->affected;
        if ($object !== null && $object->zone === GameObject::BATTLEFIELD) {
            $this->moveTo($object, GameObject::EXILE);
        }
        if ($object !== null && $object->zone === GameObject::EXILE) {
            $object->exiledBy = 'airbend';
            $object->exiledOn = $this->turn;
            $this->log("{$object->name()} is airbent.");
            $this->bends('air', $fx->controller);
        }
    }

    /** `bounce` */
    private function effectBounce(EffectContext $fx): void
    {
        // Evacuation: `Return all creatures to their owners' hands.`
        if (isset($fx->effect['all'])) {
            foreach ($this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) as $object) {
                $this->moveTo($object, GameObject::HAND);
            }

            return;
        }
        if (str_starts_with((string) $fx->target, 's:')) {
            $this->fromTheStack((string) $fx->target, GameObject::HAND);
        } elseif ($fx->affected !== null) {
            $this->moveTo($fx->affected, GameObject::HAND);
        }
    }

    /** `return_self` */
    private function effectReturnSelf(EffectContext $fx): void
    {
        // `When CARDNAME dies, return it to the battlefield tapped under its owner's control.`
        if ($fx->affected !== null && $fx->affected->zone !== GameObject::BATTLEFIELD) {
            // `… attached to target creature`: an Aura with nothing to be put on stays where it is (rule 303.4g).
            $host = match ($fx->effect['attachTo'] ?? null) {
                null => null,
                'target' => $this->targetObject((string) $fx->target),
                default => is_string($fx->effect['attachTo']) ? $this->targetObject($fx->effect['attachTo']) : $this->objects[$fx->effect['attachTo']] ?? null,
            };
            $host = $host?->zone === GameObject::BATTLEFIELD ? $host : null;
            $card = ($fx->effect['transformed'] ?? false) ? $fx->affected->printed()->back : $fx->affected->printed();
            // A Curse is put on a player.
            $cursed = isset($fx->effect['attachTo']) && in_array($card?->aura['enchant'] ?? null, ['player', 'opponent'], true) && str_starts_with((string) $fx->target, 'p:') ? (int) substr((string) $fx->target, 2) : null;
            if (isset($fx->effect['attachTo']) && $cursed === null && ($aura = $card?->aura) !== null
                && ($host === null || ! $this->matchesKind($host, $aura['enchant'], ($fx->effect['yours'] ?? false) ? $fx->controller : $fx->affected->owner))) {
                return;
            }
            $this->log("{$fx->affected->name()} returns to the battlefield.");
            if ($fx->effect['crafted'] ?? false) {
                // `the exiled cards used to craft it`: linked to what it becomes (rule 702.167c).
                foreach (array_intersect($this->exiledBefore, $this->exile) as $id) {
                    $this->objects[$id]->exiledWith = ['id' => $fx->affected->id, 'incarnation' => $fx->affected->incarnation + 1] + ($this->objects[$id]->exiledWith ?? []);
                }
            }
            $this->putOntoBattlefield(
                $fx->affected,
                ($fx->effect['yours'] ?? false) ? $fx->controller : $fx->affected->owner,
                transformed: (bool) ($fx->effect['transformed'] ?? false),
                tapped: (bool) ($fx->effect['tapped'] ?? false),
                // `… with an additional loyalty counter on it if it's a planeswalker`: it may be more than one of them.
                entryState: (isset($fx->effect['countersIf']) && $card !== null ? ['counters' => array_merge($fx->effect['counters'] ?? [], ...array_column(array_filter($fx->effect['countersIf'], fn (array $one) => $this->matchesFilter($card, $one['filter'])), 'counters'))] : [])
                    + array_intersect_key($fx->effect, ['counters' => true, 'down' => true])
                    + (($fx->effect['attacking'] ?? false) && in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true) ? ['attacking' => true] : [])
                    + ($host === null ? [] : ['attachedTo' => $host->id]) + ($cursed === null ? [] : ['enchantedPlayer' => $cursed])
            );
        }
    }

    /** `bottom_self` */
    private function effectBottomSelf(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $this->log("{$fx->affected->name()} is put on the bottom of {$this->players[$fx->affected->owner]->name}'s library.");
            $this->moveTo($fx->affected, GameObject::LIBRARY);
            // moveTo() puts it on top (the end of the list); the bottom is the start.
            $library = &$this->players[$fx->affected->owner]->library;
            if ($fx->affected->zone === GameObject::LIBRARY && end($library) === $fx->affected->id) {
                array_unshift($library, array_pop($library));
                $this->happens('tucked', $fx->affected->owner, $fx->affected);
            }
            unset($library);
        }
    }

    /** `top_self` */
    private function effectTopSelf(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            // `… on your choice of the top or bottom of its owner's library`
            if (($fx->effect['either'] ?? false) && ! isset($fx->effect['said'])) {
                $this->askForWord($fx->controller, $fx->source, 'end', ['top', 'bottom'], $fx->effect);
                $this->pendingChoice['aim'] = $fx->target;

                return;
            }
            $under = (int) ($fx->effect['under'] ?? 0);
            $this->log("{$fx->affected->name()} is put ".($under > 0 ? 'into' : (($fx->effect['said'] ?? null) === 'bottom' ? 'on the bottom of' : 'on top of'))." {$this->players[$fx->affected->owner]->name}'s library".($under > 0 ? ", under the top {$under} cards." : '.'));
            $this->moveTo($fx->affected, GameObject::LIBRARY);
            if (($fx->effect['said'] ?? null) === 'bottom') {
                $this->toTheBottom($fx->affected->id);
            }
            $this->underTheTop($fx->affected, $under);
        }
    }

    /** `third from the top`: a card that was just put on top goes under as many cards, or to the bottom. */
    private function underTheTop(GameObject $card, int $under): void
    {
        $library = &$this->players[$card->owner]->library;
        if ($under > 0 && $card->zone === GameObject::LIBRARY && end($library) === $card->id) {
            $id = array_pop($library);
            array_splice($library, max(0, count($library) - $under), 0, [$id]);
        }
    }

    /** `sacrifice_end_combat` */
    private function effectSacrificeEndCombat(EffectContext $fx): void
    {
        // `Whenever CARDNAME attacks, sacrifice it at end of combat.`
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD) {
            $this->sacrificeAtEndOfCombat[$fx->self->id] = $fx->self->incarnation;
        }
    }

    /** `destroy_end_combat` */
    private function effectDestroyEndCombat(EffectContext $fx): void
    {
        // `Whenever CARDNAME blocks or becomes blocked by a (non-Wall) creature, destroy that creature at end of combat.`
        // `Whenever CARDNAME deals combat damage to a creature, destroy that creature at end of combat.`: the creature it dealt damage to.
        $that = isset($fx->effect['target']) ? $fx->affected : $this->objects[(int) ($fx->effect['that'] ?? -1)] ?? null;
        if ($that !== null && $that->zone === GameObject::BATTLEFIELD && ! in_array($fx->effect['notSubtype'] ?? null, $that->definition()->subtypes, true)) {
            $this->destroyAtEndOfCombat[$that->id] = $that->incarnation;
        }
    }

    /** `exile_graveyard` */
    private function effectExileGraveyard(EffectContext $fx): void
    {
        $seats = match ($fx->effect['each'] ?? null) {
            'opponent' => array_values($fx->opponents),
            'player' => array_keys($this->players),
            default => $fx->target === null ? [] : [(int) substr($fx->target, 2)],
        };
        foreach ($seats as $seat) {
            $zones = $fx->effect['zones'] ?? ['graveyard'];
            $exiled = array_merge(...array_map(fn (string $zone) => $this->players[$seat]->{$zone}, $zones));
            if (isset($fx->effect['kind'])) {
                $exiled = array_values(array_filter($exiled, fn (int $id) => $this->fitsSearch($this->objects[$id], ['filter' => $fx->effect['kind']])));
            }
            foreach ($exiled as $id) {
                $this->moveTo($this->objects[$id], GameObject::EXILE);
            }
            $this->log("{$this->players[$seat]->name}'s ".(isset($fx->effect['kind']) ? 'cards of one kind in their ' : '').implode(' and ', $zones).' '.(count($zones) === 1 && ! isset($fx->effect['kind']) ? 'is' : 'are')." exiled (".count($exiled).' '.(count($exiled) === 1 ? 'card' : 'cards').').');
        }
    }

    /** `reanimate` */
    private function effectReanimate(EffectContext $fx): void
    {
        // `Return all creature cards from your graveyard to the battlefield.`
        $cards = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : [$fx->affected];
        foreach ($cards as $card) {
            // Only a permanent card can enter the battlefield (rule 110.4).
            if ($card !== null && $card->zone === GameObject::GRAVEYARD && $card->printed()->isPermanentCard()) {
                $this->putOntoBattlefield($card, ($fx->effect['owner'] ?? false) ? $card->owner : $fx->controller, tapped: $fx->effect['tapped'] ?? false, entryState: $this->arrival($fx->effect, $fx));
                $this->log("{$card->name()} returns to the battlefield.");
                $this->followed = [(string) $fx->target => "o:{$card->id}:{$card->incarnation}"];
            }
        }
    }

    /** How a card that an effect puts onto the battlefield arrives, for {@see putOntoBattlefield()}. */
    private function arrival(array $effect, EffectContext $fx): array
    {
        return $this->endStepState($effect, $fx->source, $fx->controller, $fx->sourceIncarnation) + ['counters' => $effect['counters'] ?? [],
            'attacking' => ($effect['attacking'] ?? false) && in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true)]
            + (isset($effect['down']) ? ['down' => $effect['down']] : []) + (($effect['haste'] ?? false) ? ['haste' => true] : []) + (isset($effect['puton']) ? ['puton' => [$effect['puton'], $fx->controller, $fx->source->id]] : []) + (($effect['attached'] ?? false) && $fx->self !== null ? ['attachedTo' => $fx->self->id] : []);
    }

    /**
     * `from_hand`: `You may put a creature card from your hand onto the
     * battlefield.` Its controller chooses the cards one at a time; they
     * enter once that is done.
     */
    private function effectFromHand(EffectContext $fx): void
    {
        // Games saved before others could be: `land_from_hand`, which puts the first land.
        $effect = $fx->effect + ['filter' => 'land', 'may' => false, 'count' => 1, 'taken' => []];
        // `… from your hand or graveyard`
        $grave = $effect['grave'] ?? false;
        if ($fx->affected?->zone === GameObject::HAND || $grave && $fx->affected?->zone === GameObject::GRAVEYARD) {
            $effect['taken'][] = $fx->affected->id;
        }
        $left = array_values(array_filter([...$this->players[$fx->controller]->hand, ...($grave ? $this->players[$fx->controller]->graveyard : [])], fn (int $id) => ! in_array($id, $effect['taken'], true)
            && (isset($effect['down']) || $this->objects[$id]->printed()->isPermanentCard()) && $this->matchesFilter($this->objects[$id]->printed(), $effect['filter'])));
        if ($left !== [] && ! ($effect['done'] ?? false) && ($effect['count'] === 'any' || count($effect['taken']) < $effect['count'])) {
            $this->askForOne($fx->controller, $fx->source, 'hand', $left, $effect['may'], $effect);

            return;
        }
        $this->followed = [];
        foreach ($effect['taken'] as $id) {
            $card = $this->objects[$id];
            $before = "o:{$id}:{$card->incarnation}";
            $from = $card->zone === GameObject::GRAVEYARD ? 'graveyard' : 'hand';
            // Summoner's Grimoire: only some of them enter tapped and attacking.
            $charges = isset($effect['charges']) && $this->matchesFilter($card->printed(), $effect['charges']);
            $this->putOntoBattlefield($card, $fx->controller, tapped: $charges || ($effect['tapped'] ?? false), entryState: $this->arrival(($charges ? ['attacking' => true] : []) + $fx->effect, $fx));
            $this->log("{$this->players[$fx->controller]->name} puts {$card->name()} onto the battlefield from their {$from}.");
            $this->followed[$before] = "o:{$id}:{$card->incarnation}";
        }
        $then = $effect[$effect['taken'] === [] ? 'else' : 'then'] ?? [];
        // `If it's an Equipment, attach it to CARDNAME.`: about the one card that was put there.
        $it = ($effect['about'] ?? false) ? end($this->followed) ?: null : null;
        $this->nextSteps = $this->stepsFor($it === null ? $then : $this->telling($then, 'prior', $this->objectOf($it)), $it);
    }

    /** `chosen` */
    private function effectChosen(EffectContext $fx): void
    {
        // The creature that fights; see the next effect. And what is chosen this way.
        if ($fx->affected !== null) {
            $this->happens('chosen', $fx->controller, $fx->affected);
        }
    }

    /** `return_own` */
    private function effectReturnOwn(EffectContext $fx): void
    {
        $kind = Selector::kind($fx->effect['filter']);
        $own = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->selects($o, $kind, $fx->controller) && (! isset($fx->effect['color']) || in_array($fx->effect['color'], $o->definition()->colors, true))));
        if ($own === []) {
            return;
        }
        if (count($own) > 1 && $fx->effect['filter'] === 'creature') {
            $this->askForOne($fx->controller, $fx->source, 'one', array_map(fn (GameObject $o) => $o->id, $own), false, ['type' => 'bounce']);

            return;
        }
        // Single legal choice (or bounce-land default): tapped other basic lands first, else this one.
        usort($own, fn (GameObject $a, GameObject $b) => [$a->id === $fx->source->id, ! $a->tapped, ! in_array('Basic', $a->definition()->supertypes, true), $a->id]
            <=> [$b->id === $fx->source->id, ! $b->tapped, ! in_array('Basic', $b->definition()->supertypes, true), $b->id]);
        $back = $own[0];
        $this->moveTo($back, GameObject::HAND);
        $this->log("{$this->players[$fx->controller]->name} returns {$back->name()} to hand.");
    }

    /** `regrow` */
    private function effectRegrow(EffectContext $fx): void
    {
        if ($fx->source->zone === GameObject::GRAVEYARD && isset($fx->source->printed()->altCosts['regrowTo'])) {
            $this->putOntoBattlefield($fx->source, $fx->source->owner, tapped: $fx->source->printed()->altCosts['regrowTo'] === 'battlefield_tapped');
            $this->log("{$fx->source->name()} returns to the battlefield.");
        } elseif ($fx->source->zone === GameObject::GRAVEYARD) {
            $this->moveTo($fx->source, GameObject::HAND);
            $this->log("{$fx->source->name()} returns to {$this->players[$fx->source->owner]->name}'s hand.");
        }
    }

    /** `ninjutsu` */
    private function effectNinjutsu(EffectContext $fx): void
    {
        if ($fx->source->zone === GameObject::HAND && in_array($this->step, [Step::DeclareBlockers, Step::CombatDamage, Step::FirstStrikeDamage], true)) {
            $this->putOntoBattlefield($fx->source, $fx->controller, tapped: true, entryState: ['attacking' => true]);
            $this->log("{$fx->source->name()} enters tapped and attacking.");
        }
    }

    /** `unearth` */
    private function effectUnearth(EffectContext $fx): void
    {
        if ($fx->source->zone === GameObject::GRAVEYARD) {
            $this->putOntoBattlefield($fx->source, $fx->controller, entryState: ['unearthed' => true]);
            $this->log("{$fx->source->name()} returns to the battlefield with haste.");
        }
    }

    /** `flicker` */
    private function effectFlicker(EffectContext $fx): void
    {
        // It comes back as a new object, untapped and without counters, under its owner's control, `your control` or `an opponent's control`.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $this->moveTo($fx->affected, GameObject::EXILE);
            if ($fx->affected->zone === GameObject::EXILE) {
                $this->putOntoBattlefield($fx->affected, match (true) {
                    $fx->effect['yours'] ?? false => $fx->controller,
                    $fx->effect['under'] ?? false => $this->opponent($fx->controller),
                    default => $fx->affected->owner,
                }, tapped: $fx->effect['tapped'] ?? false, entryState: array_intersect_key($fx->effect, ['down' => true])
                    + (($fx->effect['attacking'] ?? false) && in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true) ? ['attacking' => true] : []));
                // `If it's a Spirit, put a +1/+1 counter on it.` after it: the one that came back.
                $this->followed[(string) $fx->target] = "o:{$fx->affected->id}:{$fx->affected->incarnation}";
                $this->log("{$fx->affected->name()} is exiled and returns to the battlefield.");
            }
        }
    }

    /** `tuck` */
    private function effectTuck(EffectContext $fx): void
    {
        $spell = str_starts_with((string) $fx->target, 's:') ? $this->stackItem((int) substr((string) $fx->target, 2)) : null;
        $object = $spell === null ? $fx->affected : $this->objects[$spell['object']];
        if ($object === null || ! in_array($object->zone, $spell === null ? [GameObject::BATTLEFIELD, GameObject::GRAVEYARD] : [GameObject::STACK], true)) {
            return;
        }
        $nth = $fx->effect['nth'] ?? (int) ($fx->effect['beneath'] ?? 0) + 1;
        // `… on their choice of the top or bottom of their library`, `… second from the top or on the bottom`
        if (($fx->effect['either'] ?? false) && ! isset($fx->effect['said'])) {
            // `… on your choice of the top or bottom of its owner's library`
            $this->askForWord(($fx->effect['by'] ?? null) === 'you' ? $fx->controller : $object->owner, $fx->source, 'end', [['top', 'second', 'third'][$nth - 1], 'bottom'], $fx->effect);
            $this->pendingChoice['aim'] = $fx->target;

            return;
        }
        $bottom = ($fx->effect['said'] ?? null) === 'bottom' || ($fx->effect['bottom'] ?? false);
        if ($spell === null) {
            $this->moveTo($object, GameObject::LIBRARY);
        } elseif ($this->fromTheStack((string) $fx->target, GameObject::LIBRARY) === null) {
            return;
        }
        $library = $this->players[$object->owner]->library;
        if ($object->zone === GameObject::LIBRARY && in_array($object->id, $library, true)) {
            $library = array_values(array_diff($library, [$object->id]));
            array_splice($library, $bottom ? 0 : max(0, count($library) - $nth + 1), 0, [$object->id]);
            $this->players[$object->owner]->library = $library;
            $this->log("{$object->name()} is put ".($bottom ? 'on the bottom of' : ['on the top of', 'second from the top of', 'third from the top of'][$nth - 1] ?? "at number {$nth} from the top of")." {$this->players[$object->owner]->name}'s library.");
        }
    }

    /** `haunt` */
    private function effectHaunt(EffectContext $fx): void
    {
        if ($fx->source->zone === GameObject::GRAVEYARD) {
            $this->haunt($fx->source, $fx->controller);
        }
    }

    /** `return_card` */
    private function effectReturnCard(EffectContext $fx): void
    {
        // `Return a creature card from your graveyard to your hand.`: the one with the highest mana value.
        // `… from among them`: only the cards just milled.
        $cards = array_values(array_filter($this->players[$fx->controller]->graveyard, fn (int $id) => $id !== $fx->source->id
            && (! ($fx->effect['fromMilled'] ?? false) || in_array($id, $this->lastMilled, true))
            && $this->matchesFilter($this->objects[$id]->definition(), $fx->effect['kind'])));
        usort($cards, fn (int $a, int $b) => $this->objects[$b]->definition()->cost->manaValue() <=> $this->objects[$a]->definition()->cost->manaValue());
        if (($back = $this->objects[$cards[0] ?? -1] ?? null) !== null) {
            $this->moveTo($back, GameObject::HAND);
            $this->log("{$this->players[$fx->controller]->name} returns {$back->name()} to hand.");
        }
    }

    /** `return_that` */
    private function effectReturnThat(EffectContext $fx): void
    {
        // `When enchanted land dies, return that card to its owner's hand.`
        $that = $this->objects[(int) ($fx->effect['that'] ?? -1)] ?? null;
        if ($that !== null && $that->zone === GameObject::GRAVEYARD) {
            $this->moveTo($that, GameObject::HAND);
            $this->log("{$that->name()} returns to its owner's hand.");
        }
    }

    /** `exile_transformed` */
    private function effectExileTransformed(EffectContext $fx): void
    {
        $front = $fx->effect['front'] ?? false;
        // `If CARDNAME was cast from a graveyard, exile it, then put it onto the battlefield transformed …`: a spell that is resolving.
        $object = $fx->self ?? ($fx->source->zone === GameObject::STACK && $fx->source->incarnation === $fx->sourceIncarnation ? $fx->source : null);
        if ($object === null || ! in_array($object->zone, [GameObject::BATTLEFIELD, GameObject::STACK], true) || ! $front && $object->printed()->back === null) {
            return;
        }
        $this->moveTo($object, GameObject::EXILE);
        if ($object->zone !== GameObject::EXILE) {
            return;
        }
        $this->putOntoBattlefield($object, $front || ($fx->effect['owner'] ?? false) ? $object->owner : $fx->controller, transformed: ! $front, entryState: array_intersect_key($fx->effect, ['counters' => true]));
        $this->log("{$object->printed()->name} returns to the battlefield".($front ? '.' : " transformed into {$object->name()}."));
    }

    /** `shuffle_in` */
    private function effectShuffleIn(EffectContext $fx): void
    {
        $objects = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : ($fx->affected === null ? [] : [$fx->affected]);
        $objects = array_filter($objects, fn (GameObject $o) => in_array($o->zone, [GameObject::BATTLEFIELD, GameObject::GRAVEYARD, GameObject::EXILE], true));
        foreach ($objects as $object) {
            $this->log("{$object->name()} is shuffled into {$this->players[$object->owner]->name}'s library.");
        }
        $this->shuffleIn($objects);
    }

    /**
     * Shuffles objects into their owners' libraries, each library once.
     *
     * @param GameObject[] $objects
     * @param int|null     $seat    Who shuffles even when there is nothing to shuffle in.
     */
    private function shuffleIn(array $objects, ?int $seat = null): void
    {
        foreach ($objects as $object) {
            $this->happens('shuffled_in', $object->owner, $object);
            $this->moveTo($object, GameObject::LIBRARY);
        }
        foreach (array_unique([...($seat === null ? [] : [$seat]), ...array_map(fn (GameObject $o) => $o->owner, $objects)]) as $owner) {
            $this->shuffle($owner);
        }
    }

    /** `shuffle_self` */
    private function effectShuffleSelf(EffectContext $fx): void
    {
        // `When CARDNAME is put into a graveyard from anywhere, shuffle it …`: the card while it is still there.
        $self = $fx->self ?? ((isset($fx->effect['from']) || in_array($fx->effect['event'] ?? null, ['to_graveyard_anywhere', 'to_graveyard_from_library'], true)) && $fx->source->zone === GameObject::GRAVEYARD ? $fx->source : null);
        if ($self !== null && $self->zone !== GameObject::LIBRARY && $self->zone !== GameObject::STACK) {
            $this->log("{$self->name()} is shuffled into {$this->players[$self->owner]->name}'s library.");
            $this->happens('shuffled_in', $self->owner, $self);
            $this->moveTo($self, GameObject::LIBRARY);
            $this->shuffle($self->owner);
        }
    }
}
