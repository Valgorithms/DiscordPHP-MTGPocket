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

/**
 * Cards that can be played as something else: the back of a modal
 * double-faced card (rule 712.11), one door of a Room (rule 709.5), an
 * Adventure or Omen (rule 715), or from a graveyard the half of a split card
 * with aftermath (rule 702.127).
 *
 * The way to play it says which face (see {@see FACES}). While that is worked
 * out, and from then on, {@see GameObject::$face} makes the card that face for
 * everything that asks {@see GameObject::printed()}: its cost, its targets,
 * whether it is a land. It keeps the back on the battlefield. A Room enters
 * with the door it was cast as unlocked, and is what its unlocked doors say.
 *
 * @since 0.8.0
 */
trait Faces
{
    /** The part of a way to play a card that says which of {@see CardDefinition::$faces} it is. */
    public const array FACES = ['back' => 'bk', 'left' => 'dl', 'right' => 'dr', 'adventure' => 'av', 'aftermath' => 'am'];

    /**
     * A card as it is played a given way.
     *
     * @param CardDefinition $card
     * @param string|array   $how  See {@see plays()}.
     *
     * @return CardDefinition
     */
    public static function faceOf(CardDefinition $card, string|array $how): CardDefinition
    {
        return $card->faces === [] || $how === '' || is_string($how) && in_array($how, self::SPECIAL_PLAYS, true) ? $card : ($card->faces[self::castOptions($how)['face']] ?? $card);
    }

    /**
     * Works something out about a card with the face it would be played as.
     *
     * @template T
     *
     * @param int           $id
     * @param string        $face One of {@see FACES}, or empty.
     * @param callable(): T $do
     *
     * @return T
     */
    private function withFace(int $id, string $face, callable $do): mixed
    {
        $object = $this->objects[$id] ?? null;
        if ($object === null || $face === '' || $object->face !== null || ! isset($object->printed()->faces[$face])) {
            return $do();
        }
        [$object->face, $incarnation] = [$face, $object->incarnation];
        try {
            return $do();
        } finally {
            if ($object->incarnation === $incarnation) {
                $object->face = null;
            }
        }
    }

    /** Why a card can't be played as the face that was asked for, if it can't. */
    private function whyNotFace(GameObject $object, string $face): ?string
    {
        // The back of a battle is cast only once that has been defeated, and then nothing else of it is.
        $turned = array_filter($object->mayPlay, fn (array $rule) => $rule['turned'] ?? false) !== [];

        return match (true) {
            $turned !== ($face === 'back') && ($turned || ($object->card['layout'] ?? null) === 'transform') => "{$object->name()} can't be cast that way.",
            $face !== '' && $object->face !== $face => "{$object->name()} has no such face.",
            // On its Adventure already, it is cast from exile as the other half (rule 715.3d).
            $face === 'adventure' && array_filter($object->mayPlay, fn (array $rule) => $rule['whole'] ?? false) !== [] => "{$object->name()} was on its Adventure.",
            in_array($object->zone, [GameObject::GRAVEYARD, GameObject::EXILE], true) && ($as = current(array_filter(array_column($object->mayPlay, 'as'), fn (string $as) => $as !== $face))) => "{$object->name()} can be cast from there only as its ".ucfirst($as).'.',
            $face === '' && $object->face === null && $object->printed()->isRoom() => "Choose which door of {$object->name()} to cast.",
            default => null,
        };
    }

    /**
     * The ways to play a card as a land now.
     *
     * @param int $seat
     * @param int $id
     *
     * @return string[] Empty for the card as it is, `bk` for its back.
     */
    private function landWays(int $seat, int $id): array
    {
        $card = $this->objects[$id]->printed();

        return array_values(array_filter([
            ...$card->isLand() ? [''] : [],
            ...($card->faces['back'] ?? null)?->isLand() ? [self::FACES['back']] : [],
        ], fn (string $how) => $this->canPlayLand($seat, $id, $how)));
    }

    /** A Room that was cast enters with that door unlocked; the back of a card stays its back. */
    private function entersAsFace(GameObject $object, ?string $face): void
    {
        if ($face !== null && isset($object->printed()->faces[$face])) {
            $face === 'back' ? $object->face = $face : $object->doors = [$face];
        }
    }

    /**
     * What becomes of a card that resolved as its Adventure, or as its Omen: exiled, to be cast as the rest of it, or shuffled into its owner's library.
     *
     * @param GameObject $object
     * @param int        $seat   Who cast it.
     *
     * @return void
     */
    private function leavesOnAdventure(GameObject $object, int $seat): void
    {
        $omen = in_array('Omen', $object->printed()->subtypes, true);
        $this->moveTo($object, $omen ? GameObject::LIBRARY : GameObject::EXILE);
        if ($omen) {
            $this->log("{$object->name()} is shuffled into {$this->players[$object->owner]->name}'s library.");
            $this->shuffle($object->owner);
        } elseif ($object->zone === GameObject::EXILE) {
            $object->mayPlay[] = ['by' => $seat, 'lasts' => 'exiled', 'source' => $object->id, 'incarnation' => $object->incarnation, 'cast' => true, 'whole' => true];
            $this->log("{$object->name()} is exiled, on an Adventure; {$this->players[$seat]->name} may cast it from there.");
        }
    }

    /** `When you unlock this door, …`, and `whenever you fully unlock a Room` with the second one. */
    private function doorOpened(GameObject $room, string $door): void
    {
        $this->trigger($room, "unlocked the {$door}", $room->controller);
        $this->tell('one:unlocked', $room->controller, $room, ['how' => count($room->doors) === 2 ? ['fully'] : []]);
    }

    /**
     * Unlocks a locked door of a Room, or locks an unlocked one.
     *
     * @param GameObject $room
     * @param string     $door
     * @param int        $seat Who does it.
     *
     * @return void
     */
    private function turnLock(GameObject $room, string $door, int $seat): void
    {
        $name = $room->printed()->faces[$door]->name ?? null;
        if ($name === null || $room->zone !== GameObject::BATTLEFIELD) {
            return;
        }
        $opens = ! in_array($door, $room->doors, true);
        $doors = $opens ? [...$room->doors, $door] : array_diff($room->doors, [$door]);
        $room->doors = array_values(array_intersect(['left', 'right'], $doors));
        $this->log("{$this->players[$seat]->name} ".($opens ? 'unlocks' : 'locks')." {$name}.", $seat, ($opens ? 'unlock ' : 'lock ').$name);
        $this->giveAbilities();
        if ($opens) {
            $this->doorOpened($room, $door);
        }
    }

    /**
     * The doors of a Room that can be unlocked, or locked too.
     *
     * @param GameObject $room
     * @param bool       $either Whether an unlocked door can be locked.
     *
     * @return string[] Such as `unlock left`.
     */
    private static function doorsToTurn(GameObject $room, bool $either): array
    {
        return array_values(array_filter(array_map(
            fn (string $door) => in_array($door, $room->doors, true) ? ($either ? "lock {$door}" : null) : "unlock {$door}",
            $room->printed()->isRoom() ? ['left', 'right'] : []
        )));
    }
}
