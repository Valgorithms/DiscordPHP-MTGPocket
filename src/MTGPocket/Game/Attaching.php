<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Game;

use MTGPocket\Game\Effects\EffectContext;

/**
 * Attaches Auras and Equipment to permanents and takes them off (rules 701.3
 * and 701.4), as {@see AttachText} reads it.
 *
 * @since 0.8.0
 */
trait Attaching
{
    /** `attach`: the card itself, or what `with` says, goes to what the effect is about. */
    private function effectAttach(EffectContext $fx): void
    {
        $with = $fx->effect['with'] ?? null;
        $gear = match (true) {
            ! array_key_exists('with', $fx->effect) => $fx->self,
            $with === 'created' => $this->objects[$this->lastCreatedTokens[0] ?? -1] ?? null,
            // What a search found.
            is_int($with) => $this->objects[$with],
            default => $this->targetObject((string) $with),
        };
        if ($gear === null || $fx->affected === null) {
            return;
        }
        // `attach all Auras enchanting target permanent to another permanent`: what is on it, and not itself.
        foreach (isset($fx->effect['gear']) ? $this->gearOn($gear, $fx->effect['gear']) : [$gear] as $one) {
            $this->attachTo($one, $fx->affected);
        }
    }

    /**
     * What of some kind is attached to a permanent.
     *
     * @return GameObject[]
     */
    private function gearOn(GameObject $host, string $what): array
    {
        return array_values(array_filter($this->permanents(), fn (GameObject $object) => $object->attachedTo === $host->id && $this->objectFits($object, "{{$what}}")));
    }

    /** `attach_to`: what the effect is about goes to the card itself or to `onto`. */
    private function effectAttachTo(EffectContext $fx): void
    {
        $host = $fx->effect['onto'] === 'self' ? $fx->self : $this->targetObject((string) $fx->effect['onto']);
        $gear = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : array_filter([$fx->affected]);
        foreach ($host === null ? [] : $gear as $one) {
            $this->attachTo($one, $host);
        }
    }

    /** `unattach`: the card itself, a target, or all Equipment on one. */
    private function effectUnattach(EffectContext $fx): void
    {
        $gear = match (true) {
            ! ($fx->effect['from'] ?? false) => array_filter([$fx->affected]),
            $fx->affected === null => [],
            default => array_filter($this->permanents(), fn (GameObject $object) => $object->attachedTo === $fx->affected->id && $object->definition()->isEquipment()),
        };
        // Which one of several, its player chooses.
        if (($fx->effect['single'] ?? false) && count($gear) > 1) {
            array_unshift($this->nextSteps, [['type' => 'unattach', 'among' => 'one_is_'.implode('+', array_map(fn (GameObject $one) => $one->id, array_values($gear)))], $fx->target]);

            return;
        }
        array_map($this->unattach(...), $gear);
    }

    /**
     * Attaches something to a permanent, or leaves it where it is when it
     * can't be attached to that (rule 701.3b).
     *
     * @param GameObject $gear
     * @param GameObject $host
     *
     * @return bool
     */
    private function attachTo(GameObject $gear, GameObject $host): bool
    {
        if ($gear->attachedTo === $host->id || ! $this->canBeAttached($gear, $host)) {
            return false;
        }
        $before = $this->objects[$gear->attachedTo ?? -1] ?? null;
        $gear->attachedTo = $host->id;
        // CR 613.7e: An Aura, Equipment, or Fortification receives a new timestamp when attached.
        $this->recordTimestamp($gear->id);
        if ($before !== null) {
            $this->nowUnattached($gear, $before);
        }
        $this->nowAttached($gear);
        $this->log("{$gear->name()} is attached to {$host->name()}.");

        return true;
    }

    /**
     * Whether something can be attached to a permanent (rules 301.5 and 303.4).
     *
     * @param GameObject $gear
     * @param GameObject $host
     *
     * @return bool
     */
    private function canBeAttached(GameObject $gear, GameObject $host): bool
    {
        $card = $gear->definition();

        return $gear->zone === GameObject::BATTLEFIELD && $host->zone === GameObject::BATTLEFIELD && $gear->id !== $host->id && match (true) {
            $card->isAura() => $gear->enchantedPlayer === null && $this->matchesKind($host, $card->aura['enchant'] ?? 'permanent', $gear->controller, $gear),
            $card->isEquipment() => ($this->isCreature($host) || $host->definition()->isPlaneswalker() && str_contains($card->text, "quipped permanent isn't a planeswalker and is a creature")) && (! $this->isCreature($gear) || $this->reconfigures($gear)),
            $card->isFortification() => $host->definition()->isLand() && ! $this->isCreature($gear),
            default => false,
        } && ! $this->shedBy($host, $gear);
    }

    /** Takes something off what it is attached to; an Aura stays on until it is put into the graveyard. */
    private function unattach(GameObject $gear): void
    {
        $host = $this->objects[$gear->attachedTo ?? -1] ?? null;
        if ($host === null || $gear->definition()->isAura()) {
            return;
        }
        $gear->attachedTo = null;
        $this->log("{$gear->name()} becomes unattached.");
        $this->nowUnattached($gear, $host);
    }

    /** `aura_swap` (CR 702.65): exchange this Aura with an Aura card in its controller's hand. */
    private function effectAuraSwap(EffectContext $fx): void
    {
        $self = $fx->self;
        $host = $self->zone === GameObject::BATTLEFIELD ? ($this->objects[$self->attachedTo ?? -1] ?? null) : null;
        if ($host === null || $host->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        if (! ($fx->effect['chosen'] ?? false)) {
            $auras = array_values(array_filter(
                $this->players[$fx->controller]->hand,
                function (int $id) use ($host, $fx): bool {
                    $card = $this->objects[$id]->printed();

                    return $card->isAura()
                        && $this->matchesKind($host, $card->aura['enchant'] ?? 'permanent', $fx->controller, $this->objects[$id])
                        && ! $this->shedBy($host, $this->objects[$id]);
                },
            ));
            if ($auras !== []) {
                $this->askForOne($fx->controller, $self, 'hand', $auras, true, ['type' => 'aura_swap', 'chosen' => true]);
            }

            return;
        }
        $swapId = $fx->target !== null && preg_match('/^o:(\d+)/', $fx->target, $m) ? (int) $m[1] : -1;
        $swap = $this->objects[$swapId] ?? null;
        if ($swap === null || $swap->zone !== GameObject::HAND || $swap->owner !== $fx->controller) {
            return;
        }
        $card = $swap->printed();
        if (! $card->isAura() || ! $this->matchesKind($host, $card->aura['enchant'] ?? 'permanent', $fx->controller, $swap) || $this->shedBy($host, $swap)) {
            return;
        }
        $this->moveTo($self, GameObject::HAND);
        $this->putOntoBattlefield($swap, $fx->controller, entryState: ['attachedTo' => $host->id]);
        $this->log("{$self->name()} is exchanged with {$swap->name()} (aura swap).");
    }
}
