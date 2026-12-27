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
 * Reads coins and dice: `Flip a coin. If you win the flip, …`, `Flip five
 * coins`, `Roll a d20` with the table of its results under it.
 *
 * The effects are `flip` and `roll`. What came of them is counted as `way
 * won_flip any`, `way lost_flip any`, `way heads any`, `way tails any` and
 * `way rolled any`, as what else was done so far is ({@see ThisWayText}), and
 * every condition and amount is one of these counts. {@see Chance} flips and
 * rolls.
 *
 * @since 0.8.0
 */
trait ChanceText
{
    /** What the engine is told by a permanent that changes how its controller flips and rolls; asked by {@see Chance}. */
    private const array LUCK = [
        '/^If you would flip a coin, instead flip two coins and ignore one\.$/' => 'flips one more',
        '/^If you would roll one or more dice, instead roll that many dice plus one and ignore the lowest roll\.$/' => 'rolls one more',
        '/^The first time you flip one or more coins each turn, those coins come up heads and you win those flips\.$/' => 'first flips are won',
    ];

    private const array DICE = ['four' => 4, 'six' => 6, 'eight' => 8, 'ten' => 10, 'twelve' => 12, 'twenty' => 20];

    /** A row of the table under `Roll a d20.` */
    private const string ROLLED = '(?<!\S)(\d+)(?:—(\d+))? \| ';

    /**
     * A card's lines, with the table of a die in the line that rolls it, and
     * said of coins whether they are only looked at: `If it comes up heads`
     * is no flip that is won.
     *
     * @param string[] $lines
     *
     * @return string[]
     */
    private static function withResults(array $lines): array
    {
        $whole = [];
        foreach ($lines as $line) {
            $last = array_key_last($whole);
            if ($last !== null && preg_match('/^'.self::ROLLED.'/', $line) && preg_match('/^(?<rolls>.*\b[Rr]oll a d\d+\b[^.]*\.(?: If the result is 0 or less, [^.|]+\.)?(?: '.self::ROLLED.'.+?)*)(?<limit> Activate only [^.|]+\.)?$/s', $whole[$last], $m)) {
                // `1 | Trapped! — You lose 3 life.`: the name is flavor.
                $whole[$last] = "{$m['rolls']} ".preg_replace('/ \| [A-Z][\w\'! ]* — /u', ' | ', $line).($m['limit'] ?? '');

                continue;
            }
            // `For each flip you won, create a token that's a copy of that creature.`
            $line = (string) preg_replace("/\bFor each (flip you won|flip you win), create a token that's a copy of ([^.,]+)\./", 'Create X tokens that are copies of $2, where X is the number of $1.', $line);
            // Mana Clash: `each player whose coin comes up tails`, wherever that is not a creature's coin.
            $line = (string) preg_replace('/\beach player whose coin (?:comes|came) up (heads|tails)\b/', 'each player who got a coin that came up $1', $line);
            $whole[] = preg_match('/\b(?:comes?|came) up (?:heads|tails)\b/', $line) ? (string) preg_replace('/\b([Ff]lips? (?:\w+|that many) coins?)\b(?! for show)/', '$1 for show', $line) : $line;
        }

        return $whole;
    }

    /**
     * A sentence that flips coins or rolls a die.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function byChance(string $sentence): ?array
    {
        if (preg_match('/^flip (?:(?<until>a coin until you lose a flip)|(?<n>\w+|that many) coins?(?<show> for show)?(?: for each (?<all>.+))?)$/i', $sentence, $m, PREG_UNMATCHED_AS_NULL)) {
            $flip = ['type' => 'flip'] + ($m['show'] === null ? [] : ['show' => true]);
            if ($m['until'] !== null) {
                return [$flip + ['until' => true]];
            }
            if ($m['all'] !== null) {
                // `each creature that isn't a Demon, Devil, or Imp`
                $said = (string) preg_replace_callback("/^(\w+) that isn't an? ([A-Z][\w, ]+)$/", fn (array $m) => implode(', ', array_map(fn (string $type) => "non-{$type}", preg_split('/,? or |, /', $m[2])))." {$m[1]}", $m['all']);
                $all = self::whatFits($said);

                return $all === null || strtolower($m['n']) !== 'a' ? null : [$flip + ['all' => $all]];
            }
            $n = match (true) {
                $m['n'] === 'X' => 'X',
                $m['n'] === 'that many' => 'chosen_number',
                default => self::amount(strtolower($m['n'])),
            };

            return $n === null ? null : [$flip + (is_string($n) && $n !== 'X' ? ['amount' => '#X', 'xIs' => 'chosen_number'] : ['amount' => $n])];
        }
        // `Target opponent guesses whether a card with that name is in your hand.`: a condition, and what they say of it.
        if (preg_match('/^(?<who>target opponent|an opponent|that player) guesses whether (?<what>.+)$/i', $sentence, $m)) {
            $what = (string) preg_replace_callback('/\bis greater than (\d+)$/', fn (array $n) => 'is '.((int) $n[1] + 1).' or greater', $m['what']);
            $what = (string) preg_replace([
                '/^a card with (?:that|the chosen) name is in your hand$/',
                "/^the (?:chosen )?card's mana value is (\\d+) or greater$/",
                '/^the top card of your library is the chosen kind$/',
            ], ['counts 1 held you {called_is_#names,chosen}', 'counts 1 did chosen {mv_ge_$1}', 'top {kind_is_chosen}'], $what, 1, $known);

            return $known === 0 ? null : [['type' => 'guess', 'is' => $what] + (strtolower($m['who']) === 'target opponent' ? ['target' => 'opponent'] : [])];
        }
        // `Choose a card in your hand.`: only its player knows which.
        if (preg_match('/^choose a card in your hand$/i', $sentence)) {
            return [['type' => 'edict', 'do' => 'choose', 'zone' => 'hand', 'you' => true, 'kind' => 'any', 'amount' => 1]];
        }
        // `Roll a six-sided die`
        $sentence = (string) preg_replace_callback('/^roll an? (four|six|eight|ten|twelve|twenty)-sided die$/i', fn (array $m) => 'Roll a d'.self::DICE[strtolower($m[1])], $sentence);
        if (preg_match('/^roll a d(?<sides>\d+)(?: and subtract (?<less>.+))?$/i', $sentence, $m)) {
            $less = isset($m['less']) ? self::quantity($m['less']) : null;

            return isset($m['less']) && $less === null ? null : [['type' => 'roll', 'sides' => (int) $m['sides']] + ($less === null ? [] : ['less' => '#X', 'xIs' => $less])];
        }
        // `Destroy each creature whose coin comes up tails.`
        if (preg_match('/^(?<does>\w+) each (?<what>creature|permanent) whose coin comes up (?<face>heads|tails)$/i', $sentence, $m)) {
            $does = self::effects("Choose target creature. {$m['does']} it.");

            return count($does ?? []) !== 2 || ! ($does[1]['sameTarget'] ?? false) ? null
                : [['type' => 'each_done', 'did' => "did {$m['face']} {{$m['what']}}", 'effects' => [$does[1]]]];
        }

        return null;
    }

    /**
     * What a text that rolls a die reads as with the table of its results:
     * each row is what happens if the result is one of its numbers.
     *
     * @param string $text
     *
     * @return array[]|null
     */
    private static function rolledEffects(string $text): ?array
    {
        if (! str_contains($text, ' | ') || ! preg_match('/^(?<rolls>[^|]*\broll a d\d+\b[^.|]*\.(?: If the result is 0 or less, [^.|]+\.)?) (?<rows>\d+(?:—\d+)? \| .+)$/is', $text, $m) || ($effects = self::effects($m['rolls'])) === null) {
            return null;
        }
        preg_match_all('/'.self::ROLLED.'(.+?)(?= \d+(?:—\d+)? \| |$)/s', $m['rows'], $rows, PREG_SET_ORDER);
        $before = count($effects);
        // `Create two of those tokens.`: as the row before made one.
        $made = preg_match('/^Create an? ([^."]+ token)\.$/', $rows[0][3] ?? '', $one) ? $one[1] : null;
        foreach ($rows as [, $from, $to, $does]) {
            // `Create one of those tokens.`, however long the row before says what they are.
            $does = preg_match('/^Create one of those tokens\.(?=$| )/', $does, $one) ? $rows[0][3].substr($does, strlen($one[0])) : $does;
            $does = $made === null ? $does : (string) preg_replace('/^Create (\w+) of those tokens\.$/', "Create \$1 {$made}s.", $does);
            // `It gets +1/+0 until end of turn.`: with nothing chosen before, that is the card itself.
            $does = array_column($effects, 'target') === [] ? (string) preg_replace('/^It (?=gets |gains )/', 'CARDNAME ', $does) : $does;
            $all = self::effects("{$m['rolls']} {$does}");
            // `Choose target creature you control. Roll a d20. … Create a token that's a copy of that creature.`: the die is between the two.
            if ($all === null && preg_match('/^(Choose target [^.]+\.) Roll a d\d+\.$/i', $m['rolls'], $aim) && ($about = self::effects("{$aim[1]} {$does}")) !== null && ($about[0]['type'] ?? null) === 'chosen') {
                $all = [...array_slice($effects, 0, $before), ...array_slice($about, 1)];
            }
            if ($all === null || array_slice($all, 0, $before) != array_slice($effects, 0, $before)) {
                return null;
            }
            $if = "counts {$from} way rolled any AND NOT counts ".((int) ($to === '' ? $from : $to) + 1).' way rolled any';
            foreach (array_slice($all, $before) as $effect) {
                $also = $effect['ifCondition'] ?? null;
                if ($also !== null && preg_match('/^ELSE | OR /', $also)) {
                    return null;
                }
                $effects[] = ['ifCondition' => $also === null ? $if : "{$if} AND {$also}"] + $effect;
            }
        }

        return $effects;
    }

    /**
     * A condition on what came of coins or dice.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function chanceCondition(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/^you (?:(?<win>win|won)|lose|lost) (?:(?<n>the|a|\w+) flips?|(?<more>\w+) or more flips)(?: this way)?$/', $text, $m, PREG_UNMATCHED_AS_NULL) => ($n = $m['more'] !== null ? self::amount($m['more']) : (in_array($m['n'], ['the', 'a'], true) ? 1 : self::amount($m['n']))) === null ? null
                : "counts {$n} way ".($m['win'] !== null ? 'won' : 'lost').'_flip any',
            (bool) preg_match('/^(?:they|that player|the player|your opponent) guessed (right|wrong)$/', $text, $m) => "counts 1 way guessed_{$m[1]} any",
            (bool) preg_match('/^(?:it|the coin|(?<both>both coins)) comes? up (?<face>heads|tails)$/', $text, $m, PREG_UNMATCHED_AS_NULL) => 'counts '.($m['both'] === null ? 1 : 2)." way {$m['face']} any",
            (bool) preg_match('/^you got a coin that came up (heads|tails)$/', $text, $m) => "counts 1 way {$m[1]} you",
            (bool) preg_match('/^a coin came up (heads|tails) this way$/', $text, $m) => "counts 1 way {$m[1]} any",
            // Fiery Gambit.
            (bool) preg_match('/^you won (\w+) or more flips and lost none$/', $text, $m) && is_int($n = self::amount($m[1])) => "counts {$n} way won_flip any AND NOT counts 1 way lost_flip any",
            (bool) preg_match('/^any of those results was (\d+) or higher$/', $text, $m) => "counts {$m[1]} that_many",
            (bool) preg_match('/^the result is (\d+)$/', $text, $m) => "counts {$m[1]} way rolled any AND NOT counts ".((int) $m[1] + 1).' way rolled any',
            (bool) preg_match('/^the result is (\d+) or (?:(?<more>higher|greater|more)|less)$/', $text, $m) => isset($m['more']) ? "counts {$m[1]} way rolled any" : 'NOT counts '.((int) $m[1] + 1).' way rolled any',
            default => null,
        };
    }

    /**
     * How many coins came up as is said, or what a die came up as.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function amountByChance(string $text): ?string
    {
        return match (true) {
            (bool) preg_match('/^(?:the number of )?(?:flips?|coin flips?) you (?:(win|won)|lose|lost)(?: this way)?$/', $text, $m) => 'way '.(isset($m[1]) ? 'won' : 'lost').'_flip any',
            (bool) preg_match('/^(?:the number of )?coins? that (?:comes?|came) up (heads|tails)$/', $text, $m) => "way {$m[1]} any",
            $text === 'the result' => 'way rolled any',
            default => null,
        };
    }
}
