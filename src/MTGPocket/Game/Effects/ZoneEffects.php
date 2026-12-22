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
            $this->log("{$this->players[$fx->affected->controller]->name} sacrifices {$fx->affected->name()}.");
            $this->sacrifice($fx->affected);
        }
    }

    /** `exploit` */
    private function effectExploit(EffectContext $fx): void
    {
        // The game exploits a token or a creature with total power and toughness 2 or less.
        $fodder = $fx->affected === null ? null : $this->weakest($fx->controller, fn (GameObject $o) => $o->id !== $fx->affected->id && $this->isCreature($o));
        if ($fodder !== null && ($fodder->definition()->isToken() || $this->power($fodder) + $this->toughness($fodder) <= 2)) {
            $this->log("{$fx->affected->name()} exploits {$fodder->name()}.");
            $this->moveTo($fodder, GameObject::GRAVEYARD);
            $this->trigger($fx->affected, 'exploits', $fx->controller);
        }
    }

    /** `destroy`, `exile` */
    private function effectDestroy(EffectContext $fx): void
    {
        if (isset($fx->effect['all'])) {
            $doomed = $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source);
            if ($fx->effect['type'] === 'destroy') {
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
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $this->moveTo($fx->affected, GameObject::EXILE);
            $fx->affected->exiledBy = 'airbend';
            $fx->affected->exiledOn = $this->turn;
            $this->log("{$fx->affected->name()} is airbent.");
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
        if ($fx->affected !== null) {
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
                default => $this->objects[$fx->effect['attachTo']] ?? null,
            };
            $host = $host?->zone === GameObject::BATTLEFIELD ? $host : null;
            if (isset($fx->effect['attachTo']) && ($aura = $fx->affected->printed()->aura) !== null && ($host === null || ! $this->matchesKind($host, $aura['enchant'], $fx->affected->owner))) {
                return;
            }
            $this->log("{$fx->affected->name()} returns to the battlefield.");
            $this->putOntoBattlefield(
                $fx->affected,
                ($fx->effect['yours'] ?? false) ? $fx->controller : $fx->affected->owner,
                transformed: (bool) ($fx->effect['transformed'] ?? false),
                tapped: (bool) ($fx->effect['tapped'] ?? false),
                entryState: array_intersect_key($fx->effect, ['counters' => true, 'down' => true])
                    + (($fx->effect['attacking'] ?? false) && in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true) ? ['attacking' => true] : [])
                    + ($host === null ? [] : ['attachedTo' => $host->id])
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
            }
            unset($library);
        }
    }

    /** `top_self` */
    private function effectTopSelf(EffectContext $fx): void
    {
        if ($fx->affected !== null) {
            $under = (int) ($fx->effect['under'] ?? 0);
            $this->log("{$fx->affected->name()} is put ".($under > 0 ? 'into' : 'on top of')." {$this->players[$fx->affected->owner]->name}'s library".($under > 0 ? ", under the top {$under} cards." : '.'));
            $this->moveTo($fx->affected, GameObject::LIBRARY);
            // `third from the top`: under as many of its cards, or at the bottom.
            $library = &$this->players[$fx->affected->owner]->library;
            if ($under > 0 && $fx->affected->zone === GameObject::LIBRARY && end($library) === $fx->affected->id) {
                $id = array_pop($library);
                array_splice($library, max(0, count($library) - $under), 0, [$id]);
            }
            unset($library);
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
            $exiled = $this->players[$seat]->graveyard;
            foreach ($exiled as $id) {
                $this->moveTo($this->objects[$id], GameObject::EXILE);
            }
            $this->log("{$this->players[$seat]->name}'s graveyard is exiled (".count($exiled).' '.(count($exiled) === 1 ? 'card' : 'cards').').');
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
            + (isset($effect['down']) ? ['down' => $effect['down']] : []) + (($effect['haste'] ?? false) ? ['haste' => true] : []) + (($effect['attached'] ?? false) && $fx->self !== null ? ['attachedTo' => $fx->self->id] : []);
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
        if ($fx->affected?->zone === GameObject::HAND) {
            $effect['taken'][] = $fx->affected->id;
        }
        $left = array_values(array_filter($this->players[$fx->controller]->hand, fn (int $id) => ! in_array($id, $effect['taken'], true)
            && (isset($effect['down']) || $this->objects[$id]->printed()->isPermanentCard()) && $this->matchesFilter($this->objects[$id]->printed(), $effect['filter'])));
        if ($left !== [] && ! ($effect['done'] ?? false) && ($effect['count'] === 'any' || count($effect['taken']) < $effect['count'])) {
            $this->askForOne($fx->controller, $fx->source, 'hand', $left, $effect['may'], $effect);

            return;
        }
        $this->followed = [];
        foreach ($effect['taken'] as $id) {
            $card = $this->objects[$id];
            $before = "o:{$id}:{$card->incarnation}";
            $this->putOntoBattlefield($card, $fx->controller, tapped: $effect['tapped'] ?? false, entryState: $this->arrival($fx->effect, $fx));
            $this->log("{$this->players[$fx->controller]->name} puts {$card->name()} onto the battlefield from their hand.");
            $this->followed[$before] = "o:{$id}:{$card->incarnation}";
        }
        $this->nextSteps = $this->stepsFor($effect[$effect['taken'] === [] ? 'else' : 'then'] ?? [], null);
    }

    /** `chosen` */
    private function effectChosen(EffectContext $fx): void
    {
        // The creature that fights; see the next effect.
    }

    /** `return_own` */
    private function effectReturnOwn(EffectContext $fx): void
    {
        // A land (or creature …) its controller returns to hand: a tapped one other than this, basic lands first; else this one.
        $kind = Selector::kind($fx->effect['filter']);
        $own = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $this->selects($o, $kind, $fx->controller) && (! isset($fx->effect['color']) || in_array($fx->effect['color'], $o->definition()->colors, true))));
        usort($own, fn (GameObject $a, GameObject $b) => [$a->id === $fx->source->id, ! $a->tapped, ! in_array('Basic', $a->definition()->supertypes, true), $a->id]
            <=> [$b->id === $fx->source->id, ! $b->tapped, ! in_array('Basic', $b->definition()->supertypes, true), $b->id]);
        if (($back = $own[0] ?? null) !== null) {
            $this->moveTo($back, GameObject::HAND);
            $this->log("{$this->players[$fx->controller]->name} returns {$back->name()} to hand.");
        }
    }

    /** `edict` */
    private function effectEdict(EffectContext $fx): void
    {
        // Each-player creature edicts request choices; other edict families retain their existing policy.
        $seats = match ($fx->effect['each'] ?? (isset($fx->effect['kind']) && $fx->target !== null ? 'target' : 'opponent')) {
            'target' => [(int) substr($fx->target, 2)],
            'player' => array_keys($this->players),
            default => array_values($fx->opponents),
        };
        $kind = Selector::group($fx->effect['kind'] ?? 'permanent');
        $fits = fn (GameObject $o) => $this->selects($o, $kind, $fx->controller, $fx->source);
        if (($fx->effect['each'] ?? null) === 'player' && ($fx->effect['kind'] ?? null) === 'creature' && ! isset($fx->effect['pick'])) {
            // Each player chooses in APNAP order; no selected object moves until all have chosen.
            usort($seats, fn (int $a, int $b) => (($a - $this->active + count($this->players)) % count($this->players)) <=> (($b - $this->active + count($this->players)) % count($this->players)));
            $groups = [];
            foreach ($seats as $seat) {
                $eligible = array_values(array_filter($this->permanents($seat), $fits));
                $cards = array_map(fn (GameObject $o) => $o->id, $eligible);
                $groups[] = ['seat' => $seat, 'cards' => $cards, 'incarnations' => array_column(array_map(fn (GameObject $o) => ['id' => $o->id, 'incarnation' => $o->incarnation], $eligible), 'incarnation', 'id'),
                    'count' => min($fx->amount, count($cards)), 'selected' => $fx->amount === 0 ? [] : (count($cards) <= $fx->amount ? $cards : null)];
            }
            if ($this->advanceEdictChoices($groups)) {
                return;
            }

            return;
        }
        $victims = [];
        foreach ($seats as $seat) {
            $fitting = $fits;
            // `… the creature with the greatest power among creatures they control.`: a tie goes to the weakest of them.
            if (isset($fx->effect['pick'])) {
                $measure = fn (GameObject $o) => str_ends_with($fx->effect['pick'], 'power') ? $this->power($o) : $o->definition()->cost->manaValue();
                $values = array_map($measure, array_filter($this->permanents($seat), $fits));
                if ($values !== []) {
                    $best = str_starts_with($fx->effect['pick'], 'greatest') ? max($values) : min($values);
                    $fitting = fn (GameObject $o) => $fits($o) && $measure($o) === $best;
                }
            }
            for ($i = 0; $i < $fx->amount && ($victim = $this->weakest($seat, fn (GameObject $o) => $fitting($o) && ! isset($victims[$o->id]))) !== null; $i++) {
                $victims[$victim->id] = $victim;
            }
        }
        // All players' selections belong to one event, even when an observer is among them.
        $this->withDeathObservers(array_values($victims), function (GameObject $victim): void {
            $this->log("{$this->players[$victim->controller]->name} sacrifices {$victim->name()}.");
            $this->sacrifice($victim);
        });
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
        // It comes back as a new object, untapped and without counters, under its owner's control.
        if ($fx->affected !== null && $fx->affected->zone === GameObject::BATTLEFIELD) {
            $this->moveTo($fx->affected, GameObject::EXILE);
            if ($fx->affected->zone === GameObject::EXILE) {
                $this->putOntoBattlefield($fx->affected, $fx->affected->owner);
                $this->log("{$fx->affected->name()} is exiled and returns to the battlefield.");
            }
        }
    }

    /** `tuck` */
    private function effectTuck(EffectContext $fx): void
    {
        if ($fx->affected !== null && in_array($fx->affected->zone, [GameObject::BATTLEFIELD, GameObject::GRAVEYARD], true)) {
            $this->moveTo($fx->affected, GameObject::LIBRARY);
            $library = &$this->players[$fx->affected->owner]->library;
            if (($fx->effect['bottom'] ?? false) && in_array($fx->affected->id, $library, true)) {
                $library = [$fx->affected->id, ...array_values(array_diff($library, [$fx->affected->id]))];
            }
            unset($library);
            $this->log("{$fx->affected->name()} is put on the ".(($fx->effect['bottom'] ?? false) ? 'bottom' : 'top')." of {$this->players[$fx->affected->owner]->name}'s library.");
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
        if ($fx->self !== null && $fx->self->zone === GameObject::BATTLEFIELD && $fx->self->printed()->back !== null) {
            $this->moveTo($fx->self, GameObject::EXILE);
            $this->putOntoBattlefield($fx->self, $fx->controller, transformed: true);
            $this->log("{$fx->self->printed()->name} returns to the battlefield transformed into {$fx->self->name()}.");
        }
    }

    /** `shuffle_self` */
    private function effectShuffleSelf(EffectContext $fx): void
    {
        // `When CARDNAME is put into a graveyard from anywhere, shuffle it …`: the card while it is still there.
        $self = $fx->self ?? (($fx->effect['event'] ?? null) === 'to_graveyard_anywhere' && $fx->source->zone === GameObject::GRAVEYARD ? $fx->source : null);
        if ($self !== null && $self->zone !== GameObject::LIBRARY && $self->zone !== GameObject::STACK) {
            $this->log("{$self->name()} is shuffled into {$this->players[$self->owner]->name}'s library.");
            $this->moveTo($self, GameObject::LIBRARY);
            $this->shuffle($self->owner);
        }
    }
}
