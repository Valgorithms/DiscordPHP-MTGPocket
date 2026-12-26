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
 * Reads abilities with modes, whatever comes before `choose one —`.
 *
 * An activated ability is one ability for each mode with the same cost, as
 * its mode is chosen when it is activated. For a triggered one, choosing
 * stands in the line as something simple to do while the rest of the line is
 * read; then the modes are put in its place, as `modes` and `choose`:
 *
 * - `min` and `max`, how many; `max` may be a count, or `X`;
 * - `unchosen`: `turn` or `ever`, for `one that hasn't been chosen`;
 * - `none`: or none of them, for `you may choose two`;
 * - `random`: chosen at random;
 * - `apart`: each mode has to target a different player;
 * - `more`: how many under a condition; see {@see otherModes()};
 * - `worth`: what each mode counts for, when it is not one.
 *
 * @since 0.8.0
 */
trait ModesText
{
    /** Stands for choosing, with the place of what is chosen: `you gain 98701 life`. */
    private const int CHOOSES_MODES = 98700;

    /** What an activated ability that is one mode of several is marked with. */
    public const string AS_A_MODE = ' Activate only as a mode.';

    /** How many are chosen, or which. */
    private const string HOW_MANY = "one or both|one or more|one that hasn't been chosen(?: this turn)?|one at random|up to X, where X is [^—]+?|(?:up to )?(?:one|two|three|X)|any number";

    /**
     * `{1}, Sacrifice CARDNAME: Choose one —` with its modes, as one line for each.
     *
     * @param string $text
     *
     * @return string
     */
    private static function eachModeForItsCost(string $text): string
    {
        return (string) preg_replace_callback('/^(?<cost>[^\n:•"]+: )Choose (?<how>one(?: that hasn\'t been chosen(?: this turn)?)?)(?: —|\.(?: X is (?<x>[^\n.]+)\.)?(?<limits>(?: Activate only [^\n.]+\.)*))(?<modes>(?:\n• [^\n]+)+)/mu', function (array $m): string {
            // `Choose one. X is the number of spells you've cast this turn.`
            $x = ($m['x'] ?? '') === '' ? '' : ", where X is {$m['x']}.";
            // `Choose one. Activate only once each turn.`: once for all of them together.
            $limit = preg_replace('/ (once(?: each turn)?)(?=\.| and only)/', ' $1 and only one of them', $m['limits'] ?? '').match ($m['how']) {
                'one' => '',
                'one that hasn\'t been chosen' => ' Activate only once.',
                default => ' Activate only once each turn.',
            };
            // That a mode was chosen matters to who asks for a dilemma; see TextParser::activated().
            $limit = $limit === '' ? self::AS_A_MODE : substr($limit, 0, -1).' and only as a mode.';

            return implode("\n", array_map(fn (string $mode) => $m['cost'].($x === '' ? self::withoutItsName($mode) : rtrim(self::withoutItsName($mode), '.').$x).$limit, explode("\n• ", substr($m['modes'], strlen("\n• ")))));
        }, $text);
    }

    /** A line without what {@see eachModeForItsCost()} marked it with, as players see it. */
    public static function withoutMark(string $line): string
    {
        return str_replace([self::AS_A_MODE, ' and only as a mode.'], ['', '.'], $line);
    }

    /** `Hail — Return up to one target creature …`: the name of a mode is flavor. */
    private static function withoutItsName(string $mode): string
    {
        return (string) preg_replace('/^[A-Z][^.:"—]* — (?=[A-Z])/u', '', $mode);
    }

    /**
     * The lines of a permanent with something else to do in place of choosing modes.
     *
     * @param string[] $lines
     * @param array[]  $modal What was chosen in each of them, by its place.
     *
     * @return string[]
     */
    private static function withoutModes(array $lines, array &$modal): array
    {
        $read = [];
        for ($i = 0; $i < count($lines); $i++) {
            $line = $lines[$i];
            $bullets = [];
            while (isset($lines[$i + 1]) && str_starts_with($lines[$i + 1], '•')) {
                $bullets[] = trim(mb_substr($lines[++$i], 1));
            }
            $more = $bullets === [] ? null : self::otherModes($line, count($bullets));
            if (count($bullets) < 2 || ! preg_match('/^(?<before>(?:.+(?:, | — ))?)(?:you may )?(?<c>[Cc])hoose (?<how>'.self::HOW_MANY.')(?<and> and [^.—]+)?(?: —|\.(?<apart> Each mode must target a different player\.)?)$/u', $more['line'] ?? $line, $m, PREG_UNMATCHED_AS_NULL)
                || $m['before'] === '' || ($choose = self::howManyModes($m['how'], count($bullets))) === null) {
                array_push($read, $line, ...array_map(fn (string $bullet) => "• {$bullet}", $bullets));

                continue;
            }
            $choose += preg_match('/ you may choose /', $m[0]) ? ['none' => true] : [];
            $modal[] = [
                'line' => implode("\n", [$line, ...array_map(fn (string $bullet) => "• {$bullet}", $bullets)]), 'bullets' => $bullets, 'before' => $m['before'],
                'choose' => $choose + ($m['apart'] === null ? [] : ['apart' => true]) + ($more === null ? [] : ['more' => array_diff_key($more, ['line' => true])]),
            ];
            $read[] = $m['before'].($m['c'] === 'C' ? 'Y' : 'y').'ou gain '.(self::CHOOSES_MODES + count($modal)).' life'.($m['and'] ?? '').'.';
        }

        return $read;
    }

    /** @return array|null What `choose` says, for this many modes. */
    private static function howManyModes(string $how, int $count): ?array
    {
        if (isset(self::CHOOSE[$how])) {
            [$min, $max] = self::CHOOSE[$how];

            return $min > $count ? null : ['min' => $min, 'max' => min($max ?? $count, $count)];
        }
        if (preg_match('/^up to X, where X is (.+)$/', $how, $m)) {
            return ($most = self::quantity($m[1])) === null ? null : ['min' => 0, 'max' => $most];
        }

        return match ($how) {
            'any number' => ['min' => 0, 'max' => $count],
            'one at random' => ['min' => 1, 'max' => 1, 'random' => true],
            'up to X' => ['min' => 0, 'max' => 'X'],
            "one that hasn't been chosen" => ['min' => 1, 'max' => 1, 'unchosen' => 'ever'],
            "one that hasn't been chosen this turn" => ['min' => 1, 'max' => 1, 'unchosen' => 'turn'],
            default => str_starts_with($how, 'up to ') && is_int($n = self::amount(substr($how, 6))) ? ['min' => 0, 'max' => min($n, $count)] : null,
        };
    }

    /**
     * Puts the modes back in what was read.
     *
     * @param array   $result
     * @param array[] $modal  From {@see withoutModes()}.
     *
     * @return array
     */
    private static function withModes(array $result, array $modal): array
    {
        foreach ($modal as $i => $one) {
            $place = self::CHOOSES_MODES + $i + 1;
            $modes = array_map(fn (string $bullet) => ['text' => $bullet, 'effects' => self::effects($bullet) ?? self::effects(self::withoutItsName($bullet)) ?? self::modeOfTrigger($one['before'], self::withoutItsName($bullet), $result)], $one['bullets']);
            $unread = array_filter($modes, fn (array $mode) => $mode['effects'] === null);
            $found = false;
            foreach ($result['triggered'] as $n => $ability) {
                $at = array_search(['type' => 'gain_life', 'amount' => $place], $ability['effects'], true);
                $chosen = ['modes' => $modes, 'choose' => $one['choose']];
                if ($at !== false) {
                    unset($ability['effects'][$at]);
                    $ability = array_merge($ability, ['effects' => array_values($ability['effects'])], $chosen);
                } elseif (($later = self::choosingThen($ability['effects'], $place, $chosen)) !== $ability['effects']) {
                    $ability['effects'] = $later;
                } else {
                    continue;
                }
                $found = true;
                unset($result['triggered'][$n]);
                if ($unread === []) {
                    $result['triggered'][$n] = ['text' => $one['line']] + $ability;
                }
            }
            ksort($result['triggered']);
            $result['triggered'] = array_values($result['triggered']);
            $result['unsupported'] = array_values(array_filter($result['unsupported'], fn (string $line) => ! str_contains($line, " {$place} life")));
            if ($unread !== [] || ! $found) {
                // Each mode not read yet, so the coverage report counts them one by one.
                array_push($result['unsupported'], ...$unread === [] ? [explode("\n", $one['line'])[0]] : array_map(fn (array $mode) => "• {$mode['text']}", array_values($unread)));
            }
        }

        return $result;
    }

    /** `Whenever equipped creature attacks, choose one — • It gains double strike until end of turn.`: read as what the ability does. */
    private static function modeOfTrigger(string $before, string $mode, array $probe): ?array
    {
        $probe = ['triggered' => []] + $probe;

        return ! str_ends_with($before, ', ') || preg_match('/ you may $/', $before) || ! self::triggered($before.(preg_match('/^CARDNAME\b/', $mode) ? $mode : lcfirst($mode)), $probe) || count($probe['triggered']) !== 1
            ? null : $probe['triggered'][0]['effects'];
    }

    /** Whether all that is done is choosing modes, while they are not put back yet. */
    private static function choosesModes(array $effects): bool
    {
        return count($effects) === 1 && $effects[0]['type'] === 'reflexive' ? self::choosesModes($effects[0]['effects']) : count($effects) === 1 && $effects[0]['type'] === 'gain_life' && is_int($effects[0]['amount'] ?? null) && $effects[0]['amount'] > self::CHOOSES_MODES;
    }

    /** `You may pay {1}. When you do, choose one —`: a trigger of its own, with modes. */
    private static function choosingThen(array $effects, int $place, array $chosen): array
    {
        return array_map(function (array $effect) use ($place, $chosen): array {
            foreach (array_intersect(['then', 'effects', 'else'], array_keys($effect)) as $key) {
                $effect[$key] = $effect[$key] === [['type' => 'gain_life', 'amount' => $place]]
                    ? ($effect['type'] === 'reflexive' ? [] : [['type' => 'reflexive', 'text' => 'Choose.', 'effects' => []] + $chosen])
                    : self::choosingThen($effect[$key], $place, $chosen);
                $effect += $effect['type'] === 'reflexive' && $effect[$key] === [] ? $chosen : [];
            }
            if (isset($effect['text'])) {
                $effect['text'] = str_replace(["you gain {$place} life", "You gain {$place} life"], ['choose', 'Choose'], $effect['text']);
            }

            return $effect;
        }, $effects);
    }

    /**
     * `Choose up to five {P} worth of modes. You may choose the same mode more than once.`
     *
     * @param string[] $lines
     * @param int      $at     Where that line is.
     * @param array    $result
     *
     * @return int|null The last line that belongs to it, or null when it is something else.
     */
    private static function modesWorth(array $lines, int $at, array &$result): ?int
    {
        if (! preg_match('/^Choose up to (\w+) \{P\} worth of modes\. You may choose the same mode more than once\.$/', $lines[$at], $m)) {
            return null;
        }
        [$bullets, $worth] = [[], []];
        while (preg_match('/^((?:\{P\})+) — (.+)$/u', $lines[$at + 1] ?? '', $mode)) {
            [$bullets[], $worth[]] = [$mode[2], substr_count($mode[1], '{P}')];
            $at++;
        }
        if (self::modes(true, 'one', $bullets, $result)) {
            $result['choose'] = ['min' => 1, 'max' => self::amount($m[1]), 'repeat' => true, 'worth' => $worth];
        } else {
            $unread = array_values(array_filter($bullets, fn (string $bullet) => self::effects($bullet) === null));
            array_push($result['unsupported'], ...$unread === [] ? [$lines[$at]] : array_map(fn (string $bullet) => "• {$bullet}", $unread));
        }

        return $at;
    }

    /**
     * A modal spell's modes, each read whole.
     *
     * @param bool     $spell
     * @param string   $choose  `one`, `two`, `one or both` …
     * @param string[] $bullets
     * @param array    $result
     *
     * @return bool
     */
    private static function modes(bool $spell, string $choose, array $bullets, array &$result): bool
    {
        if (! $spell || $result['modes'] !== [] || count($bullets) < 2) {
            return false;
        }
        $modes = [];
        foreach ($bullets as $bullet) {
            $effects = self::effects($bullet) ?? self::effects(self::withoutItsName($bullet));
            if ($effects === null) {
                return false;
            }
            $modes[] = ['text' => $bullet, 'effects' => $effects];
        }
        [$min, $max] = self::CHOOSE[$choose];
        if ($min > count($modes)) {
            return false;
        }
        $result['modes'] = $modes;
        $result['choose'] = ['min' => $min, 'max' => min($max ?? count($modes), count($modes))];

        return true;
    }

    /**
     * How many modes are chosen when something is true: `Choose one. If
     * CARDNAME was kicked, choose any number instead.`, `… If you control a
     * Wizard as you cast CARDNAME, you may choose two instead.`
     *
     * @param string $line
     * @param int    $count  How many modes there are.
     *
     * @return array{line: string, if: string, min: int, max: int, may: bool}|null `line` is what is left to read.
     */
    private static function otherModes(string $line, int $count): ?array
    {
        if (! preg_match('/^(?<line>(?:.+, )?[Cc]hoose one)\. If (?<if>[^.]+?)(?: as you cast CARDNAME)?, (?<may>you may )?choose (?<how>both|two|any number|one or more) instead\.?$/', $line, $m)) {
            return null;
        }
        $if = match ($m['if']) {
            // Of the spell, that is how it is cast.
            'CARDNAME was kicked' => 'kicked',
            'it was kicked' => 'was_kicked',
            default => self::condition($m['if']),
        };

        return $if === null ? null : ['line' => "{$m['line']} —", 'if' => $if, 'may' => $m['may'] !== '']
            + ['min' => in_array($m['how'], ['both', 'two'], true) ? 2 : 1, 'max' => in_array($m['how'], ['both', 'two'], true) ? 2 : $count];
    }

    /** Adds to the modes that were read right before how many of them there are otherwise; see {@see otherModes()}. */
    private static function chooseMore(?array &$more, array &$result): void
    {
        if ($more === null) {
            return;
        }
        $choose = array_diff_key($more, ['line' => true]);
        if ($result['choose'] !== null && $result['modes'] !== []) {
            $result['choose']['more'] = $choose;
        }
        $more = null;
    }
}
