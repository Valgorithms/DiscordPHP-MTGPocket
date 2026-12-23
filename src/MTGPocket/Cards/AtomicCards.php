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

namespace MTGPocket\Cards;

/**
 * Cards of MTGJSON's AtomicCards build in the shape of a {@see CardPool}'s, for
 * measuring how much rules text is read without importing every set.
 *
 * @since 0.8.0
 */
final class AtomicCards
{
    private const array KEPT = ['manaCost', 'types', 'supertypes', 'subtypes', 'power', 'toughness', 'loyalty', 'defense', 'text', 'keywords', 'layout', 'colorIdentity'];

    /**
     * Where the second face of a layout goes: a back (rule 712), or what a flip card turns into (rule 710); a prepare spell; the
     * right half of a split card (rule 709), and that of one with aftermath (rule 702.127); an Adventure or Omen (rule 715);
     * and what a card melds into with its other half (rule 712.4), which is listed under a name of its own.
     */
    public const array SECOND = ['transform' => 'back', 'modal_dfc' => 'back', 'flip' => 'back', 'prepare' => 'prepare', 'split' => 'split', 'aftermath' => 'aftermath', 'adventure' => 'adventure', 'meld' => 'melded'];

    /**
     * @param string  $name
     * @param array[] $faces As AtomicCards lists them.
     *
     * @return array Pool card data.
     */
    public static function card(string $name, array $faces): array
    {
        $card = self::face($faces[0], $name) + ['uuid' => 'atomic'];
        $second = self::SECOND[$faces[0]['layout'] ?? ''] ?? null;
        if ($second !== null && isset($faces[1])) {
            $card[$second] = array_diff_key(self::face($faces[1], $faces[1]['faceName'] ?? $name), ['layout' => true]);
        }

        return $card;
    }

    private static function face(array $face, string $name): array
    {
        return array_intersect_key($face, array_flip(self::KEPT))
            + ['name' => $name, 'rarity' => 'common', 'colors' => $face['colors'] ?? [], 'manaValue' => (float) ($face['manaValue'] ?? 0), 'type' => $face['type'] ?? null, 'manaCost' => null];
    }
}
