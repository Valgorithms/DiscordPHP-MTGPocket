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

namespace MTGPocket\Game\Mana;

/**
 * Pays a cost for the player, the way MTG Arena does: from floating mana
 * first, then by activating mana abilities of untapped permanents
 * (rule 601.2g, which lets a player activate mana abilities while paying).
 *
 * Colored and colorless symbols are matched to mana first (a bipartite
 * matching, so a dual land is saved for the color only it can make), then
 * generic mana takes what is left. Floating mana and the sources that can
 * make the fewest colors are spent first.
 *
 * @since 0.3.0
 */
final class ManaPayer
{
    /**
     * Finds how to pay.
     *
     * @param array{mana: array<string, int>, life: int}               $payment One of {@see ManaCost::payments()}.
     * @param ManaPool                                                 $pool
     * @param array<int, array{count: int, colors: string[], fixed?: string[][], same?: bool, snow?: bool, own?: int}> $sources Untapped mana sources by object id: each makes `count` mana of one of `colors` (all the same one when `same`), or one mana of each of `fixed`. With `snow` it can pay for {S}, or only the first `own` of it.
     *
     * @return array{pool: array<string, int>, snow: array<string, int>, symbols: array<string, int>, tap: int[], float: array<string, int>, made: array<int, string>, count: int}|null What to take from the pool, how much of that must be from snow sources, how much of it is not for generic mana, which sources to tap, the mana they make beyond the cost (it stays in the pool), the type each tapped source made and how much mana is spent. Null when it cannot be paid.
     */
    public static function plan(array $payment, ManaPool $pool, array $sources): ?array
    {
        // `Add three mana of any one color.`: each color in turn, all its mana that color.
        foreach ($sources as $id => $source) {
            if ($source['same'] ?? false) {
                foreach ($source['colors'] as $color) {
                    $plan = self::plan($payment, $pool, [$id => ['colors' => [$color], 'same' => false] + $source] + $sources);
                    if ($plan !== null) {
                        return $plan;
                    }
                }

                return null;
            }
        }
        // `This mana can't be spent to pay generic mana costs.`: first without it, so that nothing else is short of it.
        $strict = array_filter($sources, fn (array $source) => in_array('symbols', $source['only'] ?? [], true));
        if ($strict !== []) {
            $plan = self::plan($payment, $pool, array_diff_key($sources, $strict));
            if ($plan !== null) {
                return $plan;
            }
        }
        // Every mana that could be spent, floating mana first.
        $units = [];
        foreach (ManaCost::TYPES as $type) {
            for ($i = 0; $i < $pool->get($type); $i++) {
                $units[] = ['source' => null, 'colors' => [$type], 'snow' => $i < $pool->snow($type), 'strict' => $i < $pool->strict($type)];
            }
        }
        uasort($sources, fn (array $a, array $b) => [! in_array('symbols', $a['only'] ?? [], true), count($a['colors'])] <=> [! in_array('symbols', $b['only'] ?? [], true), count($b['colors'])]);
        foreach ($sources as $id => $source) {
            // A bounce land's `{W}{U}`: one mana of each, fixed.
            foreach (array_values($source['fixed'] ?? array_fill(0, $source['count'], $source['colors'])) as $nth => $colors) {
                $units[] = ['source' => $id, 'colors' => $colors, 'snow' => ($source['snow'] ?? false) && $nth < ($source['own'] ?? PHP_INT_MAX), 'strict' => isset($strict[$id])];
            }
        }

        $pips = [];
        foreach ($payment['mana'] as $type => $amount) {
            if ($type !== 'generic') {
                array_push($pips, ...array_fill(0, $amount, $type));
            }
        }
        $generic = $payment['mana']['generic'] ?? 0;
        if (count($pips) + $generic > count($units)) {
            return null;
        }

        // Kuhn's augmenting paths: pip => unit.
        $owner = [];
        foreach ($pips as $pip => $type) {
            $seen = [];
            if (! self::augment($pip, $pips, $units, $owner, $seen)) {
                return null;
            }
        }

        $used = [];
        foreach ($owner as $unit => $pip) {
            $used[$unit] = $pips[$pip] === ManaCost::SNOW ? $units[$unit]['colors'][0] : $pips[$pip];
        }
        // Generic mana: floating mana and what already-tapped sources make, then new sources.
        $tapped = [];
        foreach (array_keys($used) as $unit) {
            if ($units[$unit]['source'] !== null) {
                $tapped[$units[$unit]['source']] = true;
            }
        }
        foreach ([true, false] as $firstPass) {
            foreach ($units as $unit => $data) {
                if ($generic === 0) {
                    break 2;
                }
                $free = $data['source'] === null || isset($tapped[$data['source']]);
                if (! isset($used[$unit]) && ! $data['strict'] && (! $firstPass || $free)) {
                    $used[$unit] = $data['colors'][0];
                    if ($data['source'] !== null) {
                        $tapped[$data['source']] = true;
                    }
                    $generic--;
                }
            }
        }
        if ($generic > 0) {
            return null;
        }

        $fromPool = $snow = $symbols = [];
        $tap = [];
        $made = [];
        // The type of each mana spent; convoked creatures pay without making mana.
        $spent = '';
        $from = [];
        foreach ($used as $unit => $type) {
            $sourceId = $units[$unit]['source'];
            $spent .= ($sourceId !== null && ($sources[$sourceId]['convoke'] ?? false)) ? '' : $type;
            $from[] = $sourceId;
            if ($sourceId === null) {
                $fromPool[$type] = ($fromPool[$type] ?? 0) + 1;
                $symbols[$type] = ($symbols[$type] ?? 0) + (isset($owner[$unit]) ? 1 : 0);
                if (isset($owner[$unit]) && $pips[$owner[$unit]] === ManaCost::SNOW) {
                    $snow[$type] = ($snow[$type] ?? 0) + 1;
                }
            } else {
                $tap[$units[$unit]['source']] = true;
                $made[$units[$unit]['source']] ??= $type;
            }
        }

        // A tapped source makes all its mana; what the cost does not use floats.
        $float = $left = [];
        foreach ($units as $unit => $data) {
            if ($data['source'] !== null && isset($tap[$data['source']]) && ! isset($used[$unit])) {
                if ($data['snow'] || isset($sources[$data['source']]['only']) || isset($sources[$data['source']]['riders'])) {
                    $left[$data['source']][$data['colors'][0]] = ($left[$data['source']][$data['colors'][0]] ?? 0) + 1;

                    continue;
                }
                $float[$data['colors'][0]] = ($float[$data['colors'][0]] ?? 0) + 1;
            }
        }

        return ['pool' => $fromPool, 'snow' => $snow, 'symbols' => $symbols, 'tap' => array_keys($tap), 'float' => $float, 'left' => $left, 'made' => $made, 'spent' => $spent, 'from' => array_values(array_filter($from, is_int(...))), 'count' => strlen($spent)];
    }

    /**
     * @param int   $pip
     * @param array $pips
     * @param array $units
     * @param array $owner Unit => pip.
     * @param array $seen
     *
     * @return bool
     */
    private static function augment(int $pip, array $pips, array $units, array &$owner, array &$seen): bool
    {
        foreach ($units as $unit => $data) {
            if (isset($seen[$unit]) || ! ($pips[$pip] === ManaCost::SNOW ? $data['snow'] : in_array($pips[$pip], $data['colors'], true))) {
                continue;
            }
            $seen[$unit] = true;
            if (! isset($owner[$unit]) || self::augment($owner[$unit], $pips, $units, $owner, $seen)) {
                $owner[$unit] = $pip;

                return true;
            }
        }

        return false;
    }
}
