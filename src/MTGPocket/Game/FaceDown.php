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
 * Permanents that are face down (rule 708): 2/2 creatures with no name, cost
 * or abilities but what {@see CardDefinition::faceDownCard()} gives them, and
 * the ways to turn them over.
 *
 * @since 0.8.0
 */
trait FaceDown
{
    /**
     * How a permanent came to be face down, when it was not cast that way:
     * manifested, cloaked (both turn up for the mana cost of a creature card,
     * and cloaked ones have ward), or put or turned face down by an effect.
     */
    public const array VEILS = ['manifest', 'cloak', 'face down'];

    /**
     * Turns a face-down permanent face up (rule 708.8): it becomes the card
     * it is, and its "is turned face up"
     * abilities trigger. An instant or sorcery card stays as it is (rule 701.40g).
     *
     * @param GameObject $object
     * @param bool       $mega   Whether its megamorph cost was paid for it.
     *
     * @return void
     */
    private function turnFaceUp(GameObject $object, bool $mega = false): void
    {
        $player = $this->players[$object->controller]->name;
        if (($holder = $this->forbiddenBy('unmask', $object->controller, $object)) !== null) {
            $this->log("{$holder} keeps a permanent of {$player} face down.");

            return;
        }
        if (! $object->printed()->isPermanentCard()) {
            $this->log("{$player} reveals a face-down creature: it is {$object->printed()->name}, and stays face down.");

            return;
        }
        $object->show();
        $this->giveAbilities();
        if ($mega) {
            $this->putCounters($object, '+1/+1', 1);
        }
        // `As CARDNAME is turned face up, put five +1/+1 counters on it.`: before anything triggers.
        foreach ($object->definition()->triggered as $ability) {
            foreach ($ability['event'] === 'as_turned_up' ? $ability['effects'] : [] as $effect) {
                $this->applyEffect($effect, $object, $object, $object->controller, 0, null, $object->incarnation);
            }
        }
        $this->passes = 0;
        $this->log("{$player} turns a face-down creature face up: it is {$object->name()}.", $object->controller, "unmorph {$object->name()}");
        $this->happens('shown', $object->controller, $object);
        $this->trigger($object, 'turned_face_up', $object->controller);
        $this->tell('one:shown', $object->controller, $object);
        // `Whenever a permanent (creature) you control is turned face up, …`
        foreach ($this->watchers($object->controller) as $permanent) {
            $this->trigger($permanent, 'permanent_turned_face_up', $permanent->controller, null, $object->id);
        }
    }

    /** `turn_face`: a permanent is turned face `up` or down. One with two faces can't be turned face down (rule 712.17). */
    private function effectTurnFace(EffectContext $fx): void
    {
        $object = $fx->affected;
        if ($object?->zone !== GameObject::BATTLEFIELD || $object->faceDown !== $fx->effect['up']) {
            return;
        }
        if ($fx->effect['up']) {
            $this->turnFaceUp($object);
        } elseif ($object->printed()->back === null && $object->mutations === []) {
            $name = $object->name();
            $object->hide('face down');
            $this->giveAbilities();
            $this->log("{$name} is turned face down.");
        }
    }

    /** `look_under`: its controller looks at face-down creatures, one or `all` of a kind, and knows them from then on, or `shows` them to everyone. */
    private function effectLookUnder(EffectContext $fx): void
    {
        $looked = isset($fx->effect['all']) ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source) : [$fx->affected];
        foreach (array_filter($looked, fn (?GameObject $o) => $o?->faceDown ?? false) as $object) {
            $shows = $fx->effect['shows'] ?? false;
            $object->seenBy = array_values(array_unique([...$object->seenBy, ...$shows ? array_keys($this->players) : [$fx->controller]]));
            $this->log($this->players[$fx->controller]->name.($shows ? " reveals a face-down permanent: it is {$object->printed()->name}." : ' looks at a face-down creature.'));
        }
    }

    /** A card just exiled is face down, and one player may look at it as long as it is there. */
    private function exiledFaceDown(GameObject $card, ?int $seat): void
    {
        $card->exiledBy = 'face down';
        $card->seenBy = $seat === null ? [] : [$seat];
    }

    /**
     * The cards exiled face down that a player may look at.
     *
     * @param int $seat
     *
     * @return GameObject[]
     */
    public function seenInExile(int $seat): array
    {
        $looks = array_filter($this->permanents($seat), fn (GameObject $o) => $this->hasKeyword($o, 'look at exiled with'));

        return array_values(array_filter(array_map(fn (int $id) => $this->objects[$id], $this->exile), fn (GameObject $card) => $card->exiledBy === 'face down'
            && (in_array($seat, $card->seenBy, true) || array_filter($looks, fn (GameObject $o) => $this->isLinked($card, $o)) !== [])));
    }

    /**
     * Whether a player may see what a face-down permanent is.
     *
     * @param int        $seat
     * @param GameObject $object
     *
     * @return bool
     */
    public function maySeeUnder(int $seat, GameObject $object): bool
    {
        return $object->controller === $seat || in_array($seat, $object->seenBy, true) || array_filter($this->rulers($seat), fn (GameObject $o) => $this->hasKeyword($o, 'look at face-down any time')) !== [];
    }
}
