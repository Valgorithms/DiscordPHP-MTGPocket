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
 * Reads what is done as a permanent enters: `As this creature enters, exile a
 * creature card from your graveyard.`, devour, riot and unleash.
 *
 * It is a list of effects like any other, kept apart as `asEnters`, which
 * {@see Entering} does before the permanent is there. What it enters with
 * because of them is the effect `as_enters`.
 *
 * @since 0.8.0
 */
trait EnteringText
{
    /**
     * `As CARDNAME enters, mill four cards.`, `… sacrifice any number of
     * creatures. It enters with twice that many +1/+1 counters on it.`
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function asItEnters(string $line, array &$result): bool
    {
        if (preg_match('/^devour .+$/i', rtrim($line, '.')) && ($effects = self::devours($line)) !== null) {
            array_push($result['asEnters'], ...$effects);

            return true;
        }
        if (! preg_match('/^(?:[^."—]+ — )?As CARDNAME enters(?: the battlefield)?, (?<does>.+)$/', $line, $m)) {
            return false;
        }
        if ($m['does'] === 'choose a creature you control it could be attached to. If you do, it enters attached to that creature.') {
            $result['keywords'][] = 'enters attached';

            return true;
        }
        // A type or a color that is chosen is read by ChoiceText, with a line for what follows.
        if (preg_match('/^(?:you may )?choose /', $m['does'])) {
            // `choose another creature you control`: which one it is, is kept for its other abilities.
            $choice = self::choosingSome(ucfirst(str_replace('another ', 'a ', rtrim($m['does'], '.'))));
            if ($choice === null || ($choice[0][0]['by'] ?? 'all') !== 'all' || ! ($choice[0][0]['you'] ?? false)) {
                return false;
            }
            array_push($result['asEnters'], ...$choice[0], ...[['type' => 'keep_chosen']]);

            return true;
        }
        // Molten Sentry: what it is, is said by ChoiceText::rechosen().
        if (self::$requoted !== null && preg_match('/^(flip a coin[^.]*\. )If the coin comes up heads, CARDNAME enters as an? ([^.]+)\. If it comes up tails, CARDNAME enters as an? ([^.]+)\.$/', $m['does'], $n) && ($flip = self::effects(ucfirst(trim($n[1])))) !== null) {
            array_push($result['asEnters'], ...$flip, ...[
                ['type' => 'as_enters', 'word' => $n[2], 'ifCondition' => 'counts 1 way heads any'], ['type' => 'as_enters', 'word' => $n[3], 'ifCondition' => 'counts 1 way tails any'],
            ]);

            return true;
        }
        // `twice that many`: of what is sacrificed.
        $does = (string) preg_replace_callback(
            '/(\bsacrifice any number of [^.]+\. (?:If you do, )?(?:it|CARDNAME) enters with )(?:(twice|three times) )?that many (\S+) counters on it(?=\.$)/',
            fn (array $n) => $n[1].(['twice' => 'two', 'three times' => 'three'][$n[2]] ?? 'a')." {$n[3]} counter".($n[2] === '' ? '' : 's').' on it for each permanent sacrificed this way',
            $m['does']
        );
        $does = (string) preg_replace(
            [
                // Any number can be none.
                '/^you may (?=(?:sacrifice|exile|reveal|discard) any number of )/',
                '/^((?:sacrifice|exile|reveal|discard) any number of [^.]+\. )If you do, (?=(?:it|CARDNAME) enters with )/',
                // `It enters with four +1/+1 counters on it.`: put on something that is not there yet.
                '/\b(?:it|CARDNAME) enters with ([^.]+? counters?) on it\b/',
                '/(?<=\. )It enters with ([^.]+? counters?) on it\b/',
                '/^if (?:it|CARDNAME) was kicked, ([^.]+)\.$/',
            ],
            ['', '$1', 'put $1 on CARDNAME', 'Put $1 on CARDNAME', 'If CARDNAME was kicked at all, $1.'],
            $does
        );
        $effects = self::effects(ucfirst((string) preg_replace_callback('/(?<=\. )put /', fn () => 'Put ', $does)));
        if ($effects === null || ($effects = self::beforeItEnters($effects)) === null) {
            return false;
        }
        array_push($result['asEnters'], ...$effects);

        return true;
    }

    /**
     * `CARDNAME enters with a counter on it for each creature that convoked it.`,
     * `If X is 2 or less, it enters tapped.`: counted as it enters, for
     * whatever amount and condition is read.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function entersAsSaid(string $line, array &$result): bool
    {
        if (! preg_match('/^(?<if>If [^.,]+, )?(?:CARDNAME|it) enters (?:tapped|with (?<n>an?|X|a number of|[a-z]+)(?: additional)? (?<kind>\S+(?: \S+)?) (?<s>counters?) on it(?<for> [^.]+)?)\.$/', $line, $m) || str_contains($line, 'target')) {
            return false;
        }
        $does = isset($m['n']) ? "put {$m['n']} {$m['kind']} {$m['s']} on CARDNAME".preg_replace('/\bit\b/', 'CARDNAME', $m['for'] ?? '') : 'tap CARDNAME';
        $effects = self::effects(ucfirst($m['if'].$does).'.');
        if ($effects === null || ($effects = self::beforeItEnters($effects)) === null) {
            return false;
        }
        array_push($result['asEnters'], ...$effects);

        return true;
    }

    /**
     * `the chosen creature`, of a card that chose one as it entered (or once
     * it had), as one `picked with CARDNAME`: a description like any other,
     * which {@see ObjectText} reads, so everything can be about it.
     *
     * @param string $text
     *
     * @return string
     */
    private static function pickedInWords(string $text): string
    {
        // Zenos yae Galvus: what its trigger chooses, another ability waits for.
        if (preg_match('/^When the chosen (?:creature|permanent) /m', $text)) {
            $text = (string) preg_replace(
                '/^((?:[^".\n]+ — )?When CARDNAME enters, choose an? [^.\n]+\. )(Until end of turn, )creatures other than CARDNAME and the chosen creature (get [^.\n]+)\.$/mu',
                '$1CARDNAME remembers it. Other creatures not picked with CARDNAME $3 until end of turn.',
                $text
            );
        } elseif (! preg_match('/^As CARDNAME enters, (?:you may )?choose an?(?:other)? (?:\w+ )?(?:creature|permanent)\b/m', $text)) {
            return $text;
        }

        return (string) preg_replace(
            [
                '/^When the chosen (creature|permanent) /m',
                '/(?<=^|: )The chosen (creature|permanent) (?=gets |has |gains )/m',
                '/\bsacrifice the chosen (creature|permanent)\b/',
                '/^Activated abilities of the chosen (creature|permanent) /m',
                '/\ball activated abilities of the chosen (creature|permanent)\b/',
            ],
            ['When a $1 picked with CARDNAME ', 'Each $1 picked with CARDNAME ', 'sacrifice all $1s you control picked with CARDNAME', 'Activated abilities of $1s picked with CARDNAME ', 'all activated abilities of all $1s picked with CARDNAME'],
            $text
        );
    }

    /**
     * What a permanent enters with said one line at a time: `… with a counter
     * on it for each Elf and a counter on it for each Goblin.`, `… with X
     * counters on it. If X is 5 or more, it enters with …`
     *
     * @param string $text
     *
     * @return string
     */
    private static function entersInWords(string $text): string
    {
        $text = (string) preg_replace('/^(CARDNAME enters with an? \S+ counter on it for each [^.\n]+?) and (an? \S+ counter on it for each [^.\n]+\.)$/m', "$1.\nCARDNAME enters with $2", $text);
        $text = (string) preg_replace('/^(CARDNAME enters with [^.\n"]+ on it\b[^.\n"]*\.) (If [^.\n"]+, it enters (?:with|tapped))/m', "$1\n$2", $text);

        // `Return target artifact or creature card … to the battlefield. If a creature enters this way, …`; an ability word on a line of its own.
        $text = str_replace('If a creature enters this way, it enters with ', "If it's a creature, it enters with ", $text);
        $text = (string) preg_replace('/^(Put target [^.\n]+ onto the battlefield[^.\n]*\.)\n[A-Z][\w ]+ — (?=If [^.\n]+, that creature enters with [^.\n]+\.$)/mu', '$1 ', $text);
        // `If X is 5 or more, it enters with an additional X +1/+1 counters on it.`, and two players have one opponent each.
        $text = (string) preg_replace(
            ['/\b(it enters with) an additional X (?=\S+ counters on it\.)/', '/^As CARDNAME enters, choose an opponent\. (CARDNAME enters with [^.\n]+ on it for each [^.\n]+?) that player controls\.$/m'],
            ['$1 X additional ', '$1 your opponents control.'],
            $text
        );

        // `CARDNAME enters with six +1/+1 counters on it. It escapes with twelve +1/+1 counters on it instead.`: with six more.
        return (string) preg_replace_callback('/^(CARDNAME enters with (\w+) \+1\/\+1 counters on it\.) It escapes with (\w+) \+1\/\+1 counters on it instead\.$/m', function (array $m): string {
            $more = (int) self::amount($m[3]) - (int) self::amount($m[2]);

            return $more > 0 ? "{$m[1]}\nCARDNAME escapes with {$more} +1/+1 counters on it." : $m[0];
        }, $text);
    }

    /**
     * Effects as they are done before the permanent is there, or null when
     * they need it to be, or have a target.
     *
     * @param array[] $effects
     *
     * @return array[]|null
     */
    private static function beforeItEnters(array $effects): ?array
    {
        foreach ($effects as $i => $effect) {
            if (isset($effect['target'])) {
                return null;
            }
            foreach (['then', 'else'] as $part) {
                if (isset($effect[$part]) && ($effects[$i][$part] = self::beforeItEnters($effect[$part])) === null) {
                    return null;
                }
            }
            if (($effect['self'] ?? false) !== false) {
                if (! in_array($effect['type'], ['counters', 'tap'], true)) {
                    return null;
                }
                $effects[$i] = ['type' => 'as_enters'] + ($effect['type'] === 'tap' ? ['tapped' => true] : []) + array_diff_key($effect, ['self' => true]);
            }
        }

        return $effects;
    }

    /**
     * Devour (rule 702.82): `Devour 2`, `Devour land 3`, `Devour X, where X is
     * the number of creatures devoured this way`.
     *
     * @param string $keyword
     *
     * @return array[]|null
     */
    private static function devours(string $keyword): ?array
    {
        if (! preg_match('/^devour (?:(?<what>[a-z]+) )?(?:(?<n>\d+)|X, where X is the number of creatures devoured this way)\.?$/i', $keyword, $m)
            || ($kind = ($m['what'] ?? '') === '' ? 'creature' : self::whatFits($m['what'], false)) === null) {
            return null;
        }

        return [
            ['type' => 'edict', 'you' => true, 'do' => 'devour', 'kind' => $kind, 'amount' => 99, 'upTo' => true],
            ['type' => 'as_enters', 'amount' => '#X', 'xIs' => ($m['n'] ?? '') === '' ? 'devoured {any}' : "{$m['n']} * devoured {any}"] + (($m['n'] ?? '') === '' ? ['times' => 'devoured {any}'] : []),
        ];
    }
}
