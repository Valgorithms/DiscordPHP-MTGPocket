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
 * The X of {@see TextParser}: sentences about the X that was paid, with
 * nothing that says what it is, and about X targets.
 *
 * Such a sentence is read with a number in place of its X, as one with
 * `where X is …` is (see {@see AmountText}). The count it then holds is `x`,
 * which {@see Quantities::knowingX()} puts a number for as it resolves.
 *
 * `X target creatures` is read as two target creatures, and what happens to
 * one of them is kept as one effect with `distinctTargets` `X` (and `more`
 * for what else happens to the same one). {@see Game::forX()} makes as many
 * of it as there are targets once X is known. `targets` is the count when X
 * is not one that was paid.
 *
 * @since 0.8.0
 */
trait XText
{
    /** An X that stands for a number, rather than one in a cost or in `mana value X`. */
    private const string LONE_X = '(?<![\w{])(?<!value )(?<!with power )(?<!with toughness )X(?![\w}])';

    /**
     * A sentence with an X that was paid.
     *
     * @param string $sentence Without its period.
     *
     * @return array[]|null
     */
    private static function paidX(string $sentence): ?array
    {
        if (str_contains($sentence, '2ˣ')) {
            return self::withStandIn(str_replace('2ˣ', 'X', $sentence), '2 ^ x');
        }
        if (preg_match('/'.self::LONE_X.'/', $sentence) !== 1) {
            return null;
        }
        if (preg_match('/\bX (?:other )?targets?[ ,]/', "{$sentence} ")) {
            return self::forXTargets($sentence);
        }
        if (str_contains($sentence, 'where X is ')) {
            return null;
        }
        $printed = $sentence;
        // `twice X`, `X plus 2`, `half X …, rounded down`: the same everywhere in the sentence.
        $of = null;
        $sentence = (string) preg_replace('/\b(half X (?:life|cards|[A-Z]\w+ tokens)), rounded (up|down)\b/', '$1', $sentence, -1, $rounded);
        $round = $rounded === 0 ? null : (str_contains($printed, ', rounded up') ? 'up' : 'down');
        $same = true;
        $plain = (string) preg_replace_callback('/\b(?:(twice|three times|five times|half) )?'.self::LONE_X.'(?: (plus|minus) (\w+))?/', function (array $m) use (&$of, &$same, $round): string {
            $n = isset($m[3]) ? self::amount($m[3]) : null;
            $count = match (true) {
                isset($m[3]) => is_int($n) && $m[1] === '' ? 'x '.($m[2] === 'plus' ? '+' : '-')." {$n}" : null,
                ($m[1] ?? '') === 'half' => $round === null ? null : "half_{$round} x",
                ($m[1] ?? '') !== '' => ['twice' => 2, 'three times' => 3, 'five times' => 5][$m[1]].' * x',
                default => 'x',
            };
            $same = $same && $count !== null && ($of ?? $count) === $count;
            $of = $count;

            return 'X';
        }, $sentence);

        return $same && $of !== null ? self::withStandIn($plain, $of) : null;
    }

    /**
     * `… where X is the number of lands you control. If X is 6 or more, …`:
     * what comes after is about the same X, which was not paid.
     *
     * @param array[] $effects
     *
     * @return array[]|null Null when it can't be counted again.
     */
    private static function sameX(array $effects): ?array
    {
        $said = null;
        foreach ($effects as &$effect) {
            if ($said !== null && ($effect['amount'] ?? null) === 'X' && ! isset($effect['xIs'])) {
                [$effect['amount'], $effect['xIs']] = ['#X', 'x'];
            }
            $about = (string) json_encode($effect);
            if ($said !== null && preg_match('/"xPump"|"X"|"(?:xIs|times|ifCondition)":"(?:[^"{]* )?x\b/', $about)) {
                if (isset($effect['xPump']) || str_contains($about, '"X"') || preg_match('/\b(?:target|prior|that|that_many|sacrificed)\b|\b(?:its|earlier):/', $said)) {
                    return null;
                }
                foreach (['xIs', 'times', 'ifCondition'] as $key) {
                    if (is_string($effect[$key] ?? null)) {
                        $effect[$key] = (string) preg_replace('/(?<![\w#,:{])x(?![\w}])/', $said, $effect[$key]);
                    }
                }
            }
            // A count that is written the way it was before there was `xIs`.
            $xIs = $effect['xIs'] ?? $effect['per'] ?? (is_string($effect['amount'] ?? null) && str_contains($effect['amount'], ':') ? $effect['amount'] : null);
            $said = is_string($xIs) && ! preg_match('/(?<![\w#,:{])x(?![\w}])/', $xIs) ? $xIs : $said;
        }

        return $effects;
    }

    /**
     * `Mobilize X, where X is …`: a keyword that counts, as the ability it stands for.
     *
     * @param string $line
     *
     * @return string
     */
    private static function sayingKeywordX(string $line): string
    {
        if (! preg_match('/^(?:CARDNAME has )?(mobilize|firebending|bushido|soulshift|annihilator) X, where X is ([^.]+)\.?$/i', trim((string) preg_replace('/\s*\([^)]*\)/', '', $line)), $m)) {
            return $line;
        }

        return match (strtolower($m[1])) {
            'mobilize' => "Whenever CARDNAME attacks, mobilize X, where X is {$m[2]}.",
            // As with a number: {R} for each.
            'firebending' => "Whenever CARDNAME attacks, add X {R}, where X is {$m[2]}.",
            'bushido' => "Whenever CARDNAME blocks or becomes blocked, it gets +X/+X until end of turn, where X is {$m[2]}.",
            'soulshift' => "When CARDNAME dies, you may return target Spirit card with mana value X or less from your graveyard to your hand, where X is {$m[2]}.",
            'annihilator' => "Whenever CARDNAME attacks, defending player sacrifices X permanents of their choice, where X is {$m[2]}.",
        };
    }

    /** `Destroy X target artifacts`, `tap up to X target creatures, where X is …`. */
    private static function forXTargets(string $sentence): ?array
    {
        $count = null;
        if (preg_match('/^(.+?), one of them for each time CARDNAME was kicked$/', $sentence, $m)) {
            // Beside an X that was paid, which is the amount.
            [$sentence, $count] = [$m[1], '1 + kicked'];
        } elseif (preg_match('/^(.+?),? where X is (.+)$/', $sentence, $m)) {
            // One X only, that of the targets.
            if (($count = self::quantity($m[2])) === null || preg_match('/\b(?:its|earlier):|\b(?:target|prior)\b/', $count) || preg_match_all('/'.self::LONE_X.'/', $m[1]) !== 1) {
                return null;
            }
            $sentence = $m[1];
        }
        // `up to twice X target cards from graveyards`
        $sentence = (string) preg_replace('/\btwice (?=X (?:other )?targets?\b)/', '', $sentence, 1, $twice);
        $two = (string) preg_replace('/\b(up to )?X ((?:other )?targets?\b)/', '$1two $2', $sentence, 1);
        $two = ucfirst($two);
        // What else is X in it was paid too.
        $effects = self::sentenceEffects($two);
        foreach ($effects ?? [] as $at => $effect) {
            if (($effect['distinctTargets'] ?? null) !== 2) {
                continue;
            }
            $one = array_diff_key($effect, ['distinctTargets' => true]);
            // The second target's effects are the first's, one after the other.
            $next = null;
            foreach (array_slice($effects, $at + 1, null, true) as $other => $second) {
                if ($second == $one) {
                    $next = $other;
                    break;
                }
            }
            $length = $next === null ? 0 : $next - $at;
            if ($length === 0 || array_slice($effects, $at + 1, $length - 1) != array_slice($effects, $next + 1, $length - 1)) {
                return null;
            }
            $more = array_slice($effects, $at + 1, $length - 1);
            array_splice($effects, $at, 2 * $length, [['distinctTargets' => 'X'] + ($twice > 0 ? ['twice' => true] : []) + ($more === [] ? [] : ['more' => $more]) + ($count === null ? [] : ['targets' => $count]) + $one]);

            return $effects;
        }

        return null;
    }

    /**
     * A sentence said another way: keywords after the bonus rather than
     * before it, and how long it lasts at the end.
     */
    private static function bonusFirst(string $sentence): string
    {
        $sentence = (string) preg_replace('/^Incubate (\w+) twice\b/', 'Incubate $1, then incubate $1', $sentence);
        // `Until end of turn, target creature gains trample and gets +X/+X, where X is …`
        $sentence = (string) preg_replace('/^Until end of turn, (.+?\bgets? [+-]\w+\/[+-]\w+(?: and gains? [^,]+)?), where X is /', '$1 until end of turn, where X is ', $sentence);

        // `gains flying and trample and gets +1/+1`
        return (string) preg_replace_callback('/\b(gains?|has|have) ((?:(?! and gets? )[^".])+?) and (gets?) ([+-]\w+\/[+-]\w+)(?= until end of turn|, where|$)/', fn (array $m) => "{$m[3]} {$m[4]} and {$m[1]} {$m[2]}", $sentence);
    }
}
