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
 * Suspends cards, and does what follows when the last time counter comes off
 * something (rules 702.62 and 702.63); see {@see SuspendText}.
 *
 * A suspended card is one in exile with `exiledBy` `suspend`. Its last time
 * counter comes off in its owner's upkeep, when they may cast it as long as
 * that step lasts, or by an effect: then a trigger offers it to them.
 *
 * @since 0.20.0
 */
trait Suspending
{
    /** Whether a card is in exile with time counters on it, waiting to be cast. */
    private function isSuspended(GameObject $object): bool
    {
        return $object->zone === GameObject::EXILE && $object->exiledBy === 'suspend' && $object->counter('time') > 0;
    }

    /** Whether everyone can see what a card in exile is. */
    private static function isFaceUp(GameObject $object): bool
    {
        return ! in_array($object->exiledBy, ['face down', 'foretell', 'hideaway'], true);
    }

    /** `suspend`: exiles something, unless it is there already, with time counters on it. */
    private function effectSuspend(EffectContext $fx): void
    {
        $cards = match (true) {
            isset($fx->effect['of']) => $this->exiledCards($fx->effect['of'], $fx->source, $fx->controller, $fx->sourceIncarnation),
            // A spell that has left the stack already does nothing.
            $fx->effect['itself'] ?? false => $fx->source->zone === GameObject::STACK ? [$fx->source] : [],
            isset($fx->effect['stack']) => [$this->fromTheStack("s:{$fx->effect['stack']}", GameObject::EXILE)],
            str_starts_with((string) $fx->target, 's:') => [$this->fromTheStack((string) $fx->target, GameObject::EXILE)],
            default => [$fx->affected],
        };
        foreach (array_filter($cards) as $card) {
            if ($card->zone !== GameObject::EXILE) {
                $this->moveTo($card, GameObject::EXILE);
            }
            $this->suspendInExile($card, $fx->amount);
        }
    }

    /** A card in exile gets time counters and is suspended; a token or a copy of a spell is gone. */
    private function suspendInExile(GameObject $card, int $n): void
    {
        if ($card->zone !== GameObject::EXILE || $n <= 0) {
            return;
        }
        $card->exiledBy = 'suspend';
        $card->exiledOn = $this->turn;
        $card->addCounters('time', $n);
        $this->log("{$card->name()} is suspended with {$card->counter('time')} time counter".($card->counter('time') === 1 ? '' : 's').'.');
    }

    /**
     * After time counters were taken off something other than by its own upkeep.
     *
     * @param GameObject $object
     */
    private function timeRunsOut(GameObject $object): void
    {
        if ($object->zone === GameObject::EXILE && $object->exiledBy === 'suspend') {
            $this->countsDown($object);
            if ($object->counter('time') === 0) {
                $object->exiledBy = 'suspended';
                $object->exiledOn = $this->turn;
                $this->log("The last time counter is removed from {$object->name()}.");
                $this->ownEnd($object, $object->owner, ['type' => 'may_play', 'itself' => true, 'lasts' => 'now', 'cast' => true, 'free' => true, 'hasty' => true], 'suspend');
            }
        } elseif ($object->zone === GameObject::BATTLEFIELD && $object->counter('time') === 0 && preg_grep('/^vanishing \d/', $this->keywords($object)) !== []) {
            $this->ownEnd($object, $object->controller, ['type' => 'sacrifice', 'self' => true], 'vanishing');
        }
    }

    /** `When the last time counter is removed from CARDNAME, …`: goes on the stack like any other trigger. */
    private function ownEnd(GameObject $object, int $seat, array $effect, string $by): void
    {
        $this->pendingTriggers[] = ['source' => $object->id, 'incarnation' => $object->incarnation, 'controller' => $seat, 'effects' => [$effect], 'kinds' => [],
            'label' => "{$object->name()}'s {$by}", 'text' => "The last time counter was removed from {$object->name()}."];
    }

    /**
     * What an ability does to the card it is of, while that card is suspended.
     *
     * @param array[] $effects
     * @param int     $incarnation
     *
     * @return array[]
     */
    private static function doneInExile(array $effects, int $incarnation): array
    {
        return array_map(function (array $effect) use ($incarnation): array {
            foreach (['then', 'else', 'done'] as $after) {
                if (is_array($effect[$after] ?? null) && array_is_list($effect[$after])) {
                    $effect[$after] = self::doneInExile($effect[$after], $incarnation);
                }
            }

            return ($effect['self'] ?? false) ? ['graveyardSelf' => $incarnation] + $effect : $effect;
        }, $effects);
    }
}
