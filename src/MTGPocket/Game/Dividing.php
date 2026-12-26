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
 * Damage and counters that a player divides among targets (rule 601.2d).
 *
 * As a spell or ability is put on the stack, with its targets, its
 * controller says how much each of them gets, one after the other and at
 * least 1. That is kept on it as `shares`, one for each place there is for a
 * target; what a target would have got that is illegal later is lost.
 *
 * @since 0.8.0
 */
trait Dividing
{
    /** The last thing put on the stack that was looked at. */
    private int $dividedUpTo = 0;

    /**
     * Has the controller of something on the stack divide what it divides.
     *
     * @return bool Whether someone must choose now.
     */
    private function askToDivide(): bool
    {
        foreach ($this->stack as $at => $item) {
            if ($item['id'] <= $this->dividedUpTo) {
                continue;
            }
            $this->dividedUpTo = $item['id'];
            // A copy is divided as the original is (rule 707.10).
            $parts = isset($item['shares']) ? [] : array_values(array_filter($this->effectsOnStack($item), fn (array $effect) => $effect['type'] === 'divided'));
            if ($parts === []) {
                continue;
            }
            $source = $this->objects[$item['object']];
            $total = (int) $this->settled(self::knowingX($parts[0], (int) $item['x']), $source, $item['controller'], null, (int) $item['incarnation'])['total'];
            $among = $this->dividedAmong($item);
            if (isset($parts[0]['whole']) && $this->conditionMet($parts[0]['whole'], $source, $item['controller'])) {
                $shares = array_fill(0, count($among), $total);
            } elseif ($parts[0]['evenly'] ?? false) {
                $shares = array_fill(0, count($among), $among === [] ? 0 : intdiv($total, count($among)));
            } else {
                // Each gets at least 1, so there may be more of them than there is to divide.
                $shares = $among === [] ? [] : self::onlyShares($total, count($among));
            }
            $this->stack[$at]['shares'] = $shares ?? [];
            if ($shares === null) {
                $this->askForShare($this->stack[$at], $total);

                return true;
            }
        }

        return false;
    }

    /** @return int[]|null What each gets when there is nothing to choose: all of it for one, or 1 each. */
    private static function onlyShares(int $left, int $targets): ?array
    {
        return match (true) {
            $targets === 1 => [$left],
            $left <= $targets => array_fill(0, max(0, $left), 1),
            default => null,
        };
    }

    /**
     * The targets among which something on the stack is divided.
     *
     * @return string[]
     */
    private function dividedAmong(array $item): array
    {
        $aimed = array_values(array_filter($this->effectsOnStack($item), fn (array $effect) => isset($effect['target'])));

        return array_values(array_filter($item['targets'], fn (string $target, int $slot) => $target !== '-' && ($aimed[$slot]['type'] ?? '') === 'divided', ARRAY_FILTER_USE_BOTH));
    }

    /** Asks for the share of the next target, which leaves at least 1 for each after it. */
    private function askForShare(array $item, int $left): void
    {
        $among = $this->dividedAmong($item);
        $next = count($item['shares'] ?? []);
        $after = count($among) - $next - 1;
        $this->askForWord($item['controller'], $this->objects[$item['object']], 'share', array_map('strval', range(1, $left - $after)), null);
        $this->pendingChoice += ['item' => $item['id'], 'aim' => $among[$next], 'left' => $left];
    }

    /**
     * Keeps the share that was chosen, and asks for the next. The last target gets what is left.
     *
     * @param array $choice
     * @param int   $share
     *
     * @return void
     */
    private function shareChosen(array $choice, int $share): void
    {
        foreach ($this->stack as $at => $item) {
            if ($item['id'] !== $choice['item']) {
                continue;
            }
            $left = $choice['left'] - $share;
            $this->stack[$at]['shares'][] = $share;
            $rest = self::onlyShares($left, count($this->dividedAmong($item)) - count($this->stack[$at]['shares']));
            if ($rest === null) {
                $this->askForShare($this->stack[$at], $left);
            } else {
                array_push($this->stack[$at]['shares'], ...$rest);
            }
        }
    }

    /**
     * What a step that divides comes to, for the targets that are still legal.
     *
     * @param array<int, array{0: array, 1: string|null}> $group The effects `divided`, one after the other, and their targets.
     * @param array                                       $item
     *
     * @return array<int, array{0: string, 1: int}> Each target and its share.
     */
    private function sharesOf(array $group, array $item): array
    {
        $group = array_values(array_filter($group, fn (array $step) => $step[1] !== null && $step[1] !== '-'));
        $chosen = isset($item['shares']) ? array_combine(array_slice($among = $this->dividedAmong($item), 0, count($item['shares'])), array_slice($item['shares'], 0, count($among))) : null;
        $shares = [];
        foreach ($group as $n => [$effect, $target]) {
            // A game saved before there was a choice: evenly, the rest to the first.
            $share = $chosen === null ? intdiv((int) $effect['total'], count($group)) + ($n === 0 ? (int) $effect['total'] % count($group) : 0) : $chosen[$target] ?? 0;
            if ($share > 0) {
                $shares[] = [$target, $share];
            }
        }

        return $shares;
    }

    /** @throws GameException When a saved choice of a share is about nothing on the stack. */
    private function assertSavedShare(array $choice): void
    {
        $item = array_values(array_filter($this->stack, fn (array $item) => $item['id'] === ($choice['item'] ?? null)))[0] ?? null;
        if ($item === null || $item['controller'] !== $choice['seat'] || ! is_int($choice['left'] ?? null) || $choice['left'] < 2
            || ($this->dividedAmong($item)[count($item['shares'] ?? [])] ?? null) !== ($choice['aim'] ?? null) || array_filter($choice['options'], fn (string $n) => ! ctype_digit($n) || (int) $n < 1 || (int) $n >= $choice['left']) !== []) {
            throw new GameException('Invalid saved choice of a share.');
        }
    }
}
