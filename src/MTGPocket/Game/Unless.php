<?php

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

declare(strict_types=1);

namespace MTGPocket\Game;

/**
 * Asks players what they do about an effect that happens unless they pay,
 * read by {@see UnlessText}. Each way to pay is an `optional_cost` whose
 * `payer` is that player: declining it asks for the next way, then for what
 * another player does, and at last lets it happen. Who controls the spell or
 * ability does not change, so what happens is still done by its controller.
 *
 * @since 0.8.0
 */
trait Unless
{
    /**
     * The steps an `unless` effect comes to.
     *
     * @param array       $item
     * @param array       $effect
     * @param string|null $target
     * @param GameObject  $source
     *
     * @return array<int, array{0: array, 1: string|null}>
     */
    private function unlessSteps(array $item, array $effect, ?string $target, GameObject $source): array
    {
        $controller = $item['controller'];
        if (isset($effect['rounds'])) {
            // `for each blight counter on it, …`: asked that often.
            $rounds = min(self::MOST_X, max(0, $this->quantity($effect['rounds'], $source, $controller, $item['incarnation'] ?? null, $target)));

            return array_merge([], ...array_fill(0, $rounds, $this->unlessSteps($item, array_diff_key($effect, ['rounds' => true]), $target, $source)));
        }
        $effect = $this->settled($effect, $source, $controller, $target, $item['incarnation'] ?? null);
        // Players in turn order, the active player first (rule 101.4).
        $order = array_values(array_filter(
            array_map(fn (int $after) => ($this->active + $after) % count($this->players), array_keys($this->players)),
            fn (int $seat) => ! $this->players[$seat]->lost && (($effect['each'] ?? $effect['any'] ?? 'player') !== 'opponent' || $seat !== $controller)
                // `Each player who controlled a land destroyed this way may …`
                && (! isset($effect['who']) || $this->conditionMet($effect['who'], $source, $seat))
        ));
        if (isset($effect['over'])) {
            $about = [];
            foreach ($order as $seat) {
                foreach ($this->unlessOver($effect['over'], $controller, $source) as [$one, $whose]) {
                    if ($whose === $seat) {
                        $about[] = $this->unlessOneOf(isset($effect['any']) ? $order : [$seat], $effect, $one, (int) $item['x']);
                    }
                }
            }

            return array_merge([], ...$about);
        }
        if (isset($effect['any'])) {
            return $this->unlessOneOf($order, $effect, $target, (int) $item['x']);
        }
        if (isset($effect['each'])) {
            return array_merge([], ...array_map(fn (int $seat) => $this->unlessOneOf([$seat], $effect, "p:{$seat}", (int) $item['x']), $order));
        }
        $seat = match (true) {
            isset($effect['player']) => (int) $effect['player'],
            $effect['toEnchanted'] ?? false => $source->enchantedPlayer,
            $target === null => null,
            str_starts_with($target, 'p:') => (int) substr($target, 2),
            default => $this->statistic('seat', $this->objectOf($target)),
        };

        return $seat === null ? [] : $this->unlessOneOf([$seat], $effect, isset($effect['whose']) ? $target : "p:{$seat}", (int) $item['x']);
    }

    /**
     * What `for each creature`, `for each spell your opponents control` is
     * about, and who controls it.
     *
     * @param string     $what
     * @param int        $controller
     * @param GameObject $source
     *
     * @return array<int, array{0: string, 1: int}>
     */
    private function unlessOver(string $what, int $controller, GameObject $source): array
    {
        if (preg_match('/^(?:spell|onstack)\{/', $what)) {
            return array_map(fn (array $item) => ["s:{$item['id']}", $item['controller']], array_values(array_filter($this->stack, fn (array $item) => $this->fitsOnStack($item, $what, $controller, $source))));
        }

        return array_map(fn (GameObject $object) => ["o:{$object->id}:{$object->incarnation}", $object->controller], array_values(array_filter($this->permanents(), fn (GameObject $object) => $this->objectFits($object, $what, null, $source))));
    }

    /**
     * One question for each way each of these players has to pay; the first who does is enough.
     *
     * @param int[]       $seats
     * @param array       $effect
     * @param string|null $aim
     * @param int         $x
     *
     * @return array<int, array{0: array, 1: string|null}>
     */
    private function unlessOneOf(array $seats, array $effect, ?string $aim, int $x): array
    {
        // What is about the player who was asked, by itself or in what it leads to.
        $about = fn (array $effects, int $seat): array => array_map(fn (array $done) => isset($done['thatPlayer']) ? ['player' => $seat] + $done : $done, $effects);
        $then = count($seats) === 1 ? $about($effect['else'], $seats[0]) : $effect['else'];
        foreach (array_reverse($seats) as $seat) {
            foreach (array_reverse($effect['ways']) as $way) {
                $then = [[
                    'type' => 'optional_cost', 'payer' => $seat, 'sameTarget' => true, 'text' => "You may {$way['text']}. {$effect['text']}",
                    'mana' => str_replace('{X}', "{{$x}}", $way['mana']), 'items' => array_map(fn (array $item) => $item['n'] === 'X' ? ['n' => $x, 'text' => str_replace('X', (string) $x, $item['text'])] + $item : $item, $way['items']),
                    ...array_intersect_key($way, ['waterbend' => true]),
                    'then' => [...array_map(fn (array $done) => isset($done['yourself']) ? $done : ['player' => $seat] + $done, $way['then'] ?? []), ...$about([...$way['done'] ?? [], ...$effect['paid'] ?? []], $seat)], 'else' => $then,
                ]];
            }
        }

        return $this->stepsFor($then, $aim);
    }
}
