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
 * Reads what is said of some players only: `Each player who controls a
 * creature draws a card.`, `… to each opponent with no cards in hand`, `for
 * each opponent who lost life this turn`.
 *
 * Who that is becomes a condition in which `you` is the player it is about
 * ({@see whoThat()}). An effect has it as `who`, and it is asked of everyone
 * before anyone does anything; a count is `seats opponent|player CONDITION`.
 *
 * @since 0.8.0
 */
trait EachWhoText
{
    /** What is said of someone in another way than of you. */
    private const array SAID_OF_ONE = [
        '/^with (?=no |exactly |more |fewer |the most |\w+ or )/' => 'has ',
        '/^whose (?=[a-z])/' => 'your ',
        '/^doesn\'t (?=\w)/' => 'you don\'t ',
        '/^(?:was|is) (?=\w)/' => 'you were ',
        '/^(?:has|had) (?=\w)/' => 'you have ',
        '/^controls (?=\w)/' => 'you control ',
        '/^(?!your? )(?=[a-z])/' => 'you ',
        '/\btheir\b/' => 'your',
        '/ than you(?: do)?$/' => ' than an opponent',
    ];

    /**
     * `controls a creature`, `with no cards in hand`, `whose life total is
     * less than half their starting life total`, as a condition about that player.
     *
     * @param string $said With `with` or `whose`, but without `who`.
     *
     * @return string|null
     */
    private static function whoThat(string $said): ?string
    {
        $you = (string) preg_replace(array_keys(self::SAID_OF_ONE), array_values(self::SAID_OF_ONE), $said);
        $if = match (true) {
            // `controls the most creatures`: also when it is as many as someone else has.
            (bool) preg_match('/^you control the (most|fewest) (.+)$/', $you, $m) => ($what = self::describedKind($m[2])) === null ? null
                : 'NOT counts 1 board '.($m[1] === 'most' ? 'opp' : 'you')." {$what} less board ".($m[1] === 'most' ? 'you' : 'opp')." {$what}",
            (bool) preg_match('/^you control (more|fewer) (.+) than an opponent$/', $you, $m) => ($what = self::describedKind($m[2])) === null ? null
                : 'counts 1 board '.($m[1] === 'more' ? 'you' : 'opp')." {$what} less board ".($m[1] === 'more' ? 'opp' : 'you')." {$what}",
            (bool) preg_match('/^you have (more|fewer) cards in (?:your )?hand than an opponent$/', $you, $m) => $m[1] === 'more' ? 'counts 1 hand you less hand opp' : 'counts 1 hand opp less hand you',
            (bool) preg_match('/^you have (\w+) or more poison counters$/', $you, $m) && is_int($n = self::amount($m[1])) => "counts {$n} poison you",
            $you === "you don't have max speed" => 'NOT speed 4',
            // `didn't discard two nonland cards this way`: fewer of them, if any.
            (bool) preg_match('/^you didn\'t (discard|sacrifice|reveal) (?<many>an?|two|three) (?<what>[^,.]+?)s? this way$/', $you, $m) => ($count = self::countOfDone("{$m['what']}s ".rtrim($m[1], 'e').'ed this way') ?? self::countOfDone("{$m['what']} ".rtrim($m[1], 'e').'ed this way')) === null || ! str_starts_with($count, 'did ') ? null
                : 'NOT counts '.self::amount($m['many'])." {$count}",
            $you === 'you searched your library this way' => 'counts 1 way searched you',
            (bool) preg_match('/^you were dealt (combat )?damage this turn$/', $you, $m) => 'counts 1 '.(isset($m[1]) ? 'struck' : 'hurt').' you',
            // `controlled a permanent destroyed this way`
            (bool) preg_match('/^you controlled an? ([^,.]+?)( (?:destroyed|sacrificed|returned) this way)$/', $you, $m) => ($count = self::quantity("the number of {$m[1]}s you controlled that were".$m[2])) === null ? null : "counts 1 {$count}",
            // `controls four or fewer lands`, and what is asked with `no`.
            (bool) preg_match('/^you don\'t control an? (.+)$/', $you, $m) => ($what = self::describedKind($m[1])) === null ? null : "NOT counts 1 board you {$what}",
            default => null,
        } ?? self::condition($you);

        // What was done `this way` was done by that player.
        return $if === null ? null : (string) preg_replace('/\bdid (\w+)(?= \{)/', 'did $1:you', $if);
    }

    /** Which permanents some words describe, in braces. */
    private static function describedKind(string $words): ?string
    {
        $read = ObjectText::read($words);

        return $read === null || $read['rest'] !== '' || $read['noun'] === 'card' ? null : "{{$read['selector']}}";
    }

    /**
     * `Each opponent who controls an artifact discards a card.`, `CARDNAME
     * deals 2 damage to each player who controls a white creature.`
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function eachWho(string $sentence): ?array
    {
        if (! preg_match('/\beach (?:other )?(?:player|opponent) (?:who|with|whose) /i', $sentence)) {
            return null;
        }
        if (preg_match('/^(?<does>.+ damage to )each (?<who>player|opponent) (?<that>(?:who|with|whose) [^.]+)$/', $sentence, $m)) {
            $if = self::whoThat((string) preg_replace('/^who /', '', $m['that']));
            $found = $if === null ? null : self::sentenceEffects("{$m['does']}each {$m['who']}");

            return $found === null || count($found) !== 1 || $found[0]['type'] !== 'damage' || ! in_array($found[0]['each'] ?? null, ['player', 'opponent'], true) ? null : [$found[0] + ['who' => $if]];
        }
        if (! preg_match('/^(?:Then )?each (?<who>(?:other )?player|opponent) (?<that>(?:who|with|whose) .+)$/i', $sentence, $m)) {
            return null;
        }
        $words = explode(' ', (string) preg_replace('/^who /', '', $m['that']));
        for ($n = count($words) - 1; $n > 1; $n--) {
            if (($if = self::whoThat(rtrim(implode(' ', array_slice($words, 0, $n)), ','))) === null) {
                continue;
            }
            $found = self::doneBy('doing each '.strtolower($m['who']).' '.implode(' ', array_slice($words, $n)).'.');

            // `… may search their library for a basic land card, …`: each of them is asked; see OfferText.
            if ($found === null && $words[$n] === 'may') {
                $found = self::sentenceEffects('Each '.strtolower($m['who']).' '.implode(' ', array_slice($words, $n)));
                $found = $found !== null && count($found) === 1 && $found[0]['type'] === 'unless' && isset($found[0]['each']) && ! isset($found[0]['over'], $found[0]['any']) ? $found : null;
            }

            return $found === null ? null : [$found[0] + ['who' => $if]];
        }

        return null;
    }

    /**
     * How many players there are of whom something is so: `opponent who
     * controls fewer creatures than you`, `player whose life total …`.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function countOfThoseWho(string $text): ?string
    {
        if (! preg_match('/^(?<who>player|opponent)s? (?<that>(?:who|with|whose) .+)$/', $text, $m)) {
            return null;
        }
        // Of several: `opponents who control a creature`.
        $if = self::whoThat((string) preg_replace(['/^who /', '/^control(?= )/', '/^have(?= )/'], ['', 'controls', 'has'], $m['that']));

        return $if === null || str_contains($if, ' + ') ? null : "seats {$m['who']} {$if}";
    }
}
