<?php

declare(strict_types=1);

/*
 * This file is a part of the MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Repeats a process, as {@see RepeatText} read it.
 *
 * The process is every step up to the one that says to repeat it, with the
 * targets it had. It is kept with what resolves, so that it can wait for a
 * player and be saved. What was done `this way` is only what was done this
 * time, from the step `round` on; what comes after the process (`for each card
 * put into your hand this way`) counts all of it.
 *
 * @since 0.14.0
 */
trait Repeating
{
    /**
     * What resolves, with the process it may repeat.
     *
     * @param array                                     $item
     * @param array<int, array{0: array, 1: string|null}> $steps
     *
     * @return array{0: array, 1: array<int, array{0: array, 1: string|null}>} The item and its steps.
     */
    private function withProcess(array $item, array $steps): array
    {
        foreach ($steps as $i => [$effect]) {
            if (! str_contains((string) json_encode($effect), '"type":"repeat"')) {
                continue;
            }
            // `Choose a creature …. Create a token that's a copy of it. Repeat this process once.`: the choice too.
            if ($effect['type'] === 'each_done' && isset($effect['effects'][array_key_last($effect['effects'])]['again'])) {
                $repeats = array_pop($effect['effects']);
                array_splice($steps, $i, 1, [[$effect, $steps[$i][1]], [$repeats, null]]);
                $i++;
            }
            $process = array_slice($steps, 0, $i);
            // `Repeat the following process X times.`: the first is one of them.
            if (isset($effect['inAll'])) {
                return [$item, [...array_merge([], ...array_fill(0, max(0, (int) $item['x']), $process)), ...array_slice($steps, $i + 1)]];
            }

            return [['process' => [...$process, $steps[$i]]] + $item, $steps];
        }

        return [$item, $steps];
    }

    /**
     * What is done as a process is repeated.
     *
     * @param array $item
     * @param array $effect
     *
     * @return array<int, array{0: array, 1: string|null}> The steps to put before the rest.
     */
    private function repeatedSteps(array $item, array $effect): array
    {
        // What was done this way is so of all times together.
        if ($effect['whole'] ?? false) {
            return $item['process'] ?? [];
        }
        $process = [[['type' => 'round'], null], ...$item['process'] ?? []];
        $again = $effect['again'] ?? null;
        if ($again !== null) {
            // Without the step that says so.
            array_pop($process);
            $process = array_merge([], ...array_fill(0, $again === 'X' ? (int) $item['x'] : $again, $process));
        }

        return [...$process, [['type' => 'round', 'over' => true], null]];
    }

    /**
     * Where one more time begins, or the last is over; see {@see self::repeatedSteps()}.
     *
     * @param array $item
     * @param bool  $over
     *
     * @return array The item, with where what it does began.
     */
    private function nextRound(array $item, bool $over): array
    {
        if ($over) {
            [$this->happenedFirst, $exiled] = $item['round'] ?? [$this->happenedFirst, []];
            $this->exiledNow = [...$exiled, ...$this->exiledNow];

            return array_diff_key($item, ['round' => true]);
        }
        $item['round'] = [$item['round'][0] ?? $this->happenedFirst, [...$item['round'][1] ?? [], ...$this->exiledNow]];
        [$this->happenedFirst, $this->exiledNow] = [count($this->happened), []];

        return $item;
    }
}
