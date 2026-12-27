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
 * Reads what is said of the mana spent to cast a spell or to activate an
 * ability: how much, of which colors, and from what.
 *
 * It is one count for conditions and amounts alike, `WHICH spent…`, where
 * WHICH is `self`, `that` (the spell a trigger is about), `aimed` or `prior`
 * (a target, of this effect or of the one before) or `paid` (the ability itself):
 *
 *  - `spent`, `spent_colors`, `spent_same`: how much, of how many colors, and the most of one color;
 *  - `spent_per_GG`: how many times that much, for `for each {G}{G} spent to cast it`;
 *  - `spent_from_treasure`: how much of it something of that kind made.
 *
 * GameObject::manaSpent() works them out.
 *
 * @since 0.8.0
 */
trait SpentText
{
    private const array SPENT_LETTERS = ['white' => 'W', 'blue' => 'U', 'black' => 'B', 'red' => 'R', 'green' => 'G', 'colorless' => 'C'];

    /** `to cast CARDNAME`, `to activate this ability`: as WHICH. */
    private static function spentOn(string $words): ?string
    {
        return ['cast CARDNAME' => 'self', 'cast it' => 'self', 'cast THAT' => 'that', 'cast AIMED' => 'aimed', 'cast PRIOR' => 'prior', 'cast that spell' => 'its:spell', 'activate this ability' => 'paid', 'activate CARDNAME' => 'paid'][$words] ?? null;
    }

    /** What kind of mana it was, as a statistic: `mana`, `{G}{G}`, `mana from a Treasure`, `colors of mana`. */
    private static function spentKind(string $words): ?string
    {
        return match (true) {
            $words === 'mana' => 'spent',
            in_array($words, ['colors of mana', 'color of mana'], true) => 'spent_colors',
            $words === 'mana of the same color' => 'spent_same',
            $words === '{S}' => 'spent_from_snow',
            $words === 'mana from CARDNAME' => 'spent_from_this',
            (bool) preg_match('/^(?:\{[WUBRGC]\})+$/', $words) => 'spent_per_'.str_replace(['{', '}'], '', $words),
            (bool) preg_match('/^(white|blue|black|red|green|colorless) mana$/', $words, $m) => 'spent_per_'.self::SPENT_LETTERS[$m[1]],
            (bool) preg_match('/^mana from (?:an? )?(Treasure|Cave|creature|snow source)s?$/', $words, $m) => 'spent_from_'.['Treasure' => 'treasure', 'Cave' => 'cave', 'creature' => 'creature', 'snow source' => 'snow'][$m[1]],
            default => null,
        };
    }

    /**
     * `mana from a Treasure was spent to cast it`, `five or more mana was spent to cast that spell`, `the amount of mana spent to cast it was less than its mana value`.
     */
    private static function spentCondition(string $text): ?string
    {
        // Against its mana value, or a creature's power.
        if (preg_match("/^the amount of mana spent to (?<on>cast (?:CARDNAME|THAT|AIMED|PRIOR|it)) (?:was|is) (?<how>less|greater) than (?:(?<own>its|THAT's|that spell's) mana value|CARDNAME's (?<stat>power|toughness))$/", $text, $m)) {
            $which = self::spentOn($m['on']);
            [$spent, $other] = ["{$which} spent", ($m['stat'] ?? '') !== '' ? "self {$m['stat']}" : "{$which} mv"];

            return 'counts 1 '.($m['how'] === 'less' ? "{$other} less {$spent}" : "{$spent} less {$other}");
        }
        if (! preg_match("/^(?:(?<much>no|exactly \\w+|at least \\w+|\\w+ or more) )?(?<kind>.+?) (?<was>was|were|wasn't) spent to (?<on>cast (?:CARDNAME|THAT|AIMED|PRIOR)|activate (?:this ability|CARDNAME))$/", $text, $m)
            || ($kind = self::spentKind($m['kind'])) === null) {
            return null;
        }
        $count = self::spentOn($m['on'])." {$kind}";
        $n = preg_match('/^(?:exactly |at least )?(\w+)/', $m['much'], $much) && $much[1] !== 'no' ? self::amount($much[1]) : 1;
        if (! is_int($n)) {
            return null;
        }
        if (str_starts_with($m['much'], 'exactly ')) {
            return "counts {$n} {$count} AND NOT counts ".($n + 1)." {$count}";
        }

        return ($m['was'] === "wasn't" || $m['much'] === 'no' ? 'NOT ' : '')."counts {$n} {$count}";
    }

    /** `the amount of {S} spent to cast CARDNAME`, and with `the number of` left off or `for each`: `mana from a Cave spent to cast it`. */
    private static function spentAmount(string $text): ?string
    {
        // `for each {B} or {R} spent this way`: for what was just paid.
        if (preg_match('/^(?:the amount of )?(\{[WUBRGC]\})(?: or (\{[WUBRGC]\}))? spent this way$/', $text, $m)) {
            return implode(' + ', array_map(fn (string $kind) => 'paid '.self::spentKind($kind), array_slice($m, 1)));
        }
        if (! preg_match('/^(?:the amount of )?(?<kind>(?:mana|\{|colors? of).*?) (?:that was )?spent to (?<on>cast (?:CARDNAME|THAT|it|that spell)|activate this ability)$/', $text, $m) || ($kind = self::spentKind($m['kind'])) === null) {
            return null;
        }

        return self::spentOn($m['on'])." {$kind}";
    }

    /**
     * What a spell does for one color and what for another, said in one
     * sentence, as a sentence for each: `CARDNAME deals 3 damage to each
     * creature without flying if {R} was spent to cast CARDNAME and 3 damage
     * to each creature with flying if {G} was spent to cast CARDNAME.`
     */
    private static function forEachSpent(string $line): string
    {
        // `For each {W}{W} spent to cast CARDNAME, put a +1/+1 counter on each of them.`
        $line = (string) preg_replace('/\bFor each ((?:\{[WUBRGCS]\})+ spent to cast CARDNAME), put an? (\S+ counter) on ([^.\n]+)\./', 'Put X $2s on $3, where X is the number of $1.', $line);

        return (string) preg_replace_callback(
            '/^(?<first>(?<who>CARDNAME deals |You gain |(?<target>Target \w+) |)[^.\n]+?) if (?<one>\{[WUBRGCS]\} was spent to cast CARDNAME),? and (?<then>[^.\n]+?) if (?<other>\{[WUBRGCS]\} was spent to cast CARDNAME)\.$/m',
            function (array $m): string {
                $who = $m['target'] !== '' ? strtolower(str_replace('Target', 'that', $m['target'])).' ' : ($m['who'] === '' ? '' : ($m['who'][0] === 'Y' ? 'you gain ' : $m['who']));
                // A sentence of its own needs nobody from before.
                $who = $m['target'] === '' && preg_match('/^\w+ (?:\w+ )*?(?:gain|lose|get|deals?|loses)\b/', $m['then']) ? '' : $who;

                return "If {$m['one']}, ".(str_starts_with($m['first'], 'CARDNAME') ? $m['first'] : lcfirst($m['first'])).". If {$m['other']}, {$who}{$m['then']}.";
            },
            $line
        );
    }
}
