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
 * Reads the events that are a moment and not a deed: a step or phase begins
 * (`At the beginning of each player's draw step`), and the counters on
 * something reach a number (`When the fourth plan counter is put on
 * CARDNAME`) or are taken off one by one while it is exiled.
 *
 * Both are said as {@see HappeningText} says an event, so whatever follows
 * them is read as it is after any other.
 *
 * @since 0.8.0
 */
trait MomentText
{
    /** The steps and phases that something can be done at the beginning of; see Happenings::begins(). */
    private const string MOMENTS = '(?<step>upkeep|draw step|combat|end step|(?:first |precombat |second |postcombat )?main phase)s?';

    /** How many counters `the fourth plan counter` is. */
    private const array NTH_COUNTER = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5, 'sixth' => 6, 'seventh' => 7, 'eighth' => 8, 'ninth' => 9, 'tenth' => 10, 'eleventh' => 11, 'twelfth' => 12];

    /**
     * The event a step or phase is.
     *
     * @param string $words Such as `At the beginning of each player's draw step`.
     *
     * @return array{event: string, extra: array, player: string|null}|null As {@see HappeningText::eventSaid()} says one.
     */
    private static function momentSaid(string $words): ?array
    {
        if (preg_match('/^At (?:the )?end of combat(?<yours> on your turn)?$/', $words, $m)) {
            return ['event' => 'did:begun', 'extra' => ['how' => ['end of combat']] + (isset($m['yours']) ? ['by' => 'you'] : []), 'player' => isset($m['yours']) ? 'you' : 'any'];
        }
        // `the beginning of combat on each opponent's turn`
        $words = (string) preg_replace("/^(At the beginning of )combat on (your|each player's|each opponent's|enchanted player's) turn$/", '$1$2 combat', $words);
        if (! preg_match("/^At the beginning of (?<who>your|each of your|each player's|each opponent's|each|enchanted player's|each of enchanted player's) ".self::MOMENTS.'$/', $words, $m)) {
            return null;
        }
        [$by, $player] = match ($m['who']) {
            'your', 'each of your' => ['you', 'you'],
            "each opponent's" => ['opp', 'opp'],
            "enchanted player's", "each of enchanted player's" => ['enchanted', 'any'],
            default => [null, 'any'],
        };

        return ['event' => 'did:begun', 'extra' => ['how' => [str_replace('precombat', 'first', $m['step'])]] + ($by === null ? [] : ['by' => $by]), 'player' => $player];
    }

    /**
     * The event that counters are put on something or taken off.
     *
     * @param string $words Such as `the fourth plan counter is put on CARDNAME`.
     *
     * @return array{event: string, extra: array, player: null}|null
     */
    private static function countersSaid(string $words): ?array
    {
        if (preg_match('/^the (\w+) (\S+) counter is put on CARDNAME$/', $words, $m) && isset(self::NTH_COUNTER[$m[1]])) {
            return ['event' => 'one:counted', 'extra' => ['how' => ["counter:{$m[2]}"], 'reaches' => self::NTH_COUNTER[$m[1]], 'is' => 'self'], 'player' => null];
        }
        if (preg_match("/^(a|the last) (\\S+) counter is removed from CARDNAME while it's exiled$/", $words, $m)) {
            return ['event' => 'one:uncounted', 'extra' => ['how' => ["counter:{$m[2]}", 'exiled', ...($m[1] === 'a' ? [] : ['last'])], 'is' => 'self'], 'player' => null];
        }

        return null;
    }
}
