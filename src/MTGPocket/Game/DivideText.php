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
 * What {@see TextParser} reads as divided among several targets: `CARDNAME
 * deals 5 damage divided as you choose among any number of target creatures`,
 * `distribute three +1/+1 counters among one, two, or three target creatures`.
 *
 * It is one effect `divided` for each target there can be, with the `total`
 * of all of them. With `gives` it is not damage but that effect, with each
 * one's share as its amount. {@see Dividing} asks who gets how much.
 *
 * @since 0.8.0
 */
trait DivideText
{
    /** The most targets of `any number of targets`. */
    private const int MOST_SHARES = 6;

    /**
     * What is divided under a condition: another amount, or not divided at all.
     * `If X is 6 or more, CARDNAME deals twice X damage divided as you choose among them instead.`
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return bool Whether it was about what came before.
     */
    private static function dividedInstead(string $sentence, array &$effects): bool
    {
        $them = '(?:them|those (?:creatures|permanents|permanents and\/or players))';
        if (array_filter($effects, fn (array $effect) => $effect['type'] !== 'divided') !== []
            || ! preg_match("/^If (?<if>[^,]+), (?:(?:CARDNAME|it) deals (?<n>twice X|\\w+) damage divided as you choose among {$them} instead|instead (?:CARDNAME|it) deals (?<whole>\\d+) damage to each of {$them})$/", $sentence, $m)
            || ($if = self::condition($m['if'])) === null) {
            return false;
        }
        $total = $effects[0]['total'];
        $before = $total === '#X' ? $effects[0]['xIs'] : (string) $total;
        if (($m['whole'] ?? '') !== '') {
            // Not divided: each gets all of it.
            if ($m['whole'] !== $before) {
                return false;
            }
            $change = ['whole' => $if];
        } else {
            $change = ['total' => '#X', 'xIs' => (['twice X' => '2 * x', 'X' => 'x'][$m['n']] ?? $m['n'])." when {$if} else {$before}"];
        }
        // `any number of targets` were as many as there was damage; now there can be more of it.
        if ($m['n'] === 'X' && count($effects) === $total && $total > 1 && str_starts_with($effects[0]['target'], '?')) {
            $effects = [['distinctTargets' => self::MOST_SHARES] + $effects[0], ...array_fill(0, self::MOST_SHARES - 1, array_diff_key($effects[0], ['distinctTargets' => true]))];
        }
        $effects = array_map(fn (array $effect) => $change + $effect, $effects);

        return true;
    }

    /**
     * @param string $sentence Without its period.
     *
     * @return array[]|null
     */
    private static function dividedEffects(string $sentence): ?array
    {
        // `Distribute …, then you gain life …`: what follows is about none of them.
        if (preg_match('/^(.+? among .+), then ((?!.*\b(?:targets?|them|those|that)\b).+)$/', $sentence, $m)) {
            $divided = self::dividedEffects($m[1]);
            $then = $divided === null ? null : self::sentenceEffects(ucfirst($m[2]));

            return $then === null ? null : [...$divided, ...$then];
        }
        // `Distribute X +1/+1 counters among any number of creatures you control`: without targets, one after another as it resolves.
        if (preg_match('/^distribute (?<n>\w+) (?<kind>\+1\/\+1|-1\/-1|[a-z]+) counters? among any number of (?<what>(?!other target|target)[^,.]+)$/i', $sentence, $m)) {
            $among = self::whichPermanents(str_replace(' and/or ', ' or ', $m['what'])) ?? self::whichPermanents((string) ObjectText::singular($m['what']));

            return ! is_int($n = self::amount($m['n'])) || $among === null ? null : [['type' => 'counters', 'amount' => 1] + ($m['kind'] === '+1/+1' ? [] : ['kind' => $m['kind']]) + ['among' => $among, 'several' => $n, 'must' => true, 'again' => true]];
        }
        $among = 'among (?:(?<many>any number of|one or two|one, two, or three|up to \w+|\w+) )(?<what>(?:other )?target.*)';
        if (preg_match("/^(?:CARDNAME|it) deals? (?<n>\\w+) damage divided (?<how>as you choose|evenly, rounded down,) {$among}$/i", $sentence, $m)) {
            $gives = [];
        } elseif (preg_match("/^(?<may>you may )?distribute (?<n>\\w+) (?<kind>\\+1\\/\\+1|-1\\/-1|[a-z]+) counters? {$among}$/i", $sentence, $m)) {
            $gives = ['gives' => ['type' => 'counters', 'kind' => $m['kind']]];
        } elseif (preg_match('/^prevent the next (?<n>\w+) damage that would be dealt this turn to (?<many>any number of) (?<what>(?:other )?target.*), (?<how>divided as you choose)$/i', $sentence, $m)) {
            $gives = ['gives' => ['type' => 'prevent']];
        } else {
            return null;
        }
        $total = self::amount($m['n']);
        // Nothing may follow the description: `…, then you gain life …` is a sentence of its own.
        $reads = fn (string $what): ?string => array_column($found = self::sentenceEffects("Destroy up to two {$what}") ?? [], 'type') === ['destroy', 'destroy'] ? $found[0]['target'] ?? null : null;
        $target = $m['what'] === 'targets' ? 'any' : $reads($m['what']) ?? $reads(str_replace(' and/or ', ' or ', $m['what']));
        if (! is_int($total) || $total < 1 || $target === null) {
            return null;
        }
        // How many must be chosen, and how many can be.
        [$least, $most] = match ($many = strtolower($m['many'])) {
            'any number of' => [0, self::MOST_SHARES],
            'one or two' => [1, 2],
            'one, two, or three' => [1, 3],
            default => str_starts_with($many, 'up to ') ? [0, self::amount(substr($many, 6))] : [self::amount($many), self::amount($many)],
        };
        if (! is_int($most) || $most < 1) {
            return null;
        }
        // `You may distribute …` among any number of them: none is one of them.
        if (($m['may'] ?? '') !== '' && $least > 0) {
            return null;
        }
        $most = min($most, max($least, $total));
        $target = ltrim($target, '?');
        $part = ['type' => 'divided', 'total' => $total] + $gives + (str_starts_with($m['how'] ?? '', 'evenly') ? ['evenly' => true] : []);

        return array_map(fn (int $i) => ($i === 0 && $most > 1 ? ['distinctTargets' => $most] : []) + $part + ['target' => ($i < $least ? '' : '?').$target], range(0, $most - 1));
    }
}
