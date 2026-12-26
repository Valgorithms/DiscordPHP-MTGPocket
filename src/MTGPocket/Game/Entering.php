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

use MTGPocket\Game\Effects\EffectContext;

/**
 * What is done as a permanent enters, before it is there; read by
 * {@see EnteringText}.
 *
 * The entry waits in {@see Game::$pendingEntries} while the steps for it are
 * done like any others, so they can ask a player anything. They write what it
 * enters with into its `entryState`, and the last of them, `enter`, has it enter.
 *
 * @since 0.8.0
 */
trait Entering
{
    /**
     * What is done as a card enters that waits to, others' rules included.
     *
     * @param CardDefinition $card       What it enters as.
     * @param int            $controller
     * @param array          $entryState
     *
     * @return array[] Nothing once that is done.
     */
    private function asItEnters(CardDefinition $card, int $controller, array $entryState): array
    {
        if (isset($entryState['since'])) {
            return [];
        }
        $effects = $card->asEnters;
        // `Nontoken creatures you control have riot.`: as it would be on the battlefield (rule 614.12).
        foreach ($card->isCreature() ? $this->standing('has riot') : [] as [$ruler, $which]) {
            if ($ruler->controller === $controller && Selector::fits(Selector::described($which), fn (string $term): bool => in_array($term, ['you', 'other'], true) || Selector::cardTerm($card, $term))) {
                $effects[] = ['type' => 'riot'];
            }
        }

        return [...$effects, ...array_fill(0, $entryState['riot'] ?? 0, ['type' => 'riot'])];
    }

    /** Has it done for the first entry that waits, and then has that one enter. */
    private function beforeEntering(GameObject $object, array $effects): void
    {
        $entry = $this->pendingEntries[0];
        $this->pendingEntries[0]['entryState']['since'] = $this->happenedFirst;
        // `this way` is what is done for this one.
        $this->happenedFirst = count($this->happened);
        $this->followSteps([...$this->insteadSteps($object, $entry['controller'], $effects, $entry['x']), [['type' => 'enter'], null]]);
    }

    /** `enter`: what was to be done as it enters is done. */
    private function effectEnter(EffectContext $fx): void
    {
        $this->advanceEntries();
    }

    /** `keep_chosen`: the last object that was chosen, for the other abilities of what had it chosen; see {@see GameObject::$picked}. */
    private function effectKeepChosen(EffectContext $fx): void
    {
        $chosen = $this->done('chosen', '{any}', $fx->controller);
        $picked = $chosen === [] ? null : end($chosen)->id.':'.end($chosen)->incarnation;
        if (($this->pendingEntries[0]['object'] ?? null) === $fx->source->id) {
            $this->pendingEntries[0]['entryState']['picked'] = $picked;
        } elseif (($fx->sourceIncarnation ?? $fx->source->incarnation) === $fx->source->incarnation) {
            $fx->source->picked = $picked;
        }
    }

    /**
     * The id of what was chosen for an object, as long as it is still that
     * one, or has just left the battlefield.
     *
     * @param string|null $picked As in {@see GameObject::$picked}.
     *
     * @return int -1 when there is none.
     */
    private function pickedNow(?string $picked): int
    {
        [$id, $incarnation] = array_map('intval', explode(':', $picked ?? '-1:0'));
        $object = $this->objects[$id] ?? null;

        return $object !== null && ($object->incarnation === $incarnation || $object->incarnation === $incarnation + 1 && $object->zone !== GameObject::BATTLEFIELD) ? $id : -1;
    }

    /** `as_enters`: `It enters with twice that many +1/+1 counters on it.`, `… it enters tapped.` */
    private function effectAsEnters(EffectContext $fx): void
    {
        if (isset($fx->effect['word'])) {
            $this->pendingEntries[0]['entryState']['chosen'] = $fx->effect['word'];

            return;
        }
        if ($fx->effect['tapped'] ?? false) {
            $this->pendingEntries[0]['entryState']['tapped'] = true;

            return;
        }
        $this->entersWith($fx->effect['kind'] ?? '+1/+1', $fx->amount);
    }

    /** Writes down counters that the entry that waits first enters with. */
    private function entersWith(string $kind, int $n): void
    {
        if ($n > 0 && $this->pendingEntries !== []) {
            $this->pendingEntries[0]['entryState']['counters'][$kind] = ($this->pendingEntries[0]['entryState']['counters'][$kind] ?? 0) + $n;
        }
    }

    /** `riot` (rule 702.136): `This creature enters with your choice of a +1/+1 counter or haste.` */
    private function effectRiot(EffectContext $fx): void
    {
        $said = $fx->effect['said'] ?? null;
        if ($said === null) {
            $this->askForWord($fx->controller, $fx->source, 'riot', ['counter', 'haste'], $fx->effect);
        } elseif ($said === 'counter') {
            $this->entersWith('+1/+1', 1);
        } else {
            $this->pendingEntries[0]['entryState']['gains'][] = 'haste';
        }
    }

    /** `unleash` (rule 702.98): `You may have this creature enter with a +1/+1 counter on it.` */
    private function effectUnleash(EffectContext $fx): void
    {
        $said = $fx->effect['said'] ?? null;
        if ($said === null) {
            $this->askForWord($fx->controller, $fx->source, 'unleash', ['counter', 'no'], $fx->effect);
        } elseif ($said === 'counter') {
            $this->entersWith('+1/+1', 1);
        }
    }

    /**
     * How many permanents of a kind something devoured as it entered, or
     * devours while it waits to enter.
     *
     * @param GameObject $object
     * @param string     $kind   A selector in braces.
     *
     * @return int
     */
    private function devouredBy(GameObject $object, string $kind): int
    {
        $entry = $this->pendingEntries[0] ?? null;
        $cards = $entry !== null && $entry['object'] === $object->id ? $entry['entryState']['devoured'] ?? [] : $object->devoured;

        return count(array_filter($cards, fn (int $id) => $this->matchesFilter($this->objects[$id]->printed(), substr($kind, 1, -1))));
    }
}
