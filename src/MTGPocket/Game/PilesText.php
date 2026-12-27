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
 * What is separated into two piles, by whom, and what becomes of each:
 * the act `piles` of {@see TopText}, after which the pile that is chosen is
 * what was taken and the other one is the rest. {@see Piles} asks for both.
 *
 * @since 0.8.0
 */
trait PilesText
{
    /** What cards are separated into. Of two piles that are not alike, the first is the one everybody sees; two halves are piles already, one of which is turned face up. */
    private const string TWO_PILES = '(two piles|two halves|a face-down pile and a face-up pile)';

    /**
     * Says what is separated, then who does it, then where each pile goes:
     * `Look at the top four cards of your library. An opponent separates
     * those cards into two piles. Put one pile into your hand and the other
     * into your graveyard.` Whoever separates them never chooses the pile.
     *
     * @param string $text
     *
     * @return string
     */
    private static function inPiles(string $text): string
    {
        if (! preg_match('/\bpiles?\b/i', $text)) {
            return $text;
        }
        [$two, $top] = [self::TWO_PILES, '((?:cards )?(?:from )?the top [\w ]+? cards of your library(?:, where X is [^.]+)?)'];

        // `Exile target nontoken creature you own and the top two cards of your library in a face-down pile, shuffle that pile, then cloak those cards.`
        $text = (string) preg_replace_callback(
            '/\b(exile) ([^.]+?)( and the top (?:card|\w+ cards) of your library)? in a face-down pile, shuffle that pile, then (cloak|manifest) (?:those cards|them)\.(?<tapped> They enter tapped\.)?/i',
            fn (array $m) => "{$m[1]} {$m[2]}. ".($m[3] === '' ? '' : 'Exile'.substr($m[3], 4).' face down. ')."Shuffle and {$m[4]} the exiled pile".(isset($m['tapped']) ? ' tapped.' : '.'),
            $text
        );

        return (string) preg_replace([
            // `Reveal the top five cards of your library and separate them into two piles. An opponent chooses one of those piles.`
            "/\\b((?:look at|reveal) (?:the top [\\w ]+? cards of your library)|exile (?:up to )?\\w+ target [^.]+? from (?:your graveyard|graveyards))(?:,? and|, then) separate them into {$two}\\. An opponent chooses one of (?:those|the) piles\\. /i",
            "/\\b(target|an) opponent looks at (the top \\w+ cards of your library) and separates them into {$two}\\. /i",
            "/\\bChoose an opponent\\. They look at (the top \\w+ cards of your library) and separate them into {$two}\\. /",
            // `Separate all creatures target player controls into two piles. Destroy all creatures in the pile of that player's choice.`
            '/\bThat player sacrifices all \w+ in the pile of their choice\./',
            '/\bDestroy all \w+ in the pile of that player\'s choice\. They can\'t be regenerated\./',
            '/\bDestroy all \w+ in the pile of that player\'s choice\./',
            '/\bExile the pile of an opponent\'s choice and return the other to the battlefield\./',
            '/\bPut all cards from the pile of your choice ([^.]+?) and the rest into their owners\' graveyards\./',
            '/\bput that pile (?=into|on)/i',
            '/\bput a card from the chosen pile (?=into|on)/i',
        ], [
            '$1. You separate those cards into $2. ',
            'look at $2. $1 opponent separates those cards into $3. ',
            'Look at $1. An opponent separates those cards into $2. ',
            'Sacrifice one pile.',
            'Bury one pile.',
            'Destroy one pile.',
            'Exile one pile and put the other onto the battlefield.',
            'Put one pile $1 and the other into their graveyard.',
            'Put one pile ',
            'Put a card from one pile ',
        ], $text);
    }

    /**
     * `Shuffle and cloak the exiled pile.`: nobody knows which card is which; see {@see inPiles()}.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function pileFaceDown(string $sentence): ?array
    {
        return preg_match('/^shuffle and (cloak|manifest) the exiled pile( tapped)?$/i', $sentence, $m) ? [['type' => 'pile_down', 'down' => $m[1] === 'cloak' ? 'cloak' : 'manifest'] + (isset($m[2]) ? ['tapped' => true] : [])] : null;
    }

    /**
     * Where cards are separated that are not on top of a library: `all
     * permanents target player controls`, `all creature cards in your
     * graveyard`, or those that were just exiled.
     *
     * @param string $text
     *
     * @return array{0: array, 1: string}|null How they are found, and what is done with them.
     */
    private static function separated(string $text): ?array
    {
        if (preg_match('/^((?:you|an opponent) separates? those cards into two piles\..+)$/i', $text, $m)) {
            return [['type' => 'top', 'how' => 'exiled', 'count' => 0], ". {$m[1]}"];
        }
        // Oblivion Sower: whichever those are, only what lies there face up can be chosen by its type.
        if (preg_match('/^take the cards they own from exile(\..+)$/i', $text, $m)) {
            return [['type' => 'top', 'how' => 'exiled', 'of' => 'opp {faceup}', 'count' => 0], $m[1]];
        }
        // Those a search has found, see topInWords(), or that were targeted.
        if (preg_match('/^take the (found|exiled|aimed) cards(\..+)$/i', $text, $m)) {
            return [['type' => 'top', 'how' => strtolower($m[1]), 'count' => 0], $m[2]];
        }
        if (! preg_match('/^separate all (.+?) (target player controls|in your graveyard) into two piles(\..+)$/i', $text, $m)) {
            return null;
        }
        $mine = $m[2] === 'in your graveyard';
        $read = ObjectText::read($m[1]);
        if ($read === null || $read['rest'] !== '' || ($read['noun'] === 'card') !== $mine) {
            return null;
        }

        return [['type' => 'top', 'how' => $mine ? 'grave' : 'field', 'count' => 0, 'only' => $read['selector']] + ($mine ? [] : ['whose' => 'target', 'target' => 'player']),
            '. You separate those cards into two piles'.($mine ? '' : ' for them').$m[3]];
    }

    /**
     * An act about piles at the start of a text.
     *
     * @param string $text
     * @param bool   $made Whether there are piles already.
     *
     * @return array{0: array[], 1: string}|null The acts, and how much of the text says so.
     */
    private static function pileActs(string $text, bool $made): ?array
    {
        $two = self::TWO_PILES;
        if (! $made) {
            if (! preg_match("/^(you |an opponent |target opponent |)separates? those cards into {$two}( for them)?(?=\\. )/i", $text, $m)) {
                return null;
            }
            $by = ['' => 'you', 'you' => 'you', 'an' => 'opponent', 'target' => 'target'][strtolower(explode(' ', $m[1])[0])];

            return [[['to' => 'stay', 'piles' => $by] + ($m[2] === 'two piles' ? [] : ['down' => true]) + ($m[2] === 'two halves' ? ['halves' => true] : []) + (isset($m[3]) ? ['for' => 'owner'] : []) + ($by === 'target' ? ['target' => 'opponent'] : [])], $m[0]];
        }
        $place = self::TOP_PLACE;
        if (preg_match("/^puts? a card from one pile ({$place})(?=\$|[.,] )/i", $text, $m) && ($to = self::topPlace($m[1])) !== null) {
            return [[$to + ['slots' => [['filter' => 'any', 'count' => 1]], 'of' => 'took']], $m[0]];
        }
        if (! preg_match("/^(?:puts? one pile ({$place})|(sacrifice|destroy|bury|exile) one pile)(?: and (?:puts? )?the other ({$place}))?(?=\$|[.,] )/i", $text, $m)) {
            return null;
        }
        $to = ($m[2] ?? '') !== '' ? ['to' => strtolower($m[2])] : self::topPlace($m[1]);
        $other = isset($m[3]) ? self::topPlace($m[3]) : [];

        return $to === null || $other === null ? null : [[$to + ['all' => 'took'], ...($other === [] ? [] : [$other + ['all' => 'left', 'rest' => true]])], $m[0]];
    }
}
