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
 * The stack and free casts: copying, countering, cascade, discover, madness and hideaway.
 *
 * Used by {@see \MTGPocket\Game\Game}; each method applies the effect types named above it.
 *
 * @since 0.8.0
 */
trait SpellEffects
{
    /** `enters_with`: `Whenever you cast a creature spell, that creature enters with an additional +1/+1 counter on it.` */
    private function effectEntersWith(EffectContext $fx): void
    {
        foreach ($this->stack as $at => $item) {
            if ($item['id'] === ($fx->effect['stack'] ?? null) && $fx->amount > 0) {
                $this->stack[$at]['riders'][] = "with {$fx->amount} {$fx->effect['kind']}";
            }
        }
    }

    /** `counter` */
    private function effectCounter(EffectContext $fx): void
    {
        $stackId = (int) ($fx->effect['stack'] ?? substr((string) $fx->target, 2));
        foreach ($this->stack as $item) {
            if ($item['id'] === $stackId) {
                $name = $this->describeStackItem($stackId);
                if ($this->stackItemUncounterable($item)) {
                    $this->log("{$name} can't be countered.");
                    break;
                }
                // `… on your choice of the top or bottom of its owner's library`
                if (($fx->effect['either'] ?? false) && ! isset($fx->effect['said']) && ! self::isAbility($item)) {
                    $this->askForWord($fx->controller, $fx->source, 'end', ['top', 'bottom'], $fx->effect);
                    $this->pendingChoice['aim'] = $fx->target;
                    break;
                }
                // "… unless its controller pays {N}" (rule 118.12); `{X}`: the X this spell was cast with.
                if (isset($fx->effect['unless'])) {
                    $this->askToPay("{$name} is countered unless you pay :cost", str_replace('{X}', '{'.max(0, $fx->x).'}', $fx->effect['unless']), [], [], [['sameTarget' => true] + array_diff_key($fx->effect, ['unless' => true, 'target' => true])], $fx->target, $item['controller']);
                    break;
                }
                // `… that permanent loses all abilities …`: the one whose ability it was.
                $of = self::isAbility($item) ? $this->objects[$item['object']] ?? null : null;
                if ($of !== null && $of->zone === GameObject::BATTLEFIELD && $of->incarnation === $item['incarnation']) {
                    $this->touch($of);
                }
                if ($this->counterStackItem($stackId, $this->counteredTo($fx->effect, $item, $fx->source), $fx->controller) !== null) {
                    if (isset($fx->effect['suspend']) && ! self::isAbility($item)) {
                        $this->suspendInExile($this->objects[$item['object']], $fx->effect['suspend']);
                    }
                    if (($fx->effect['said'] ?? null) === 'bottom') {
                        $this->toTheBottom($item['object']);
                    }
                    // `If that spell is countered this way, …`
                    $this->happened[] = ['countered_all', $item['controller'], 1, ''];
                    // `Its controller loses 2 life.` after it: that player.
                    $this->followed[(string) $fx->target] = "p:{$item['controller']}";
                }
                break;
            }
        }
    }

    /** A card that was just put on top of its owner's library goes on the bottom, if it is there. */
    private function toTheBottom(int $id): void
    {
        $library = &$this->players[$this->objects[$id]->owner]->library;
        if (end($library) === $id) {
            array_unshift($library, array_pop($library));
        }
        unset($library);
    }

    /** Where a spell goes once it is countered: `If that spell is countered this way, exile it instead …`. */
    private function counteredTo(array $effect, array $item, GameObject $source): string
    {
        $fits = ! isset($effect['counteredKind']) || $this->objectFits($this->objects[$item['object']], $effect['counteredKind'], null, $source);

        // `exileCountered` is what older saved games say.
        return ! $fits ? GameObject::GRAVEYARD : $effect['counteredTo'] ?? (($effect['exileCountered'] ?? false) ? GameObject::EXILE : GameObject::GRAVEYARD);
    }

    /** `cascade` */
    private function effectCascade(EffectContext $fx): void
    {
        // Not cast while the trigger waited: on the bottom of its owner's library.
        $hit = $this->objects[(int) ($fx->effect['hit'] ?? 0)] ?? null;
        // Discover: into its owner's hand instead.
        if ($hit !== null && $hit->zone === GameObject::EXILE && $hit->exiledBy === 'cascade' && ($fx->effect['toHand'] ?? false)) {
            $this->moveTo($hit, GameObject::HAND);
            $this->log("{$hit->name()} goes to {$this->players[$hit->owner]->name}'s hand.");

            return;
        }
        if ($hit !== null && $hit->zone === GameObject::EXILE && $hit->exiledBy === 'cascade' && ($fx->effect['stay'] ?? false)) {
            $hit->exiledBy = 'hideaway';

            return;
        }
        if ($hit !== null && $hit->zone === GameObject::EXILE && $hit->exiledBy === 'cascade') {
            $this->removeFromZone($hit);
            $hit->moveTo(GameObject::LIBRARY);
            array_unshift($this->players[$hit->owner]->library, $hit->id);
            $this->log("{$hit->name()} goes to the bottom of the library.");
        }
    }

    /** `discover` */
    private function effectDiscover(EffectContext $fx): void
    {
        // Discover N (rule 701.57): the first nonland card with mana value N or less, cast free or put into your hand.
        $player = $this->players[$fx->controller];
        $missed = [];
        $hit = null;
        while ($hit === null && ($id = array_pop($player->library)) !== null) {
            $card = $this->objects[$id]->printed();
            if (! $card->isLand() && $card->cost->manaValue() <= $fx->amount) {
                $hit = $this->objects[$id];
            } else {
                $missed[] = $id;
            }
        }
        $missed = $this->random()->shuffleArray($missed);
        foreach ($missed as $id) {
            array_unshift($player->library, $id);
        }
        $this->tell('did:discovered', $fx->controller, null, ['amount' => $fx->amount]);
        if ($hit === null) {
            $this->log("{$player->name} discovers nothing.");

            return;
        }
        $hit->moveTo(GameObject::EXILE);
        $this->exile[] = $hit->id;
        $hit->exiledBy = 'cascade';
        $hit->exiledOn = $this->turn;
        $this->happens('discovered', $fx->controller, $hit);
        $this->log("{$player->name} discovers {$hit->name()}.");
        $this->pendingTriggers[] = [
            'source' => $fx->source->id, 'incarnation' => $fx->source->incarnation, 'controller' => $fx->controller,
            'effects' => [['type' => 'cascade', 'hit' => $hit->id, 'toHand' => true]], 'kinds' => [], 'label' => "{$fx->source->name()}'s discover", 'text' => "Cast {$hit->name()} without paying its mana cost, or put it into your hand.",
        ];
    }

    /** `madness` */
    private function effectMadness(EffectContext $fx): void
    {
        if ($fx->sourceIncarnation !== null && $fx->source->zone === GameObject::EXILE && $fx->source->exiledBy === 'madness'
            && $fx->source->incarnation === $fx->sourceIncarnation && $fx->source->owner === $fx->controller) {
            $this->pendingChoice = ['type' => 'optional_madness', 'id' => $this->nextChoiceId++, 'seat' => $fx->controller,
                'object' => $fx->source->id, 'incarnation' => $fx->sourceIncarnation, 'options' => ['accept', 'decline']];

            return;
        }
    }

    /** `exile_spell` */
    private function effectExileSpell(EffectContext $fx): void
    {
        if ($fx->source->zone === GameObject::STACK) {
            $this->moveTo($fx->source, GameObject::EXILE);
        }
    }

    /** `hideaway` */
    private function effectHideaway(EffectContext $fx): void
    {
        if ($fx->self !== null) {
            $this->hideaway($fx->self, $fx->controller, $fx->amount);
        }
    }

    /** `play_hidden` */
    private function effectPlayHidden(EffectContext $fx): void
    {
        $hidden = $fx->self?->hidden === null ? null : ($this->objects[$fx->self->hidden] ?? null);
        if ($hidden === null || $hidden->zone !== GameObject::EXILE || $hidden->exiledBy !== 'hideaway' || ! $this->conditionMet($fx->effect['if'] ?? 'always', $fx->self, $fx->controller)) {
            return;
        }
        $fx->self->hidden = null;
        if ($hidden->printed()->isLand()) {
            $this->putOntoBattlefield($hidden, $fx->controller);
            $this->log("{$this->players[$fx->controller]->name} plays {$hidden->name()} from exile.");

            return;
        }
        // Cast it for free while this waits on the stack, as cascade does; if not, it stays exiled.
        $hidden->exiledBy = 'cascade';
        $hidden->exiledOn = $this->turn;
        $this->log("{$this->players[$fx->controller]->name} may cast {$hidden->name()} without paying its mana cost.");
        $this->pendingTriggers[] = [
            'source' => $fx->self->id, 'incarnation' => $fx->self->incarnation, 'controller' => $fx->controller,
            'effects' => [['type' => 'cascade', 'hit' => $hidden->id, 'stay' => true]], 'kinds' => [], 'label' => "{$fx->self->name()}'s hideaway", 'text' => "Cast {$hidden->name()} without paying its mana cost.",
        ];
    }
}
