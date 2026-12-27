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

namespace MTGPocket\Arena;

use MTGPocket\Cards\BasicLands;

/**
 * Builds a 40-card deck out of the cards a player owns: the two colors with
 * the best cards, creatures first, cheap and dear ones mixed, and 17 lands.
 */
final class AutoDeck
{
    public const int LANDS = 17;
    public const int SPELLS = 23;

    /** How many cards of each mana value a deck wants; the last row is for everything dearer. */
    private const array CURVE = [1 => 3, 2 => 6, 3 => 5, 4 => 4, 5 => 3, 6 => 2];

    private const array WORTH = ['common' => 0.0, 'uncommon' => 1.0, 'rare' => 2.0, 'mythic' => 3.0];

    /**
     * @param list<array{card: array<string, mixed>, count: int}> $owned
     * @param list<string>                                        $colors Only these, when there are any.
     *
     * @throws \InvalidArgumentException When there are too few cards for a deck.
     *
     * @return array<string, int> Card key => copies.
     */
    public static function build(array $owned, array $colors = []): array
    {
        $cards = [];
        foreach ($owned as ['card' => $card, 'count' => $count]) {
            $types = $card['types'] ?? [];
            if (! isset($card['manaCost']) || in_array('Land', $types, true)) {
                continue;
            }
            $creature = in_array('Creature', $types, true);
            $worth = self::WORTH[$card['rarity']] ?? 0.0;
            $worth += $creature ? 2.0 + ((int) ($card['power'] ?? 0) + (int) ($card['toughness'] ?? 0)) / max(2.0, (float) $card['manaValue']) : 0.0;
            // No more than two of a card, so that the deck has something of everything.
            for ($copy = 0; $copy < min(2, $count); $copy++) {
                $cards[] = ['key' => $card['uuid'], 'worth' => $worth - $copy * 0.5, 'value' => min(6, max(1, (int) $card['manaValue'])), 'colors' => $card['colorIdentity'] ?? $card['colors'], 'creature' => $creature];
            }
        }
        usort($cards, static fn (array $a, array $b): int => [$b['worth'], $a['key']] <=> [$a['worth'], $b['key']]);

        $best = null;
        foreach ($colors === [] ? self::pairs() : [$colors] as $pair) {
            $picked = self::pick(array_values(array_filter($cards, static fn (array $card): bool => array_diff($card['colors'], $pair) === [])));
            $score = [count($picked), array_sum(array_column($picked, 'worth'))];
            if ($best === null || $score > $best[0]) {
                $best = [$score, $pair, $picked];
            }
        }
        [, $pair, $picked] = $best;
        if (count($picked) < self::SPELLS) {
            throw new \InvalidArgumentException(sprintf('That needs %d cards in %s, and you have %d. Open more packs first.', self::SPELLS, count($pair) === 1 ? 'that color' : 'two colors', count($picked)));
        }

        $deck = [];
        $pips = array_fill_keys($pair, 1);
        foreach ($picked as $card) {
            $deck[$card['key']] = ($deck[$card['key']] ?? 0) + 1;
            foreach ($card['colors'] as $color) {
                $pips[$color]++;
            }
        }
        $left = self::LANDS;
        arsort($pips);
        $names = array_flip(BasicLands::NAMES);
        foreach (array_keys($pips) as $at => $color) {
            $lands = $at === count($pips) - 1 ? $left : (int) round(self::LANDS * $pips[$color] / array_sum($pips));
            $deck[BasicLands::PREFIX.$names[$color]] = $lands;
            $left -= $lands;
        }

        return array_filter($deck);
    }

    /**
     * The best cards that fit the curve, then the best of the rest.
     *
     * @param list<array<string, mixed>> $cards Best first.
     *
     * @return list<array<string, mixed>>
     */
    private static function pick(array $cards): array
    {
        $room = self::CURVE;
        $picked = $rest = [];
        foreach ($cards as $card) {
            if ($room[$card['value']] > 0) {
                $room[$card['value']]--;
                $picked[] = $card;
            } else {
                $rest[] = $card;
            }
        }

        return array_slice([...$picked, ...$rest], 0, self::SPELLS);
    }

    /** @return list<list<string>> */
    private static function pairs(): array
    {
        $pairs = [];
        $colors = ['W', 'U', 'B', 'R', 'G'];
        foreach ($colors as $at => $one) {
            foreach (array_slice($colors, $at + 1) as $other) {
                $pairs[] = [$one, $other];
            }
        }

        return $pairs;
    }
}
