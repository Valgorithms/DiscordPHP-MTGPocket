<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Prepared creatures: while one is prepared, a copy of its prepare spell is in
 * exile, and whoever controls the creature may cast it. Casting it unprepares
 * the creature.
 *
 * @since 0.8.0
 */
trait Preparing
{
    /** How long the copy of a prepare spell may be cast, in its rule; see {@see Permissions}. */
    private const string WHILE_PREPARED = 'prepared';

    /** Prepares a permanent that has a prepare spell and isn't prepared, or unprepares it. */
    private function setPrepared(?GameObject $object, bool $on): void
    {
        if ($object === null || $object->zone !== GameObject::BATTLEFIELD || $object->prepared === $on || $on && $object->printed()->prepare === null) {
            return;
        }
        $object->prepared = $on;
        $this->log($object->name().($on ? ' becomes prepared.' : ' is no longer prepared.'));
        $this->keepPrepareSpells();
    }

    /** One copy in exile for each prepared permanent, and none for the others. */
    private function keepPrepareSpells(): void
    {
        $there = [];
        foreach ($this->exile as $id) {
            $rule = $this->prepareRule($this->objects[$id]);
            if ($rule === null) {
                continue;
            }
            $source = $this->objects[$rule['source']];
            if ($source->prepared && $source->zone === GameObject::BATTLEFIELD && $source->incarnation === $rule['incarnation']) {
                $there[$source->id] = true;
            } else {
                $this->moveTo($this->objects[$id], GameObject::GONE);
            }
        }
        foreach ($this->permanents() as $object) {
            $spell = $object->prepared && ! isset($there[$object->id]) ? $object->printed()->prepare : null;
            if ($spell !== null) {
                $copy = new GameObject($this->nextId++, $object->controller, ['token' => true] + $spell->card, GameObject::EXILE);
                $copy->mayPlay = [['by' => $object->controller, 'lasts' => self::WHILE_PREPARED, 'source' => $object->id, 'incarnation' => $object->incarnation, 'cast' => true]];
                $this->objects[$copy->id] = $copy;
                $this->exile[] = $copy->id;
            }
        }
    }

    /** The rule by which the copy of a prepare spell may be cast. */
    private function prepareRule(GameObject $object): ?array
    {
        foreach ($object->mayPlay as $rule) {
            if ($rule['lasts'] === self::WHILE_PREPARED) {
                return $rule;
            }
        }

        return null;
    }
}
