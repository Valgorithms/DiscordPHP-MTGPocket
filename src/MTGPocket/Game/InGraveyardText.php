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
 * Reads abilities that work while the card is in a graveyard (rule 113.6):
 * `Landfall — Whenever a land you control enters, you may return CARDNAME
 * from your graveyard to the battlefield`, `{3}{B}: Return CARDNAME from your
 * graveyard to the battlefield tapped with two +1/+1 counters on it`.
 *
 * Such a line is read as if CARDNAME were where any other ability works, and
 * the ability says where that is with `from`: `graveyard`, or `either` for one
 * that works on the battlefield too. {@see Game::watchers()} are the cards
 * that see an event from there. `if CARDNAME is suspended` is the same for a
 * suspended card, `from` `exile`; what it does is about its time counters.
 *
 * @since 0.8.0
 */
trait InGraveyardText
{
    /** What an effect can do to the card itself while it is there; see Game::fromTheGraveyard(). */
    private const array DONE_THERE = ['bounce', 'return_self', 'bottom_self', 'top_self', 'exile', 'later'];

    /** Whether what is read now works from a graveyard. */
    private static bool $there = false;

    /**
     * A line that works from a graveyard as one that works on the battlefield, and where it works.
     *
     * @param string $line
     *
     * @return array{0: string, 1: string}|null
     */
    private static function thereAsHere(string $line): ?array
    {
        // A cost that takes the card from there says so itself; see activated().
        if (preg_match('/^[^:"]*\bPut CARDNAME from your graveyard on the bottom of your library: /', $line)) {
            return null;
        }
        if (! self::$there && ! str_contains($line, '"') && preg_match('/, if CARDNAME is suspended(?=, )| Activate only if CARDNAME is suspended\.$/', $line, $m)) {
            return [str_replace($m[0], '', $line), 'exile'];
        }
        // Darigaaz Reincarnated, Senu: `if CARDNAME is exiled with an egg counter on it`, for whatever it is exiled.
        if (! self::$there && ! str_contains($line, '"') && preg_match('/, if CARDNAME is exiled(?: with (an? \w+ counter on it))?(?=, )/', $line, $m)) {
            return [preg_replace('/\b(?:return|put) (?:CARDNAME|it) (?:onto|to) the battlefield\b/i', 'return CARDNAME to the battlefield', str_replace($m[0], isset($m[1]) ? ", if CARDNAME has {$m[1]}" : '', $line)), 'exiled'];
        }
        if (self::$there || str_contains($line, '"') || ! str_contains($line, 'graveyard') || preg_match('/(?:^|— )When(?:ever)? (?:CARDNAME|enchanted|equipped) |^Exile CARDNAME|, Exile CARDNAME/u', $line)) {
            return null;
        }
        $from = 'graveyard';
        $said = (string) preg_replace('/, if CARDNAME is in your graveyard or on the battlefield(?=, )/', '', $line, 1, $either);
        if ($either > 0) {
            return [$said, 'either'];
        }
        $said = (string) preg_replace([
            '/, if CARDNAME is in your graveyard(?=, )/', '/, if CARDNAME is in your graveyard and (?=[^,]+, )/', '/ while CARDNAME is in your graveyard(?=, )/',
            '/ Activate only if CARDNAME is in your graveyard\.$/', '/ Activate only if CARDNAME is in your graveyard and (?=[^.]+\.$)/',
        ], ['', ', if ', '', '', ' Activate only if '], $said, -1, $where);
        $said = (string) preg_replace([
            '/\b(return|put) CARDNAME from your graveyard (?:to|onto) the battlefield\b/i', '/\breturn CARDNAME from your graveyard to your hand\b/i',
            '/\bput CARDNAME from your graveyard on (top|the bottom) of your library\b/i', '/\bput CARDNAME from your graveyard into your library (?=\w+ from the top)/i',
            // Kozilek's Return: what a spell that has resolved can still do.
            '/(?<=, )you may exile CARDNAME from your graveyard(?=\. (?:If|When) you do, )/',
        ], ['return CARDNAME to the battlefield', "return CARDNAME to its owner's hand", "put CARDNAME on \$1 of its owner's library", "put CARDNAME into its owner's library ", 'you may exile CARDNAME'], $said, -1, $moved);
        if ($where + $moved === 0) {
            return null;
        }

        return [(string) preg_replace([
            '/\breturn (?:CARDNAME|it) to your hand\b/i', '/\b(?:put|return) (?:CARDNAME|it) (?:onto|to) the battlefield\b/i', '/\bput (?:CARDNAME|it) on top of your library\b/i',
            // Sword of the Meek: `…, then attach it to that creature.`
            '/(return CARDNAME to the battlefield), then attach it to (?=that creature\b)/',
        ], ["return CARDNAME to its owner's hand", 'return CARDNAME to the battlefield', "put CARDNAME on top of its owner's library", '$1 attached to '], $said), $from];
    }

    /**
     * Reads a line that works from a graveyard as a triggered or an activated ability.
     *
     * @param string               $line
     * @param array<string, mixed> $result
     * @param string               $as     `triggered` or `activated`.
     *
     * @return bool|null Null when it does not say so.
     */
    private static function worksThere(string $line, array &$result, string $as): ?bool
    {
        if (([$said, $from] = self::thereAsHere($line)) === null || $said === null) {
            return null;
        }
        [$found, $before] = [$result, count($result[$as] ?? [])];
        self::$there = true;
        try {
            $read = $as === 'triggered' ? self::triggered($said, $found) : self::activated($said, $found);
        } finally {
            self::$there = false;
        }
        $new = array_slice($found[$as] ?? [], $before);
        if (! $read || $new === [] || $from !== 'either' && array_filter($new, fn (array $ability) => ! self::canBeDoneThere($ability['effects'], $from)) !== []) {
            return false;
        }
        foreach ($new as $i => $ability) {
            // `you may return CARDNAME …`: its controller may as well leave it there.
            $may = $as === 'triggered' && preg_match('/, you may ((?:return|put) CARDNAME [^.]+)\.$/', $said, $m) && ! in_array($ability['effects'][0]['type'], ['pay', 'optional_cost'], true);
            $found[$as][$before + $i] = ['text' => $line, 'effects' => $may ? [['type' => 'optional_cost', 'text' => 'You may '.str_replace("its owner's", 'your', $m[1]), 'mana' => '', 'items' => [], 'then' => $ability['effects']]] : $ability['effects']]
                + ($as === 'triggered' ? ['from' => $from] : [$from === 'exile' ? 'suspended' : 'graveyard' => true]) + $ability;
        }
        $result = $found;

        return true;
    }

    /**
     * Wonder: `As long as CARDNAME is in your graveyard and you control an
     * Island, creatures you control have flying.`, a bonus given from there.
     *
     * @param string               $line
     * @param array<string, mixed> $result
     * @param CardDefinition       $card
     *
     * @return bool
     */
    private static function lastingThere(string $line, array &$result, CardDefinition $card): bool
    {
        if (! preg_match('/^As long as CARDNAME is in your graveyard(?: and ([^,]+))?, ([^"]+)$/', $line, $m) || str_contains($m[2], 'CARDNAME')) {
            return false;
        }
        // Dearly Departed: `… each Human creature you control enters with an additional +1/+1 counter on it.`
        if (($m[1] ?? '') === '' && ($entering = self::othersEnterWithCounters($m[2])) !== null) {
            array_push($result['keywords'], ...array_map(fn (string $word) => "there {$word}", $entering));

            return true;
        }
        $found = ['anthem' => []] + $result;
        $read = ($m[1] ?? '') === '' ? self::anthem(ucfirst($m[2]), $found) : self::conditional("As long as {$m[1]}, {$m[2]}", $found, $card);
        if (! $read || $found['anthem'] === [] || array_diff_key($found, ['anthem' => true]) != array_diff_key($result, ['anthem' => true])) {
            return false;
        }
        array_push($result['anthem'], ...array_map(fn (array $anthem) => ['there' => true] + $anthem, $found['anthem']));

        return true;
    }

    /**
     * Whether all that is done to the card itself can be done while it is there.
     *
     * @param array[] $effects
     * @param string  $from    `graveyard`, or `exile` for a suspended card.
     *
     * @return bool
     */
    private static function canBeDoneThere(array $effects, string $from): bool
    {
        foreach ($effects as $effect) {
            if (($effect['self'] ?? false) && ! in_array($effect['type'] ?? '', match ($from) {
                'exile' => ['counters', 'remove_counters'],
                'exiled' => ['counters', 'remove_counters', ...self::DONE_THERE],
                default => self::DONE_THERE,
            }, true) && ($effect['cost'] ?? '') !== 'exile self' || ! self::canBeDoneThere($effect['then'] ?? [], $from)) {
                return false;
            }
        }

        return true;
    }
}
