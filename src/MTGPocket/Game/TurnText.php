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
 * Reads who takes extra turns, which phases and steps are added, and which
 * are skipped, for {@see Turns}. Each is swapped for losing an amount of life
 * that stands for it, so it is read wherever a player can lose life; see
 * {@see OutcomeText}.
 *
 * @since 0.8.0
 */
trait TurnText
{
    /** Words {@see withoutTurns()} may swap. */
    private const string TURNS = '/\bextra turns?\b|\badditional (?:combat|main|beginning) phases?\b|\badditional (?:upkeep|end) step\b|\bskips? \w+ next\b/i';

    /** The life lost that stands for extra turns; each adds one. */
    private const int TAKING = 92000;

    /** The life lost that stands for skipping: ten more for each kind, one for each time. */
    private const int SKIPPING = 91000;

    private const array SKIPPED = ['turn', 'untap step', 'draw step', 'combat phase', 'upkeep step'];

    /** The life lost that stands for additional phases. */
    private const int ADDING = 90000;

    private const array ADDED = [
        1 => ['there is an additional combat phase after this phase', ['combat']],
        2 => ['there is an additional combat phase after this phase followed by an additional main phase', ['combat', 'main']],
        3 => ['there are two additional combat phases after this phase', ['combat', 'combat']],
        4 => ['there is an additional beginning phase after this phase', ['beginning']],
        5 => ['there is an additional upkeep step after this step', ['upkeep']],
        6 => ['there is an additional combat phase after the second main phase this turn followed by an additional main phase', ['combat', 'main'], true],
        7 => ['there is an additional main phase after this phase', ['main']],
        8 => ['there is an additional land combat phase after this phase', ['land combat']],
        9 => ['there is an additional end step after this step', ['end step']],
    ];

    /** A line with its turns, phases and steps swapped for losing life. */
    private static function withoutTurns(string $line): string
    {
        if (! preg_match(self::TURNS, $line) || str_contains($line, '"')) {
            return $line;
        }
        // `For each five counters removed this way, take an extra turn after this one.`
        $line = (string) preg_replace('/\bFor each ([^,.]+), take (an extra turn after this one)(?=\.)/', 'Take $2 for each $1', $line);
        // `Only land creatures can attack during that combat phase.`
        $line = (string) preg_replace('/(\bthere is an additional )(combat phase\b[^.]*)\. Only land creatures can attack during that combat phase\./', '$1land $2.', $line);
        // Who does it: `you skip`, `Take`, `target player takes`, `, then take`.
        $says = fn (string $you, string $verb, string $s, int $n): string => $s !== '' ? "loses {$n} life" : (ctype_upper($verb[0]) || $you === 'You ' ? "You lose {$n} life" : "you lose {$n} life");
        $line = (string) preg_replace_callback('/\b([Yy]ou )?([Tt]ake)(s?) (?:an extra turn|(\w+) extra turns) after this one\b(?! for each )/', function (array $m) use ($says): string {
            $n = ($m[4] ?? '') === '' ? 1 : self::amount($m[4]);

            return is_int($n) && $n < 10 ? $says($m[1], $m[2], $m[3], self::TAKING + $n) : $m[0];
        }, $line);
        $line = (string) preg_replace_callback('/\b([Yy]ou )?([Ss]kip)(s?) (?:your|their|his or her) next (?:(\w+) )?('.implode('|', self::SKIPPED).')(s?)\b(?! this turn)/', function (array $m) use ($says): string {
            $n = $m[4] === '' ? 1 : self::amount($m[4]);

            return is_int($n) && $n < 10 ? $says($m[1], $m[2], $m[3], self::SKIPPING + 10 * (int) array_search($m[5], self::SKIPPED, true) + $n) : $m[0];
        }, $line);
        $after = 'after this(?: main| combat)? (?:phase|step)';
        $line = (string) preg_replace_callback(
            "/\\b(?:(?<first>{$after}|after the second main phase this turn), )?(?<there>there(?: is|'s| are)|you get|that player gets) (?<n>an|two) additional (?<what>(?:land )?combat phase|main phase|beginning phase|upkeep step|end step)s?(?<followed>,? followed by an additional main phase)?(?: (?<last>{$after}))?(?<then>,? followed by an additional main phase)?\\b/i",
            function (array $m): string {
                $m += ['followed' => '', 'last' => '', 'then' => ''];
                $when = $m['first'] !== '' ? $m['first'] : $m['last'];
                $said = $when === '' ? '' : ($m['n'] === 'an' ? 'there is an' : 'there are two')." additional {$m['what']}".($m['n'] === 'an' ? '' : 's')
                    .(stripos($when, 'second') !== false ? ' after the second main phase this turn' : (str_ends_with($when, 'step') ? ' after this step' : (str_ends_with($m['what'], ' step') ? ' after this step' : ' after this phase')))
                    .($m['followed'].$m['then'] !== '' ? ' followed by an additional main phase' : '');
                $n = array_search($said, array_combine(array_keys(self::ADDED), array_column(self::ADDED, 0)), true);

                return $n === false ? $m[0] : (ctype_upper($m[0][0]) ? 'You' : 'you').' lose '.(self::ADDING + $n).' life';
            },
            $line
        );

        // `At the beginning of that combat, untap …`: of the one that comes next.
        return str_replace('At the beginning of that combat, ', 'At the beginning of the next combat this turn, ', $line);
    }

    /**
     * As many turns as something counts: `Take an extra turn after this one
     * for each …`, `Target opponent skips their next X turns, where X is …`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function turnsCounted(string $sentence): ?array
    {
        if (preg_match('/^take an extra turn after this one for each (.+)$/i', $sentence, $m) && ($n = self::numberOf($m[1])) !== null) {
            return [['type' => 'extra_turn', 'turns' => '#X', 'xIs' => $n]];
        }
        // `you get that many additional upkeep steps after this phase`
        if (preg_match('/^(?:you get|there are) X additional upkeep steps after this (?:phase|step), where X is (.+)$/i', $sentence, $m) && ($n = self::quantity($m[1])) !== null) {
            return [['type' => 'phases', 'phases' => ['upkeep'], 'many' => '#X', 'xIs' => $n]];
        }
        if (strtolower($sentence) === 'take an extra turn without an untap step after this one') {
            return [['type' => 'extra_turn', 'skips' => 'untap step']];
        }
        if (! preg_match('/^(.+? )?skips? (?:your|their) next X ('.implode('|', self::SKIPPED).')s, where X is (.+)$/i', $sentence, $m) || ($n = self::quantity($m[3])) === null) {
            return null;
        }
        $who = self::plainSentence(trim($m[1]) === '' ? 'You lose 1 life' : "{$m[1]}loses 1 life");

        return $who === null || count($who) !== 1 || $who[0]['type'] !== 'lose_life' ? null
            : [['type' => 'skip', 'what' => $m[2], 'turns' => '#X', 'xIs' => $n] + array_diff_key($who[0], ['type' => true, 'amount' => true])];
    }

    /**
     * What an amount of life lost stands for, if it does.
     *
     * @return array{0: string, 1: array}|null In words, as `you` do it, and as an effect.
     */
    private static function deedOfLife(int $n): ?array
    {
        if (isset(self::DEEDS_OF_LIFE[$n])) {
            return self::DEEDS_OF_LIFE[$n];
        }
        if ($n < self::ADDING) {
            return self::$ownChoices[$n - self::OWN_CHOICES] ?? null;
        }
        $of = $n % 1000;
        $times = $n % 10;

        return match (true) {
            $n > self::TAKING && $n < self::TAKING + 10 => ['take '.($times === 1 ? 'an extra turn' : "{$times} extra turns").' after this one', ['type' => 'extra_turn'] + ($times === 1 ? [] : ['turns' => $times])],
            $n > self::SKIPPING && $times > 0 && isset(self::SKIPPED[intdiv($of, 10)]) && $n < self::TAKING => [
                'skip '.($times === 1 ? '' : "{$times} times ").'the next '.self::SKIPPED[intdiv($of, 10)], ['type' => 'skip', 'what' => self::SKIPPED[intdiv($of, 10)]] + ($times === 1 ? [] : ['turns' => $times]),
            ],
            $n > self::ADDING && $n < self::SKIPPING && isset(self::ADDED[$of]) => [self::ADDED[$of][0], ['type' => 'phases', 'phases' => self::ADDED[$of][1]] + (isset(self::ADDED[$of][2]) ? ['late' => true] : [])],
            default => null,
        };
    }
}
