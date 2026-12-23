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

namespace MTGPocket\Tests\Game;

use MTGPocket\Game\GameObject;

/** Libraries whose cards a test knows. */
trait TopOfLibrary
{
    private function emptyLibraries(): void
    {
        foreach ($this->game->players as $player) {
            foreach ($player->library as $id) {
                $this->game->objects[$id]->moveTo(GameObject::GONE);
            }
            $player->library = [];
        }
    }

    /**
     * Makes these the top cards of a library, the first one on top.
     *
     * @param string $kinds Letters: L a land, C a creature that costs 2, B a creature that costs 5, A an artifact, S a sorcery.
     *
     * @return int[]
     */
    private function top(string $kinds, int $seat = 0): array
    {
        $types = ['L' => ['Basic Land — Forest', []], 'C' => ['Creature — Elf', ['manaCost' => '{1}{G}', 'manaValue' => 2.0]], 'B' => ['Creature — Ox', ['manaCost' => '{5}', 'manaValue' => 5.0]], 'A' => ['Artifact', ['manaCost' => '{3}', 'manaValue' => 3.0]], 'S' => ['Sorcery', ['manaCost' => '{4}', 'manaValue' => 4.0]]];
        $ids = [];
        foreach (array_reverse(str_split($kinds)) as $kind) {
            [$type, $more] = $types[$kind];
            $ids[] = $this->made($seat, $type, '', $more, GameObject::LIBRARY);
        }

        return array_reverse($ids);
    }

    private function take(int ...$ids): void
    {
        $this->restore();
        $this->game->take($this->game->choiceAwaiting()['seat'], $ids);
        $this->settle();
    }

    /** @return string[] */
    private function zones(array $ids): array
    {
        return array_map($this->zone(...), $ids);
    }

    /** @return int[] A library, its top card first. */
    private function library(int $seat = 0): array
    {
        return array_reverse($this->game->players[$seat]->library);
    }
}
