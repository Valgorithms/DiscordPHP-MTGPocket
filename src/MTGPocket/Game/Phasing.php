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
 * Phasing (rule 702.26). A phased-out permanent is treated as though it did
 * not exist: it has the made-up zone `phased` and is not among the permanents,
 * so nothing that looks for permanents finds it. It keeps all it was, and no
 * ability sees it leave or enter. What is attached to it goes and comes back
 * with it. It phases in as its controller's next untap step begins.
 *
 * @since 0.8.0
 */
trait Phasing
{
    /** @var int[] The permanents that are phased out. */
    private array $phasedOut = [];

    /**
     * The permanents of a player, or of all of them, that are phased out.
     *
     * @param int|null $controller
     *
     * @return GameObject[]
     */
    public function phasedOut(?int $controller = null): array
    {
        return array_values(array_filter(
            array_map(fn (int $id) => $this->objects[$id], $this->phasedOut),
            fn (GameObject $object) => $controller === null || $object->controller === $controller,
        ));
    }

    /** @return int[] Everything on the battlefield, phased out or not: for what wears off all the same (rule 514.2). */
    private function phasedToo(): array
    {
        return [...$this->battlefield, ...$this->phasedOut];
    }

    /**
     * Permanents phase out, all at once.
     *
     * @param GameObject[] $objects
     * @param int          $by      Whose effect it is.
     * @param array|null   $until   What keeps them from phasing in as usual; see {@see phasingWaits()}.
     *
     * @return void
     */
    private function phaseOut(array $objects, int $by, ?array $until = null): void
    {
        $going = [];
        foreach ($objects as $object) {
            if ($object->zone === GameObject::BATTLEFIELD && ! $this->hasKeyword($object, "can't phase out")) {
                $going[$object->id] = $object;
            }
        }
        if ($going === []) {
            return;
        }
        // What is attached to one of them goes with it, even if it would phase out itself (rule 702.26h).
        $hosts = [];
        do {
            $before = count($hosts);
            foreach ($this->permanents() as $object) {
                if ($object->attachedTo !== null && ! isset($hosts[$object->id]) && (isset($going[$object->attachedTo]) || isset($hosts[$object->attachedTo]))) {
                    $hosts[$object->id] = $object->attachedTo;
                }
            }
        } while (count($hosts) > $before);
        $all = $going + array_map(fn (int $id) => $this->objects[$id], array_combine(array_keys($hosts), array_keys($hosts)));
        // Its own abilities still see it go (rule 702.26c).
        foreach ($all as $object) {
            $this->tell('one:faded', $object->controller, $object);
        }
        foreach ($all as $object) {
            $this->happens('faded', $by, $object);
            $this->removeFromCombat($object);
            if (($pair = $this->objects[$object->pairedWith ?? -1] ?? null) !== null) {
                $pair->pairedWith = $object->pairedWith = null;
            }
            $host = $hosts[$object->id] ?? null;
            $object->phased = ['seat' => $object->controller, 'host' => $host, 'worn' => $this->objects[$object->attachedTo ?? -1]->incarnation ?? null]
                + ($until === null || $host !== null ? [] : $until);
            $object->zone = GameObject::PHASED;
        }
        $this->battlefield = array_values(array_diff($this->battlefield, array_keys($all)));
        array_push($this->phasedOut, ...array_keys($all));
        $this->giveAbilities();
        $this->log(implode(', ', array_map(fn (GameObject $object) => $object->name(), $going)).(count($going) === 1 ? ' phases out.' : ' phase out.'));
    }

    /**
     * Permanents phase in, all at once, with what is attached to them.
     *
     * @param GameObject[] $objects
     *
     * @return void
     */
    private function phaseIn(array $objects): void
    {
        $back = array_column($objects, null, 'id');
        if ($back === []) {
            return;
        }
        do {
            $before = count($back);
            foreach ($this->phasedOut() as $object) {
                if (isset($back[$object->phased['host'] ?? -1])) {
                    $back[$object->id] ??= $object;
                }
            }
        } while (count($back) > $before);
        $this->phasedOut = array_values(array_diff($this->phasedOut, array_keys($back)));
        foreach ($back as $object) {
            $object->zone = GameObject::BATTLEFIELD;
            $this->battlefield[] = $object->id;
        }
        foreach ($back as $object) {
            // What it was attached to may be gone, or be another object by now (rule 702.26i).
            $host = $this->objects[$object->attachedTo ?? -1] ?? null;
            if ($host?->zone !== GameObject::BATTLEFIELD || $host->incarnation !== $object->phased['worn']) {
                $object->attachedTo = null;
            }
            $object->phased = null;
        }
        $this->updateControl();
        $this->giveAbilities();
        $this->log(implode(', ', array_map(fn (GameObject $object) => $object->name(), $back)).(count($back) === 1 ? ' phases in.' : ' phase in.'));
        foreach ($back as $object) {
            $this->tell('one:shimmered', $object->controller, $object);
        }
    }

    /** As the untap step begins (rule 502.1): what phased out under this player's control phases in, and at once what has phasing phases out. */
    private function phases(): void
    {
        $out = array_filter($this->permanents($this->active), fn (GameObject $object) => $this->hasKeyword($object, 'phasing'));
        $held = array_filter($this->rulers(), fn (GameObject $object) => $this->hasKeyword($object, "permanents can't phase in")) !== [];
        $in = $held ? [] : array_filter($this->phasedOut(), fn (GameObject $object) => $object->phased['host'] === null && $object->phased['seat'] === $this->active && ! $this->phasingWaits($object));
        $this->phaseIn($in);
        $this->phaseOut($out, $this->active);
    }

    /** Whether what it was phased out by keeps it from phasing in as usual. */
    private function phasingWaits(GameObject $object): bool
    {
        [$until, $by] = [$object->phased['until'] ?? null, $this->objects[$object->phased['by'][0] ?? -1] ?? null];
        $there = $by !== null && $by->incarnation === $object->phased['by'][1];

        return match ($until) {
            null => false,
            // It has not left while it is phased out itself.
            'leaves' => $there && in_array($by->zone, [GameObject::BATTLEFIELD, GameObject::PHASED], true),
            'controlled' => $there && $by->zone === GameObject::BATTLEFIELD && $by->controller === $object->phased['who'],
            'tapped' => $there && $by->zone === GameObject::BATTLEFIELD && $by->tapped,
            default => true,
        };
    }

    /** What was phased out until this left the battlefield phases in as it does. */
    private function phaseInWithout(GameObject $gone, int $incarnation): void
    {
        $this->phaseIn(array_filter($this->phasedOut(), fn (GameObject $object) => ($object->phased['until'] ?? null) === 'leaves' && $object->phased['by'] === [$gone->id, $incarnation]));
    }

    /** What ends with a turn while something is phased out. */
    private function cleanupPhasedOut(): void
    {
        foreach ($this->phasedOut() as $object) {
            // `Until the end of your next turn, they can't phase in.`
            if (($object->phased['until'] ?? null) === 'next turn' && $object->phased['who'] === $this->active && $object->phased['turn'] < $this->turn) {
                $object->phased['until'] = null;
            }
            // What was to happen to it at the end of this turn didn't find it, and won't be tried again.
            if (in_array($object->alt, ['dash', 'warp', 'temporary', 'end_exile'], true)) {
                $object->alt = null;
            }
        }
    }

    /** `phase_out`: `Target creature phases out.`, with `until` for when it may phase in. */
    private function effectPhaseOut(EffectContext $fx): void
    {
        $objects = isset($fx->effect['all'])
            ? $this->selected(Selector::group($fx->effect['all']), $fx->controller, $fx->source)
            : array_filter([$fx->affected]);
        $until = $fx->effect['until'] ?? null;
        if ($until === 'leaves' && $fx->source->zone !== GameObject::BATTLEFIELD) {
            return; // It has left already (rule 611.2b).
        }
        $this->phaseOut($objects, $fx->controller, $until === null ? null : ['until' => $until, 'by' => [$fx->source->id, $fx->source->incarnation], 'who' => $fx->controller, 'turn' => $this->turn]);
    }
}
