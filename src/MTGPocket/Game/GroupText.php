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
 * Reads what is done to all of what a chosen player controls: `Tap all
 * creatures target player controls`, `… deals 2 damage to target player and
 * each creature that player controls`, `Draw a card for each tapped creature
 * target opponent controls`. The sentence is read as if it said `you
 * control`, and then says whose instead: the term `seat_is_AIMED`, which
 * Game::toWhom() fills in once the player is known.
 *
 * @since 0.8.0
 */
trait GroupText
{
    /** The term for what the player that was chosen controls. */
    private const string AIMED = 'seat_is_AIMED';

    /** Whose something is when it is the one opponent there is; see ofOneOpponent(). */
    private const string OF_OPPONENT = '/\b(?:that player|that opponent|defending player|they) controls?\b/';

    /** What only an opponent does or goes through. */
    private const string OF_ONE = '/^(?:[^—"]+ — )?(?:Whenever [^,"]*?\bdeals? combat damage to (?:a player|an opponent)\b|At the beginning of each opponent\'s |Whenever an opponent |Whenever [^,"]*?\battacks?\b)/u';

    /** Whose a group is, as a sentence says it. */
    private const string WHOSE = '/^(?<before>.*\S) (?:(?<target>target (?:player|opponent)) controls|(?:that player|that opponent|they) controls?)\b(?<after>.*)$/';

    /**
     * A sentence about all of what a player controls, who is chosen for it or was before.
     *
     * @param string  $sentence
     * @param array[] $before   What came before, when that is where the player was chosen.
     *
     * @return array[]|null
     */
    private static function groupOfPlayer(string $sentence, array $before = []): ?array
    {
        if (! preg_match(self::WHOSE, $sentence, $m) || preg_match('/\b(?:you control|target)\b/', $m['before'].$m['after'])) {
            return null;
        }
        $aimed = array_values(array_filter($before, fn (array $effect) => isset($effect['target'])));
        if ($m['target'] === '' && ($aimed === [] || ! preg_match('/^\??(?:player|opponent)(?:_or_(?:planeswalker|battle))?$/', (string) end($aimed)['target']))) {
            return null;
        }
        // Some sentences are only said of what is yours, others only of what is theirs.
        foreach (['you control' => 'you', 'your opponents control' => 'opp'] as $words => $who) {
            $read = self::sentenceEffects("{$m['before']} {$words}{$m['after']}");
            $whose = 0;
            foreach ($read ?? [] as $i => $effect) {
                if (($read[$i] = self::ofAimed($effect, $who, $whose)) === null) {
                    continue 2;
                }
            }
            if ($whose > 0) {
                return [...$m['target'] === '' ? [] : [['type' => 'chosen', 'target' => substr($m['target'], 7)]], ...$read];
            }
        }

        return null;
    }

    /** An effect with the chosen player's where it says `you` or `opp`. */
    private static function ofAimed(array $effect, string $who, int &$whose): ?array
    {
        if (isset($effect['target']) || isset($effect['sameTarget'])) {
            return null;
        }
        $was = $whose;
        $creatures = $who === 'you' ? ['yours'] : ['opponents', 'theirs', 'creature_opponents', "all creatures you don't control", 'all creatures your opponents control'];
        if (in_array($effect['each'] ?? $effect['all'] ?? null, $creatures, true)) {
            $effect = ['all' => 'creature&'.(($effect['other'] ?? false) ? 'other&' : '').self::AIMED] + array_diff_key($effect, ['each' => true, 'other' => true]);
            $whose++;
        }
        if ($who === 'you' && preg_match('/^yours:([\w:|&]+)$/', (string) ($effect['per'] ?? ''), $m) && ! isset($effect['times'])) {
            $effect = ['times' => "board all {{$m[1]}&".self::AIMED.'}'] + array_diff_key($effect, ['per' => true]);
            $whose++;
        }
        foreach (array_intersect_key($effect, ['all' => true, 'of' => true, 'times' => true, 'xIs' => true]) as $key => $value) {
            if (is_string($value)) {
                $effect[$key] = (string) preg_replace(
                    ["/\\bboard {$who} \\{([^}]+)\\}/", "/(?<=[&{]){$who}(?=[&}]|$)|^{$who}(?=&)/"],
                    ['board all {$1&'.self::AIMED.'}', self::AIMED],
                    $value,
                    -1,
                    $n
                );
                $whose += $n;
            }
        }

        return $whose === $was ? $effect : ['sameTarget' => true, 'theirs' => 'group'] + $effect;
    }

    /**
     * A line about what `that player` controls, when that can only be the opponent: there are two players. For each
     * of them, it is done to what each controls.
     */
    private static function ofOneOpponent(string $line): string
    {
        if (! preg_match(self::OF_OPPONENT, $line) || str_contains($line, '"')) {
            return $line;
        }
        $line = (string) preg_replace_callback(
            '/\b(for each player, )((?:destroy|exile|tap|goad) )(up to one (?:other )?target [^.,]+?) that player controls(?= until CARDNAME leaves|\.)([^.]*)/i',
            fn (array $m) => ($m[1][0] === 'F' ? ucfirst($m[2]) : $m[2])."{$m[3]} you control{$m[4]}. ".ucfirst($m[2])."{$m[3]} an opponent controls{$m[4]}",
            $line
        );
        $each = preg_match('/\bfor each opponent, [^.]*\b(?:that player|that opponent|they) controls?\b/i', $line) === 1;
        if ($each) {
            $line = (string) preg_replace_callback('/\b(for each opponent, )(\w)/i', fn (array $m) => $m[1][0] === 'F' ? ucfirst($m[2]) : $m[2], $line, 1);
            // One opponent, so one target.
            $line = preg_match('/\bup to one target\b/', $line) ? (string) preg_replace('/\bthey become ([A-Z][a-z]+)s in addition to their other types and gain /', 'it becomes a $1 in addition to its other types and gains ', $line) : $line;
            $line = preg_match('/\bup to one target\b/', $line) ? str_replace(['each of those creatures', 'those creatures', 'Those creatures', 'They gain ', 'they gain '], ['that creature', 'that creature', 'That creature', 'It gains ', 'it gains '], $line) : $line;
        }
        if (! $each && ! preg_match(self::OF_ONE, $line)) {
            return $line;
        }
        $whose = preg_match('/\battacks?\b[^,]*,/', $line) && ! $each ? 'defending player' : 'that player|that opponent|defending player|they';

        return (string) preg_replace(
            ["/\b((?:each|all|number of) [^.,]+?) (?:{$whose}) controls?\b/", "/\b((?:target|an?) [^.,]+?) (?:{$whose}) controls?\b/", "/\bif (?:{$whose}) controls?\b/"],
            ['$1 your opponents control', '$1 an opponent controls', 'if an opponent controls'],
            $line
        );
    }
}
