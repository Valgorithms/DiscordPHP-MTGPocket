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
 * Has another player, or each of them in turn order, do what a card says; see
 * {@see DoneByText}. Between two `acting` steps, `you` is that player, for
 * whatever they are asked and whatever is counted; after them it is the
 * controller of the spell or ability again.
 *
 * @since 0.8.0
 */
trait DoneBy
{
    /**
     * @param array       $item
     * @param array       $effect
     * @param string|null $target
     * @param GameObject  $source
     *
     * @return array<int, array{0: array, 1: string|null}>
     */
    private function doneBySteps(array $item, array $effect, ?string $target, GameObject $source): array
    {
        $controller = $item['controller'];
        $seats = match (true) {
            isset($effect['player']) => [(int) $effect['player']],
            $effect['you'] ?? false => [$controller],
            isset($effect['each']) => array_filter($this->turnOrderSeats(), fn (int $seat) => $effect['each'] !== 'opponent' || $seat !== $controller),
            // Whoever controls what the Aura is on.
            $effect['worn'] ?? false => array_filter([($this->objects[$source->attachedTo ?? -1] ?? null)?->controller], is_int(...)),
            $effect['owner'] ?? false => [$source->owner],
            isset($effect['besides']) => array_filter($this->turnOrderSeats(), fn (int $seat) => $seat !== $source->enchantedPlayer),
            $effect['toEnchanted'] ?? false => array_filter([$source->enchantedPlayer], is_int(...)),
            // `Counter target spell. Its controller …`: with two players, whoever owns it.
            isset($effect['theirs']) => array_filter([$this->targetOwner($target)], is_int(...)),
            str_starts_with((string) $target, 'p:') => [(int) substr((string) $target, 2)],
            default => [],
        };
        // `Each player who controls a creature draws a card.`: who that is, before anyone does it.
        $seats = array_filter($seats, fn (int $seat) => ! isset($effect['who']) || $this->conditionMet($effect['who'], $source, $seat));
        // `Each player loses life equal to the number of cards they own exiled this way.`: whoever exiled them.
        $all = preg_match('/exile now \{[^}]*\bowned\b/', (string) json_encode($effect['does'])) === 1 ? ['all' => true] : [];
        // `… that don't share a creature type with the chosen creature they control`: chosen before.
        $all += preg_match('/\bdid,chosen,theirs\b/', (string) json_encode($effect['does'])) === 1 ? ['known' => true] : [];
        $steps = [];
        foreach ($seats as $seat) {
            if (! $this->players[$seat]->lost) {
                $steps = [...$steps, [['type' => 'acting', 'seat' => $seat] + $all, null], ...$this->stepsFor($effect['does'], null)];
            }
        }

        return $steps === [] ? [] : [...$steps, [['type' => 'acting', 'seat' => $controller, 'since' => $this->happenedFirst], null]];
    }

    /**
     * From here on, this player is who does it. What they do `this way` is theirs alone.
     *
     * @param array $item
     * @param array $effect
     *
     * @return array The item, controlled by them.
     */
    private function acting(array $item, array $effect): array
    {
        $this->doer = $effect['seat'];
        $this->happenedFirst = $effect['since'] ?? (isset($effect['known']) ? $this->happenedFirst : count($this->happened));
        // `Each player exiles all cards from their hand, then draws that many cards.`: as many as they exiled; afterwards it is all of them again.
        $apart = [...$item['apart'] ?? [], ...$this->exiledNow];
        $all = isset($effect['since']) || isset($effect['all']);
        $this->exiledNow = $all ? $apart : [];

        return ['controller' => $effect['seat'], 'by' => $item['by'] ?? $item['controller'], 'apart' => $all ? [] : $apart] + $item;
    }
}
