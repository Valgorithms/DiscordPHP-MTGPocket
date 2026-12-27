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
 * Reads `equal to the difference`, after a condition that compares two
 * amounts: `If you have fewer than seven cards in hand, draw cards equal to the
 * difference.`
 *
 * The comparison is said again as the one amount less the other, for
 * {@see AmountText} to read, both in the condition (`there is a difference of
 * …`: it is more than nothing) and where the difference is asked for. So they
 * are worked out alike, and a comparison is one row here.
 *
 * @since 0.8.0
 */
trait DifferenceText
{
    /** Comparisons, as patterns, and what the one is more than the other by. With two players there is one opponent. */
    private const array DIFFERENCES = [
        'you have fewer than (\w+) cards in hand' => '$1 minus the number of cards in your hand',
        '(?:an opponent|that player) has more cards in hand than you' => "the number of cards in your opponents' hands minus the number of cards in your hand",
        'an opponent lost less than (\w+) life this turn' => '$1 minus the amount of life your opponents lost this turn',
        'they control fewer (\w+) than you' => 'the number of $1 you control minus the number of $1 your opponents control',
        'fewer than (\w+) cards were discarded this way' => '$1 minus the number of cards discarded this way',
        'you put fewer than (\w+) (lands|creatures) onto the battlefield this way' => '$1 minus the number of $2 put onto the battlefield this way',
        "the discovered card's mana value is less than (\\w+)" => self::ASKED.'$1 minus the total mana value of cards discovered this way',
        "it had power greater than CARDNAME's power" => self::ASKED."that creature's power minus CARDNAME's power",
    ];

    /** Before a difference whose condition is read as it is: what an event is about is asked of that one. */
    private const string ASKED = '=';

    /**
     * A line that says what its difference is.
     *
     * @param string $line
     *
     * @return string
     */
    private static function withDifference(string $line): string
    {
        if (! str_contains($line, 'equal to the difference')) {
            return $line;
        }
        // An opponent is chosen where there is only one, and a target is chosen first whatever comes of it.
        $line = (string) preg_replace("/\\bIf its controller has more than (\\w+) cards in hand, they (\\w+) (cards from their hand) equal to the difference\\./", 'Its controller $2s X $3, where X is the number of cards in their hand minus $1.', $line);
        $line = str_replace(['choose an opponent. If that player has', 'If target opponent has'], ['if an opponent has', 'Choose target opponent. If that player has'], $line);
        foreach (self::DIFFERENCES as $compared => $by) {
            if (preg_match("/^(?<before>(?:.*[ .])?)(?<if>if) {$compared}(?<does>, [^.]*?)equal to the difference\.$/i", $line, $m)) {
                $by = (string) preg_replace("/^{$compared}$/", $by, substr($line, strlen($m['before']) + 3, -strlen("{$m['does']}equal to the difference.")));

                if ($by[0] === self::ASKED) {
                    return substr($line, 0, -strlen('the difference.')).substr($by, 1).'.';
                }

                // `proliferate a number of times equal to the difference`
                $does = (string) preg_replace('/ a number of times $/', ' X times, where X is ', $m['does'], 1, $times);

                return "{$m['before']}{$m['if']} there is a difference of {$by}{$does}".($times > 0 ? '' : 'equal to ')."{$by}.";
            }
        }

        return $line;
    }

    /** `there is a difference of A minus B`; see {@see withDifference()}. */
    private static function differs(string $text): ?string
    {
        return preg_match('/^there is a difference of (.+)$/', $text, $m) && ($count = self::quantity($m[1])) !== null ? "counts 1 {$count}" : null;
    }

    /** `the difference between its power and toughness`, whichever is more. */
    private static function apart(string $text): ?string
    {
        if (! preg_match("/^the difference between (?<one>(?<whose>its|.+?'s) \\w+) and (?<other>.+)$/", $text, $m)) {
            return null;
        }
        // `its power and toughness`, `that creature's power and its toughness`: the same one's.
        $other = (string) preg_replace('/^(?:its )?(?=\w+$)/', "{$m['whose']} ", $m['other']);
        [$one, $other] = [self::quantity($m['one']), self::quantity($other)];

        return $one === null || $other === null || preg_match('/ [-+*] | less | versus /', "{$one} {$other}") ? null : "{$one} versus {$other}";
    }
}
