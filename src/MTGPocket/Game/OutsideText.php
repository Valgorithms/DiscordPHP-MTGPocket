<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Reads what a card does with cards from outside the game, which are those of
 * its owner's side deck (rule 400.11a): `You may reveal an instant card you
 * own from outside the game and put it into your hand.`, and what a deck must
 * be like for a companion (rule 702.139).
 *
 * To take one is a search `outside the game`; see {@see SearchText}. To play
 * one is a zone of {@see PlayText}. Both are carried out by {@see Outside}.
 *
 * @since 0.8.0
 */
trait OutsideText
{
    /** What the starting deck of a companion's owner has to be like, by its words; see {@see Outside::fitsCompanion()}. */
    private const array COMPANIONS = [
        'Each creature card in your starting deck is a Cat, Elemental, Nightmare, Dinosaur, or Beast card.' => 'creatures sub:Cat|sub:Elemental|sub:Nightmare|sub:Dinosaur|sub:Beast|changeling',
        'Each permanent card in your starting deck has mana value 2 or less.' => 'permanents mv_le_2',
        'Your starting deck contains only cards with mana value 3 or greater and land cards.' => 'nonlands mv_ge_3',
        'Your starting deck contains only cards with even mana values.' => 'cards even',
        'Your starting deck contains only cards with odd mana values and land cards.' => 'nonlands odd',
        'Each permanent card in your starting deck has an activated ability.' => 'permanents activated',
        "No card in your starting deck has more than one of the same mana symbol in its mana cost." => 'cards symbols',
        'Each nonland card in your starting deck has a different name.' => 'nonlands names',
        'Each nonland card in your starting deck shares a card type.' => 'nonlands types',
        'Your starting deck contains at least twenty cards more than the minimum deck size.' => 'cards more',
    ];

    /**
     * What is taken from outside the game said as a search there.
     *
     * @param string $text
     *
     * @return string
     */
    private static function fromOutside(string $text): string
    {
        if (! str_contains($text, 'outside the game')) {
            return $text;
        }

        return (string) preg_replace(
            [
                // `You may reveal an artifact card you own from outside the game or choose a face-up artifact card you own in exile. Put that card into your hand.`
                '/\breveal (an? [^.\n]*?\bcard) you own from outside the game or choose a face-up [^.\n]*?\bcard you own in exile\. Put that card into your hand\b/i',
                '/\breveal (an? [^.\n]*?\bcard) you own( named [^.\n]+?)? from outside the game and put it into your hand\b/i',
                '/\bput (an? (?:[^.\n]*?\b)?card) you own from outside the game (into your hand|on top of your library)\b/i',
                '/\bshuffle (up to \w+ cards) you own from outside the game into your library\b/i',
            ],
            [
                'search outside the game and/or exile for $1, reveal it, and put it into your hand',
                'search outside the game for $1$2, reveal it, and put it into your hand',
                'search outside the game for $1 and put it $2',
                'search outside the game for $1 and shuffle them into your library',
            ],
            $text
        );
    }

    /**
     * `Companion — Each permanent card in your starting deck has mana value 2 or less.`
     *
     * @param string $line
     *
     * @return string|null A keyword.
     */
    private static function companion(string $line): ?string
    {
        return str_starts_with($line, 'Companion — ') && ($asks = self::COMPANIONS[rtrim(substr($line, strlen('Companion — ')), '.').'.'] ?? null) !== null ? "companion {$asks}" : null;
    }
}
