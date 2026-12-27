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
 * More that is done with cards {@see TopText} has found: what an opponent
 * chooses among them, what is done only under a condition or instead of
 * something else, and one card of each type.
 *
 * @since 0.8.0
 */
trait TopActsText
{
    /**
     * Says things about the top cards, or those a search found, in the words that {@see topActs()} reads.
     *
     * @param string $text
     *
     * @return string
     */
    private static function topInWords(string $text): string
    {
        if (! preg_match('/\b(?:library|graveyard)\b/i', $text)) {
            return $text;
        }
        $place = self::TOP_PLACE;

        return (string) preg_replace([
            // `Search your library for up to four cards with different names and reveal them. Target opponent chooses two of those cards.`
            '/\b(Search your library(?: and graveyard)? for [^.]+?) and reveal them\. (?=(?:An|Target) opponent chooses |Put one into your hand and the other )/',
            // `Search your library for two cards. Put one into your hand and the other into your graveyard. Then shuffle.`
            '/\b(Search your library for \w+ cards)\. (?=Put one into your hand and the other )/',
            '/\b(Search your library for [^.]+?) and exile them\. (?=An opponent chooses )/',
            '/\bShuffle the chosen cards? into your library and /',
            '/\bShuffle that card into your library\. /',
            '/\bYou may cast the other cards (?=without paying)/',
            '/( cards) with different names that each have (mana value X or less)\b/',
            '/\band exile the other with (an? \w+ counter) on it\b/',
            // `Put one of those cards into your hand, one on top of your library, and one on the bottom of your library.`
            '/\bPut one of those cards (into your hand), one (on top of your library), and one (on the bottom of your library)\./',
            // `Put each of those cards into your hand instead if there are three or more Lesson cards in your graveyard.`
            '/\bPut each of (those cards into your hand) instead if ([^.]+)\./',
            '/\buntil (\w+ \w+ cards) are revealed\b/',
            // `Choose a card at random in your graveyard.`
            '/\bchoose a card at random in your graveyard\. If it\'s /i',
            '/\bput each ([^.]+?) card milled this way (?=onto|into)/i',
            '/\bPay any amount of mana\. Look at that many cards from the top of /',
            // `Look at the top X cards of your library, where X is your devotion to blue. … If X is …, you win the game.`
            '/(, where X is (your devotion to \w+)\..*?)\bIf X is greater than or equal to the number of cards in your library, /',
            '/(?<=back in any order\.) You may shuffle\./',
            '/\bYou may (put it onto the battlefield) if it\'s your turn\./',
            '/(?<=back on top of your library\. )Exile the rest\./',
            '/\b([Ii])f (?:that card|it|the revealed card) has the chosen name, /',
            // `Otherwise, put it into your graveyard and CARDNAME deals 2 damage to you.`: two things, both of them otherwise.
            "/\\bOtherwise, ((?:you |they |that player )?puts? it {$place}) and (?=(?:CARDNAME deals|(?:you|they|that player) loses?|draw) )/",
        ], [
            '$1, reveal them, set them aside, then shuffle. Take the found cards. ',
            '$1, set them aside, then shuffle. Take the found cards. ',
            '$1, exile them, then shuffle. Take the exiled cards. ',
            'Shuffle the chosen cards into your library, then ',
            'Shuffle that card into your library. ',
            'You may cast those cards ',
            '$1 with $2 with different names',
            'and put the other into exile with $1 on it',
            'Put one of those cards $1. Put one of those cards $2. Put one of those cards $3.',
            'If $2, instead put $1.',
            'until they reveal $1',
            'look at your graveyard. Choose a random card from among them. If it\'s ',
            'put all $1 cards milled this way ',
            'You may pay {X}. If you do, look at the top X cards of ',
            '$1If the number of cards in your library is less than or equal to $2, ',
            ' You may shuffle your library.',
            'If it\'s your turn, you may $1.',
            'Put the rest into exile.',
            "$1f it's a card with the chosen name, ",
            'Otherwise, $1. Otherwise, ',
        ], $text);
    }

    /**
     * Who does the next thing with the cards, when it is an opponent.
     *
     * @param string $then Loses the words that say so.
     *
     * @return array{by?: string, target?: string}
     */
    private static function topActor(string &$then): array
    {
        if (! preg_match('/^(an|target) opponent (?=(?:chooses|exiles|puts|may (?:choose|exile|put)) )/i', $then, $m)) {
            return [];
        }
        $then = (string) preg_replace('/^may /', 'you may ', substr($then, strlen($m[0])));

        return strtolower($m[1]) === 'an' ? ['by' => 'opponent'] : ['by' => 'target', 'target' => 'opponent'];
    }

    /**
     * A condition that is not about the cards: `If CARDNAME was kicked, put two of those cards into your hand instead.`
     *
     * @param string      $then Loses the condition, and `instead`.
     * @param string|null $last The condition of the act before, for `Otherwise`.
     *
     * @return array{0: string, 1: bool}|null The condition, and whether it is done instead of the act before.
     */
    private static function topIf(string &$then, ?string $last): ?array
    {
        if ($last !== null && preg_match('/^Otherwise, /i', $then, $m)) {
            $then = substr($then, strlen($m[0]));

            return [str_starts_with($last, 'ELSE ') ? substr($last, 5) : "ELSE {$last}", false];
        }
        if (! preg_match('/^if ([^,.]+), ([^.]+)(.*)$/is', $then, $m) || ($if = preg_match('/^(?:CARDNAME was (?:kicked|bargained)|evidence was collected|the \{\S+ cost was paid)$/', $m[1]) ? 'was_kicked' : self::condition($m[1])) === null || preg_match('/\b(?:prior|did|way|aimed)\b/', $if)) {
            return null;
        }
        $does = (string) preg_replace('/^instead | instead(?= |$)/', '', $m[2], 1, $instead);
        $then = $does.$m[3];

        return [$if, $instead > 0];
    }

    /** Whether an act left one card aside that the next ones are about: `You may reveal a creature card from among them.` */
    private static function holdsOne(array $act): bool
    {
        return ($act['to'] ?? null) === 'stay' && count($act['slots'] ?? []) === 1 && $act['slots'][0]['count'] === 1;
    }

    /**
     * What an act about that one card waits for.
     *
     * @param string     $then
     * @param array      $m    Gets the words that say so as its first.
     * @param array|null $fits What an act before this one waited for.
     *
     * @return array{0: array, 1: array|null}|null What it waits for, and what an `Otherwise` is about.
     */
    private static function aboutHeld(string $then, array &$m, ?array $fits): ?array
    {
        $took = ['when' => 'held'];
        if ($fits !== null && preg_match('/^Otherwise, /', $then, $m)) {
            return match (array_keys($fits)) {
                // `If an instant card is exiled this way, … Otherwise, …`: also when no card is.
                ['fits', 'way'] => [['misfit' => $fits['fits'], 'orNone' => true] + $took, null],
                ['fits'] => [['misfit' => $fits['fits']] + $took, null],
                ['misfit'] => [['fits' => $fits['misfit']] + $took, null],
                default => null,
            };
        }
        if (preg_match("/^if you (?:don't|didn't) put (?:it|that card|the revealed card) [^,.]+, /i", $then, $m)) {
            return [['when' => 'none'], null];
        }
        if (($kind = self::heldKind($then, '(?!it enters)', $m)) === null) {
            return null;
        }

        return [$kind + $took, $kind];
    }

    /**
     * `If that card's mana value is 2 or less, …`, `If it's a creature card, …`: the kind of card it has to be.
     *
     * @param string $then
     * @param string $next What has to follow.
     * @param array  $m    Gets what was read.
     *
     * @return array{fits: string}|null
     */
    private static function heldKind(string $then, string $next, array &$m): ?array
    {
        if (! preg_match("/^if (?:(?:it|that card|the card) has mana value (?<a>[^,.]+)|(?:its|that card's|the card's) mana value is (?<b>[^,.]+)|(?:it's|that card is|the card is) (?<c>an? [^,.]+ card)), {$next}/i", $then, $m)) {
            return null;
        }
        // `… less than or equal to the number of lands you control`: counted when it is asked.
        if (preg_match('/^less than or equal to (.+)$/', $m['b'], $than)) {
            $count = self::quantity($than[1]);

            return $count === null || str_contains($count, 'its:') ? null : ['fits' => "mv_le_#{$count}"];
        }
        $kind = self::topKind(($m['c'] ?? '') !== '' ? $m['c'] : 'a card with mana value '.$m['a'].$m['b']);

        return $kind === null || isset($kind['kin']) ? null : $kind;
    }

    /**
     * `If that card has mana value 3 or less, it enters with three additional +1/+1 counters on it`: about the card just put onto the battlefield.
     *
     * @param string $then
     *
     * @return array{0: array, 1: string}|null
     */
    private static function topMore(string $then): ?array
    {
        $m = [];
        if (($kind = self::heldKind($then, 'it enters with (?<n>\w+) additional (?<kind>[^ ]+) counters? on it(?=$|\. )', $m)) === null) {
            return null;
        }
        $count = in_array($m['n'], ['a', 'an'], true) ? 1 : self::amount($m['n']);

        return is_int($count) ? [$kind + ['counters' => [$m['kind'] => $count]], $m[0]] : null;
    }

    /**
     * `For each card type, you may put a card of that type from among the revealed cards into your hand`: one of each, all chosen at once.
     *
     * @param string $then
     *
     * @return array{0: array, 1: string}|null The act, and how much of the text says so.
     */
    private static function topForEach(string $then): ?array
    {
        [$among, $place] = [self::AMONG, self::TOP_PLACE];
        if (preg_match("/^for each card type, you may (put|exile) a card of that type {$among}(?: ({$place}))?(?=\$|[.,] )/i", $then, $m)) {
            $slots = array_map(fn (string $type) => ['filter' => $type, 'count' => 1], ['artifact', 'battle', 'creature', 'enchantment', 'instant', 'land', 'planeswalker', 'sorcery']);
            $to = self::topPlace(strtolower($m[1]) === 'exile' ? 'into exile' : $m[2] ?? '');

            return $to === null || $to['to'] === 'stay' ? null : [$to + ['slots' => $slots, 'may' => true, 'reveal' => true], $m[0]];
        }

        return null;
    }
}
