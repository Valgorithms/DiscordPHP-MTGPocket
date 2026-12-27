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
 * What goes elsewhere instead of dying or going to a graveyard (rule 614),
 * as {@see ElsewhereText} reads it. {@see Game::moveTo()} asks as it moves
 * anything to a graveyard.
 */
trait Elsewhere
{
    /** Whether the card that is about to go to a graveyard was cycled: `if it wasn't cycled, exile it instead`. */
    private bool $cycling = false;

    /**
     * The rule that sends an object elsewhere, if there is one. Of several,
     * its own comes first, then the oldest.
     *
     * @param GameObject        $object  Where it still is.
     * @param GameObject[]|null $holders The permanents there were, when several leave at once.
     *
     * @return array|null With `holder`.
     */
    private function goesElsewhere(GameObject $object, ?array $holders = null): ?array
    {
        $found = null;
        foreach ([...($holders ?? $this->permanents()), ...$this->emblems()] as $holder) {
            if ($holder->definition()->triggered === [] || $found !== null && $holder->id !== $object->id) {
                continue;
            }
            foreach ($holder->definition()->triggersOn('elsewhere') as $rule) {
                if (! $this->gained($holder, $rule)) {
                    continue;
                }
                foreach ($rule['would'] as $would) {
                    if ($this->wouldGo($object, $would, $holder)) {
                        $found = $rule + ['holder' => $holder];
                        break 2;
                    }
                }
            }
        }

        return $found;
    }

    /** Whether what a rule waits for is what would happen to an object that goes to a graveyard now. */
    private function wouldGo(GameObject $object, array $would, GameObject $holder): bool
    {
        $here = $object->zone === GameObject::BATTLEFIELD;
        if ($this->cycling && isset($would['cycled']) || ! ($would['tokens'] ?? false) && $object->definition()->isToken()
            || $would['event'] !== 'one:binned' && ! $here
            || $would['event'] === 'one:died' && ! $this->isCreature($object) && ! $object->definition()->isPlaneswalker()) {
            return false;
        }
        $told = $would['event'] === 'one:binned'
            ? ['seat' => $object->owner, 'how' => ["from:{$object->zone}", ...($here ? [] : ['away'])]]
            : ['seat' => $object->controller, 'how' => ['to:graveyard']];
        $waits = false;
        $this->whileTold($told, function () use (&$waits, $would, $holder, $object): void {
            $waits = $this->waitsForThis($would, $holder, $holder->controller, $object->id, null);
        });

        return $waits;
    }

    /** The zone a rule sends an object to. */
    private static function zoneInstead(array $rule): string
    {
        return match ($rule['to']) {
            'exile' => GameObject::EXILE,
            'hand' => GameObject::HAND,
            default => GameObject::LIBRARY,
        };
    }

    /** Once it has gone there: where in the library, with which counters, and by what it was exiled. */
    private function arriveElsewhere(GameObject $object, array $rule): void
    {
        $holder = $rule['holder'];
        $this->log("{$object->name()} ".match ($rule['to']) {
            'exile' => 'is exiled',
            'hand' => "goes to its owner's hand",
            'shuffled' => "is shuffled into its owner's library",
            default => "goes to the {$rule['to']} of its owner's library",
        }." instead because of {$holder->name()}.");
        if ($rule['to'] === 'bottom' && $object->zone === GameObject::LIBRARY) {
            $library = &$this->players[$object->owner]->library;
            $library = [$object->id, ...array_values(array_diff($library, [$object->id]))];
        } elseif ($rule['to'] === 'shuffled') {
            $this->shuffle($object->owner);
        }
        if ($object->zone !== GameObject::EXILE) {
            return;
        }
        $object->exiledWith = ['id' => $holder->id, 'incarnation' => $holder->incarnation, 'turn' => $this->turn];
        foreach ($rule['with'] ?? [] as $kind => $n) {
            $object->addCounters($kind, $n);
        }
    }

    /** What else a rule does about an object that went elsewhere. */
    private function followElsewhere(GameObject $object, array $rule, ?DepartureCharacteristics $was): void
    {
        $holder = $rule['holder'];
        $this->followAtOnce($rule['after'], $this->objects[$holder->id] ?? $holder, $holder->controller, $holder->incarnation, $object->id, ['seat' => $was === null ? $object->owner : $object->controller, 'how' => []], 0, $was);
    }
}
