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
 * Permanents that transform (rule 701.27): which of them can, and what
 * happens as they do. Turn one over with {@see turnOver()}.
 *
 * @since 0.8.0
 */
trait Transforming
{
    /**
     * Whether a permanent can turn over: one with another face, that nothing
     * keeps as it is. With daybound, only day and night turn it (rule 702.145b).
     *
     * @param GameObject $object
     *
     * @return bool
     */
    private function canTransform(GameObject $object): bool
    {
        return $object->zone === GameObject::BATTLEFIELD && ! $object->faceDown && ($object->printed()->card['layout'] ?? null) !== 'flip'
            && ($object->face === 'back' || $object->printed()->back !== null) && ! $this->hasKeyword($object, "can't transform")
            && array_intersect(['daybound', 'nightbound'], $object->definition()->keywords) === [];
    }

    /**
     * Transforms a permanent. An ability of its own does so only if it has
     * not transformed since that ability was put onto the stack (rule 701.27f).
     *
     * @param GameObject $object
     *
     * @return bool Whether it did.
     */
    private function turnOver(GameObject $object): bool
    {
        $own = ($this->resolving['kind'] ?? null) === 'ability' && $this->resolving['object'] === $object->id && $this->resolving['id'] > 0;
        if (! $this->canTransform($object) || $own && $object->turnedAt > $this->resolving['id']) {
            return false;
        }
        $before = $object->name();
        // The back of a modal double-faced card is a card of its own, with its own mana value.
        if ($object->face === 'back' || isset($object->printed()->faces['back'])) {
            $object->face = $object->face === null ? 'back' : null;
        } else {
            $object->transformed = ! $object->transformed;
        }
        $this->log("{$before} transforms into {$object->name()}.");
        $this->followSteps($this->nowTurned($object));

        return true;
    }

    /**
     * What there is to do and to tell once a permanent has turned over.
     *
     * @param GameObject $object
     *
     * @return array[] Steps for what happens as it transforms.
     */
    private function nowTurned(GameObject $object): array
    {
        $object->turnedAt = $this->nextStackId;
        // Only an Aura is attached to a player.
        if (! $object->definition()->isAura()) {
            $object->enchantedPlayer = null;
        }
        $this->tell('one:turned', $object->controller, $object);
        $steps = [];
        foreach ($object->definition()->triggered as $ability) {
            if ($ability['event'] === 'turning') {
                array_push($steps, ...$this->insteadSteps($object, $object->controller, $ability['effects']));
            }
        }

        return $steps;
    }

    /**
     * `meld` (rule 701.42): both halves are exiled, and return as one
     * permanent. What is no card with that other half, such as a token that is
     * a copy of one, stays in exile.
     */
    private function effectMeld(EffectContext $fx): void
    {
        $called = Selector::group("{owned&called_is_{$fx->effect['with']}}");
        $half = array_values(array_filter($this->permanents($fx->controller), fn (GameObject $o) => $o->id !== $fx->self?->id && $this->selects($o, $called, $fx->controller)))[0] ?? null;
        if ($fx->self === null || $half === null) {
            return;
        }
        $both = [$fx->self, $half];
        foreach ($both as $one) {
            $this->moveTo($one, GameObject::EXILE);
        }
        [$one, $other] = array_map(fn (GameObject $o) => $o->zone === GameObject::EXILE ? $o->printed()->melded?->name : null, $both);
        if ($one === null || $one !== $other) {
            $this->log("{$fx->self->name()} and {$half->name()} stay in exile.");

            return;
        }
        $attacking = ($fx->effect['attacking'] ?? false) && in_array($this->step, [Step::DeclareAttackers, Step::DeclareBlockers], true);
        $this->log("{$fx->self->name()} and {$half->name()} meld into {$one}.");
        $this->putOntoBattlefield($fx->self, $fx->controller, tapped: (bool) ($fx->effect['attacking'] ?? false), entryState: ['melded' => $half->id] + ($attacking ? ['attacking' => true] : []));
    }

    /** `transform` */
    private function effectTransform(EffectContext $fx): void
    {
        $object = ($fx->effect['self'] ?? false) ? $fx->self : $fx->affected;
        // The werewolves turn over only if the number of spells says so.
        $met = match ($fx->effect['if'] ?? null) {
            'no_spells' => $this->spellsLastTurn() === 0,
            'two_spells' => $this->spellsLastTurn() >= 2,
            default => true,
        };
        if ($object === null || $object->zone !== GameObject::BATTLEFIELD || ! $met) {
            return;
        }
        // A flip card (rule 710): once, and it is not transforming.
        if ($fx->effect['flip'] ?? false) {
            if (! $object->transformed && ! $object->faceDown && ($object->printed()->card['layout'] ?? null) === 'flip' && $object->printed()->back !== null) {
                $before = $object->name();
                $object->transformed = true;
                $this->log("{$before} flips into {$object->name()}.");
            }

            return;
        }
        $this->turnOver($object);
    }

    /** `attach_player`: its controller chooses which player it is attached to. */
    private function effectAttachPlayer(EffectContext $fx): void
    {
        if ($fx->self?->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $said = $fx->effect['said'] ?? null;
        if ($said === null) {
            $this->askForWord($fx->controller, $fx->self, 'player', ['opponent', 'you'], $fx->effect);

            return;
        }
        $fx->self->enchantedPlayer = $said === 'you' ? $fx->controller : $this->opponent($fx->controller);
        $this->log("{$fx->self->name()} is attached to {$this->players[$fx->self->enchantedPlayer]->name}.");
    }
}
