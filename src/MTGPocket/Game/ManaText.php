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
 * Reads mana abilities the simple reading of {@see TextParser} has no place
 * for: a second one of another kind on one card, mana that can only be spent
 * on some things, mana of a color that depends on something, and what it
 * costs besides {T}.
 *
 * Such an ability is one of the `ways` of the card's mana ability, and has
 * the same parts: `count`, `colors`, `same` when all of it is one color,
 * `fixed` when each mana has its own, and also
 * - `different`: each mana another color;
 * - `among`: whose colors, see {@see ManaSources::colorsAmong()}, and `each` when it makes one of each;
 * - `only`: what it can be spent on, see {@see manaLimit()};
 * - `riders`: what happens to the spell it is spent on;
 * - `if` or `unless`: a condition of {@see ConditionText};
 * - `life`, `energy`, `counter`, `sacrifice`, `stays`: what it costs;
 * - `filter`: mana it costs, with what it makes in `filterAs`.
 *
 * {@see ManaSources} works out which of them a payment uses.
 *
 * @since 0.8.0
 */
trait ManaText
{
    private const array ANY_COLOR = ['W', 'U', 'B', 'R', 'G'];

    /** What a keyword about mana nobody spent starts with: `you stays R`, `all stays any`, `you becomes C`; see Game::emptyPools(). */
    public const string UNSPENT = 'unspent mana ';

    /** `You don't lose unspent red mana as steps and phases end.` */
    private static function unspentMana(string $line): ?string
    {
        if (preg_match('/^(You|Players) don\'t lose unspent (?:(white|blue|black|red|green) )?mana as steps and phases end\.$/', $line, $m)) {
            return self::UNSPENT.($m[1] === 'You' ? 'you' : 'all').' stays '.(($m[2] ?? '') === '' ? 'any' : self::colorLetter($m[2]));
        }

        return preg_match('/^If you would lose unspent mana, that mana becomes (white|blue|black|red|green|colorless) instead\.$/', $line, $m)
            ? self::UNSPENT.'you becomes '.($m[1] === 'colorless' ? 'C' : self::colorLetter($m[1])) : null;
    }

    /**
     * A line that is a mana ability, whichever way it is read.
     */
    private static function makesMana(string $line, array &$result): bool
    {
        if (! str_contains($line, 'Add ') && ! str_contains($line, 'add ')) {
            return false;
        }
        $ways = $result['mana']['ways'] ?? [];
        if ($result['mana'] !== null) {
            unset($result['mana']['ways']);
            // Nothing but ways so far.
            $result['mana'] = $result['mana'] === ['count' => 0, 'colors' => ['C']] ? null : $result['mana'];
        }
        $before = $result['mana'];
        $read = self::manaAbility($line, $result);
        if (! $read) {
            $result['mana'] = $before;
            $more = self::manaWays($line, $result);
            [$read, $ways] = [$more !== null, [...$ways, ...$more ?? []]];
        }
        if ($ways !== []) {
            $result['mana'] = ($result['mana'] ?? ['count' => 0, 'colors' => ['C']]) + ['ways' => $ways];
        }

        return $read;
    }

    /**
     * The ways one line makes mana.
     *
     * @param string $line
     * @param array  $result What was read of the card before it.
     *
     * @return array[]|null
     */
    private static function manaWays(string $line, array $result): ?array
    {
        $line = (string) preg_replace('/^(?:Vivid|Metalcraft|Threshold|Hellbent|Delirium|Ferocious|Formidable|Domain|Coven|Spell mastery) — /', '', $line);
        // `{T}: For each color among permanents you control, add one mana of that color.`
        $line = (string) preg_replace('/^(.+: )For each color among (.+?), add one mana of that color\.$/', '$1Add one mana of each color among $2.', $line);
        if (! preg_match('/^([^:"]+): (Add .+)$/', $line, $match) || ($cost = self::manaWayCost($match[1])) === null) {
            return null;
        }
        $sentences = (array) preg_split('/(?<=\.) (?=[A-Z])/', $match[2]);
        $made = self::manaMade(rtrim(substr((string) array_shift($sentences), 4), '.'), $result);
        if ($made === null) {
            return null;
        }
        $instead = [];
        foreach ($sentences as $sentence) {
            $sentence = rtrim($sentence, '.');
            if (self::manaTerms($sentence, $made)) {
                continue;
            }
            if (preg_match('/^Activate only (if .+)$/', $sentence, $m)) {
                if (isset($made['if']) || ! is_string($if = self::interveningIf("{$m[1]}, x")[0] ?? null)) {
                    return null;
                }
                $made['if'] = $if;
            } elseif (preg_match('/^(If .+), add (.+) instead$/', $sentence, $m)) {
                $more = self::manaMade($m[2], $result);
                if ($instead !== [] || $more === null || ! is_string($if = self::interveningIf(lcfirst($m[1]).', x')[0] ?? null)) {
                    return null;
                }
                $made['unless'] = $if;
                $instead = $more + ['if' => $if];
            } elseif ($sentence === "CARDNAME doesn't untap during your next untap step" && isset($cost['tap'])) {
                $made['stays'] = true;
            } elseif (preg_match('/^If there are no (\w+) counters on CARDNAME, sacrifice it$/', $sentence, $m) && ($cost['counter'] ?? null) === $m[1]) {
                $made['last'] = true;
            } elseif (preg_match('/^(?:CARDNAME deals (\d) damage to you|(Each opponent) gains (\d) life|You gain (\d) life)$/', $sentence, $m)) {
                $made['then'][] = match (true) {
                    $m[1] !== '' => ['damage', (int) $m[1]],
                    $m[2] !== '' => ['theirs', (int) $m[3]],
                    default => ['yours', (int) $m[4]],
                };
            } else {
                return null;
            }
        }
        unset($cost['tap']);
        $ways = [];
        foreach ($instead === [] ? [$made] : [$instead + array_diff_key($made, ['if' => 1, 'unless' => 1, 'count' => 1, 'colors' => 1, 'same' => 1, 'fixed' => 1, 'counts' => 1]), $made] as $way) {
            $ways[] = isset($cost['filter']) ? ['count' => 0, 'colors' => ['C'], 'filterAs' => array_diff_key($way, ['only' => 1, 'riders' => 1, 'if' => 1, 'unless' => 1])] + array_intersect_key($way, ['only' => 1, 'riders' => 1, 'if' => 1, 'unless' => 1, 'then' => 1, 'stays' => 1]) + $cost : $way + $cost;
        }

        return $ways;
    }

    /**
     * What a mana ability costs that the engine can pay while it pays for something else.
     *
     * @param string $text
     *
     * @return array|null
     */
    private static function manaWayCost(string $text): ?array
    {
        $cost = [];
        foreach (explode(', ', $text) as $part) {
            if ($part === '{T}') {
                $cost['tap'] = true;
            } elseif (preg_match('/^(?:\{\d\}|(?:\{[WUBRG]\})+)$/', $part) && $cost === []) {
                $cost += ['filter' => true] + (ctype_digit($part[1]) ? ['filterCost' => (int) $part[1]] : ['filterCost' => intdiv(strlen($part), 3), 'filterPays' => [$part[1]]]);
                if (isset($cost['filterPays']) && $part !== str_repeat("{{$part[1]}}", $cost['filterCost'])) {
                    return null;
                }
            } elseif (preg_match('/^Pay (\d+) life$/', $part, $m)) {
                $cost['life'] = (int) $m[1];
            } elseif (preg_match('/^Pay ((?:\{E\})+)$/', $part, $m)) {
                $cost['energy'] = intdiv(strlen($m[1]), 3);
            } elseif (preg_match('/^Remove an? (\S+) counter from CARDNAME$/', $part, $m)) {
                $cost['counter'] = $m[1];
            } elseif ($part === 'Sacrifice CARDNAME') {
                $cost['sacrifice'] = true;
            } else {
                return null;
            }
        }
        // Without {T}, one could be used again and again.
        return isset($cost['tap']) ? $cost : null;
    }

    /**
     * What mana is added: `two mana in any combination of colors`, `{C}{C}`, `one mana of any color among …`.
     *
     * @param string $text
     * @param array  $result
     * @param bool   $x      Whether X can be what was paid.
     *
     * @return array|null
     */
    public static function manaMade(string $text, array $result = [], bool $x = false): ?array
    {
        $counts = null;
        if (preg_match('/^(.+), where X is (.+)$/', $text, $m) && preg_match('/\bX\b/', $m[1])) {
            [$text, $counts] = [$m[1], self::manaCount($m[2])];
            if ($counts === null) {
                return null;
            }
        }
        if (preg_match('/^(?:(\{[WUBRGC]\}) for each (.+)|an amount of (\{[WUBRGC]\}) equal to (.+))$/', $text, $m)) {
            $counts = self::manaCount($m[1] !== '' ? "the number of {$m[2]}" : $m[4]);

            return $counts === null ? null : ['count' => 1, 'colors' => [($m[1] !== '' ? $m[1] : $m[3])[1]], 'same' => true, 'counts' => $counts];
        }
        if (preg_match('/^((?:\{[WUBRGC]\})+)$/', $text)) {
            $symbols = str_split(str_replace(['{', '}'], '', $text));

            return ['count' => count($symbols), 'colors' => array_values(array_unique($symbols))] + (count(array_unique($symbols)) === 1 ? [] : ['fixed' => array_map(fn (string $color) => [$color], $symbols)]);
        }
        if (preg_match('/^\{[WUBRGC]\}(?:,? (?:or )?\{[WUBRGC]\})+$/', $text)) {
            preg_match_all('/\{([WUBRGC])\}/', $text, $symbols);

            return ['count' => 1, 'colors' => array_values(array_unique($symbols[1]))];
        }
        if (preg_match('/^(\w+) \{([WUBRGC])\}$/', $text, $m) && ($count = $m[1] === 'X' ? $counts ?? ($x ? 'X' : null) : self::amount($m[1])) !== null) {
            return ['colors' => [$m[2]]] + (is_int($count) || $counts === null ? ['count' => $count] : ['count' => 1, 'same' => true, 'counts' => $count]);
        }
        if (preg_match('/^(\w+) mana of any one color and (\w+) mana of any other color$/', $text, $m)
            && is_int($first = self::amount($m[1])) && is_int($second = self::amount($m[2])) && $first === $second && $first > 0) {
            return ['count' => 2, 'eachColor' => $first, 'colors' => self::ANY_COLOR, 'different' => true];
        }
        if (preg_match('/^one mana of each color among (.+)$/', $text, $m)) {
            return ($among = self::colorsOf($m[1])) === null ? null : ['count' => 1, 'colors' => self::ANY_COLOR, 'among' => $among, 'each' => true];
        }
        if (! preg_match('/^(\w+)( additional)? mana (.+)$/', $text, $m) || ($count = $m[1] === 'X' ? $counts ?? ($x ? 'X' : null) : self::amount($m[1])) === null || $m[1] !== 'X' && ! is_int($count) && ! $x) {
            return null;
        }
        $made = is_int($count) || $counts === null ? ['count' => $count] : ['count' => 1, 'counts' => $count];
        $one = $made === ['count' => 1] ? [] : ['same' => true];
        $what = (string) preg_replace('/\bcolour/', 'color', $m[3]);
        if (preg_match('/^in any combination of (?:colors|((?:\{[WUBRGC]\},? ?)+(?:and\/or|and|or) \{[WUBRGC]\}))$/', $what, $m)) {
            preg_match_all('/\{([WUBRGC])\}/', $m[1] ?? '', $symbols);

            return $made + ['colors' => $symbols[1] === [] ? self::ANY_COLOR : $symbols[1]];
        }

        return match (true) {
            $what === 'of any color' && $made === ['count' => 1], $what === 'of any one color' => $made + ['colors' => self::ANY_COLOR] + $one,
            $what === 'of different colors' && $made === ['count' => 2] => $made + ['colors' => self::ANY_COLOR, 'different' => true],
            $what === 'of the chosen color' && str_starts_with($result['chooses'] ?? '', 'color') => $made + ['colors' => self::ANY_COLOR, 'chosen' => true] + $one,
            preg_match($made === ['count' => 1] ? '/^of (?:any (color|type)|one of|any of) (.+)$/' : '/^of any one (color|type) (.+)$/', $what, $m) && ($among = self::colorsOf($m[2])) !== null => $made + ['colors' => self::ANY_COLOR, 'among' => ($m[1] === 'type' ? 'types ' : '').$among] + $one,
            default => null,
        };
    }

    /**
     * What tapping some permanents for mana adds, or makes of that mana, as keywords of who says it: `Whenever you tap a
     * Swamp for mana, add an additional {B}.`, `If you tap a permanent for mana, it produces twice as much of that mana
     * instead.` Such an ability is a mana ability too (rule 605.1b); see {@see ManaSources::tappedFor()}.
     *
     * They are `tapping [each ]{selector} [if {condition} ]` and then `[for C|chosen ]adds …`, `times N` or `makes …`, with
     * `each` for whoever taps it.
     *
     * @return string[]|null
     */
    private static function tappingMakes(string $line): ?array
    {
        $kinds = fn (string $words): ?string => self::manaKind($words) ?? ($words === 'permanent' ? '{permanent}' : self::toWhom("a {$words}")['to'] ?? null);
        if (preg_match('/^If you tap an? (?<what>.+?) for mana, it produces (?<n>twice|three times) as much of that mana instead\.$/', $line, $m)) {
            return ($kind = $kinds($m['what'])) === null ? null : ["tapping {$kind} times ".($m['n'] === 'twice' ? 2 : 3)];
        }
        $instead = 'instead of any other (?:type|color)(?<amount> and amount)?';
        if (preg_match("/^If (?<you>you tap )?an? (?<what>.+?)(?(you) for| is tapped for) mana, it produces (?<made>\\{[WUBRGC]\\}|colorless mana|(?:one )?mana of (?:a color of your choice|the chosen color)) {$instead}\.$/", $line, $m)) {
            $made = match (true) {
                $m['made'][0] === '{' => $m['made'][1],
                $m['made'] === 'colorless mana' => 'C',
                default => str_ends_with($m['made'], 'the chosen color') ? 'chosen' : 'any',
            };

            return ($kind = $kinds($m['what'])) === null ? null : ['tapping '.($m['you'] === '' ? 'each ' : '')."{$kind} makes {$made}".(($m['amount'] ?? '') === '' ? '' : ' one')];
        }
        // `If a land is tapped for two or more mana, it produces {C} instead of any other type and amount.`
        if (preg_match("/^If an? (?<what>.+?) is tapped for two or more mana, it produces \\{(?<made>[WUBRGC])\\} instead of any other type and amount\\.$/", $line, $m)) {
            return ($kind = $kinds($m['what'])) === null ? null : ["tapping each {$kind} makes {$m['made']} one many"];
        }
        // `If tapped for mana, Plains produce {R}, Islands produce {G}, … and Forests produce {B} instead of any other type.`
        if (preg_match("/^If tapped for mana, (?<list>(?:(?:, |, and )?\\w+ produce \\{[WUBRG]\\})+) {$instead}\.$/", $line, $m)) {
            preg_match_all('/(\w+?)s? produce \{(\w)\}/', $m['list'], $each, PREG_SET_ORDER);

            return array_map(fn (array $one) => 'tapping each {sub:'.($one[1] === 'Plain' ? 'Plains' : $one[1])."} makes {$one[2]}", $each);
        }
        if (! preg_match('/^Whenever (?<event>.+?) for (?<for>mana|\{C\}|mana of the chosen color)(?: while (?<while>[^,]+))?, (?:if (?<if>[^,]+), )?(?<who>add|that player adds|its controller adds) (?<more>.+)\.$/', $line, $m)) {
            return null;
        }
        $event = ['add' => 'you tap an? (.+)', 'that player adds' => 'a player taps an? (.+)', 'its controller adds' => 'an? (.+) is tapped'][$m['who']];
        if (! preg_match("/^{$event}$/", $m['event'], $what) || ($kind = $kinds($what[1])) === null) {
            return null;
        }
        $if = [];
        foreach (array_filter([$m['while'], $m['if']]) as $condition) {
            if (($if[] = self::condition($condition)) === null) {
                return null;
            }
        }
        $adds = self::moreMana($m['more']);
        if ($adds === null || str_contains($adds, 'chosen') && $m['for'] !== 'mana of the chosen color') {
            return null;
        }

        return ['tapping '.($m['who'] === 'add' ? '' : 'each ')."{$kind} ".($if === [] ? '' : 'if {'.implode(' AND ', $if).'} ').(['mana' => '', '{C}' => 'for C '][$m['for']] ?? 'for chosen ')."adds {$adds}"];
    }

    /**
     * Mana that is added to what a permanent makes, one word for each: colors, `same` for one of a type it made, `any` and
     * `chosen`.
     */
    private static function moreMana(string $text): ?string
    {
        $text = (string) preg_replace('/^an additional /', '', $text);
        if (preg_match('/^(?:\{[WUBRGC]\})+$/', $text)) {
            return implode(' ', str_split(str_replace(['{', '}'], '', $text)));
        }

        return match (true) {
            (bool) preg_match('/^one mana of any type that [\w ]+ produced$/', $text) => 'same',
            $text === 'one mana of any color' => 'any',
            $text === 'two mana in any combination of colors' => 'any any',
            in_array($text, ['one mana of the chosen color', 'one mana of that color'], true) => 'chosen',
            default => null,
        };
    }

    /** The mana cost of the card itself, as what is paid; filled in as it is asked for. */
    public const OWN_COST = '#COST';

    /** An effect that adds mana: `add one mana of any color`. */
    private static function manaEffect(string $text): ?array
    {
        // Elemental Resonance
        if ($text === "add mana equal to enchanted permanent's mana cost") {
            return ['type' => 'mana', 'amount' => 1, 'colors' => [], 'how' => 'each', 'costOf' => 'host'];
        }
        if (! preg_match('/^add (.+)$/i', $text, $m) || ($made = self::manaMade($m[1], [], true)) === null) {
            return null;
        }
        if (count($made['colors']) === 1 && ! isset($made['among'])) {
            return ['type' => 'add_mana', 'color' => $made['colors'][0], 'amount' => $made['count']] + (isset($made['counts']) ? ['times' => $made['counts']] : []);
        }

        return ['type' => 'mana', 'amount' => $made['count'], 'colors' => $made['colors'], 'how' => match (true) {
            isset($made['fixed']), $made['each'] ?? false => 'each',
            $made['different'] ?? false => 'other',
            $made['same'] ?? $made['count'] === 1 => 'one',
            default => 'any',
        }] + array_intersect_key($made, ['fixed' => 1, 'among' => 1, 'eachColor' => 1]) + (isset($made['counts']) ? ['times' => $made['counts']] : []);
    }

    /**
     * With what mana alone a spell can be cast: `Spend only mana produced by
     * creatures to cast CARDNAME.` as `paid by {creature}`, `You can't spend
     * mana to cast CARDNAME.` as `paid by {none}`, `… to cast CARDNAME this way.`,
     * for its other cost, as `instead paid by {sub:Treasure}`, and `Spend only black mana
     * on X.` as `x paid {B}`.
     *
     * @param string $line
     *
     * @return string|null A keyword.
     */
    private static function ownMana(string $line): ?string
    {
        if (preg_match('/^Spend only mana produced by ([^."]+) to cast CARDNAME( this way)?\.$/', $line, $m)) {
            $read = ObjectText::read($m[1], true);

            return $read === null || $read['rest'] !== '' ? null : (isset($m[2]) ? 'instead ' : '')."paid by {{$read['selector']}}";
        }
        if ($line === "You can't spend mana to cast CARDNAME.") {
            return 'paid by {none}';
        }

        return ($as = self::manaForX($line)) === null ? null : "x paid {{$as}}";
    }

    /** `Spend only black and/or red mana on X.`: the symbol each of it is paid as. */
    private static function manaForX(string $sentence): ?string
    {
        $color = '(white|blue|black|red|green)';

        return preg_match("/^Spend only {$color}(?: and\/or {$color})? mana on X\.$/", $sentence, $m) ? implode('/', array_map(self::colorLetter(...), array_slice($m, 1))) : null;
    }

    /**
     * A sentence about the mana the ones before it added.
     *
     * @param string  $sentence
     * @param array[] $effects
     *
     * @return bool Whether it was one, and is read.
     */
    private static function aboutMana(string $sentence, array &$effects): bool
    {
        $added = array_keys(array_filter($effects, fn (array $effect) => in_array($effect['type'], ['mana', 'add_mana'], true)));
        if ($added === []) {
            return false;
        }
        $about = [];
        if (preg_match('/^Until end of turn, you don\'t lose this mana as steps and phases end$/', $sentence)) {
            $about['stays'] = true;
        } elseif (! self::manaTerms($sentence, $about)) {
            return false;
        }
        foreach ($added as $index) {
            if (array_intersect_key($about, $effects[$index]) !== []) {
                return false;
            }
            $effects[$index] += $about;
        }

        return true;
    }

    /**
     * What mana can be spent on, or does to a spell it is spent on.
     *
     * @param string $sentence
     * @param array  $made
     *
     * @return bool Whether the sentence says so, and is read.
     */
    private static function manaTerms(string $sentence, array &$made): bool
    {
        if (preg_match('/^Spend this mana only (.+)$/', $sentence, $m)) {
            if (isset($made['only']) || ($limit = self::manaLimit($m[1], $made)) === null) {
                return false;
            }
            $made['only'] = $limit;
        } elseif (preg_match('/^This mana can\'t be spent to cast (?:a )?non(\w+) spells?$/', $sentence, $m) && ! isset($made['only']) && ($kind = self::manaKind($m[1])) !== null) {
            $made['only'] = ["cast {$kind}", 'activate', 'other'];
        } elseif ($sentence === "This mana can't be spent to pay generic mana costs" && ! isset($made['only'])) {
            $made['only'] = ['symbols'];
        } elseif ($sentence === "This mana can't be spent to cast spells from your hand" && ! isset($made['only'])) {
            $made['only'] = ['cast elsewhere', 'activate', 'other'];
        } elseif (preg_match('/^(?:If|When) (?:that mana|any of that mana|this mana) is spent (?:on|to cast) (.+?), (.+)$/', $sentence, $m)) {
            if (($rider = self::manaRider($m[1], $m[2])) === null) {
                return false;
            }
            $made['riders'][] = $rider;
        } else {
            return false;
        }

        return true;
    }

    /** A number of mana, worked out as the ability is used. */
    private static function manaCount(string $text): ?string
    {
        $count = self::quantity($text);

        return $count === null || preg_match('/\bits:\w|\b(?:that|sacrificed|event|target|prior)\b/', $count) ? null : str_replace('its:', 'self', $count);
    }

    /** Whose colors are meant, for {@see ManaSources::colorsAmong()}. */
    private static function colorsOf(string $text): ?string
    {
        if (preg_match('/^(?:in|among colors in) your commander\'s color identity$/', $text)) {
            return 'commander';
        }
        if (preg_match('/^that an? (basic )?lands? (you control|an opponent controls) could produce$/', $text, $m)) {
            return ($m[1] !== '' ? 'basic ' : '').($m[2] === 'you control' ? 'yours' : 'theirs');
        }
        if ($text === "CARDNAME's colors") {
            return 'self';
        }
        if (preg_match("/^the exiled card(?:'s|s') colors$|^cards exiled with CARDNAME$/", $text)) {
            return 'exiled';
        }
        // `any type that a Gate you control could produce`
        if (preg_match('/^that an? ([A-Z][a-z]+) you control could produce$/', $text, $m) && ($read = ObjectText::read($m[1], true)) !== null && $read['rest'] === '') {
            return "yours {{$read['selector']}}";
        }
        $what = (string) preg_replace('/^among /', '', $text);
        $grave = str_ends_with($what, ' in your graveyard');
        if (! $grave && ! str_ends_with($what, ' you control')) {
            return null;
        }
        if ($what === 'cards in your graveyard') {
            return 'grave {any}';
        }
        $what = (string) preg_replace('/ cards? in your graveyard$| you control$/', '', $what);
        // `legendary creatures and planeswalkers`: the adjective is said once for both.
        $what = (string) preg_replace('/^(legendary) (\w+) and (\w+)$/', '$1 $2 and $1 $3', $what);
        $terms = [];
        foreach (explode(' and ', $what) as $one) {
            $read = ObjectText::read($one, true);
            if ($read === null || $read['rest'] !== '') {
                return null;
            }
            $terms[] = $read['selector'];
        }

        return ($grave ? 'grave ' : '').'{'.implode('} {', $terms).'}';
    }

    /**
     * What mana can be spent on: any of `cast` with who is cast and how, `activate`
     * with whose ability, `x` and `c` for a cost with such a symbol in it,
     * `face up`, `other` for what is neither, and `symbols` for anything but generic mana. See {@see ManaSources::maySpend()}.
     *
     * @param string $text  What follows `Spend this mana only`.
     * @param array  $made
     *
     * @return string[]|null
     */
    private static function manaLimit(string $text, array &$made): ?array
    {
        if (preg_match('/^on costs that contain \{X\}$/', $text)) {
            return ['x'];
        }
        if (preg_match('/^(to cast .+?), and that spell can\'t be countered$/', $text, $m)) {
            [$text, $made['riders']] = [$m[1], [['only' => ['cast'], 'does' => 'uncounterable']]];
        }
        if (! str_starts_with($text, 'to ')) {
            return null;
        }
        $limits = [];
        foreach ((array) preg_split('/(?:,? (?:and\/or|and|or) |, )(?:to )?(?=(?:cast|activate|unlock|turn|pay|foretell|gain) )/', substr($text, 3)) as $part) {
            $read = self::manaPurpose((string) $part);
            if ($read === null) {
                return null;
            }
            array_push($limits, ...$read);
        }

        return $limits;
    }

    /** One of the things mana can be spent on. */
    private static function manaPurpose(string $text): ?array
    {
        if (preg_match('/^activate (?:an ability|abilities)(?: of (?:an? )?(.+))?$/', $text, $m)) {
            if (! isset($m[1])) {
                return ['activate'];
            }
            $kind = self::manaKind((string) preg_replace('/(?:^| )sources?(?= of the chosen type$|$)/', '', $m[1]));

            return $kind === null ? null : ["activate {$kind}"];
        }
        if (preg_match('/^(?:turn (?:an? |permanents|creatures|permanent|manifested|creature| )+face up|pay a mana cost to turn a manifested creature face up|pay a morph cost)$/', $text)) {
            return ['face up'];
        }
        if (preg_match('/^(?:unlock (?:a door|doors)|foretell (?:a card|cards)(?: from your hand)?)$/', $text)) {
            return ['other '.strtok($text, ' ')];
        }
        if ($text === 'gain a Class level') {
            return ['level'];
        }
        if ($text === 'activate an equip ability' || $text === 'activate equip abilities') {
            return ['activate equip'];
        }
        if ($text === 'pay a cost that contains {C}') {
            return ['c'];
        }
        if ($text === 'pay a disturb cost') {
            return ['cast disturb'];
        }
        if (! preg_match('/^cast (.+)$/', $text, $m)) {
            return null;
        }
        $what = $m[1];
        if ($what === 'spells') {
            return ['cast'];
        }
        if (preg_match('/^(?:an? |face-down |kicked )+(?:creature )?spells?$/', $what) && preg_match('/face-down|kicked/', $what, $n)) {
            return ['cast '.($n[0] === 'kicked' ? 'kicked' : 'facedown')];
        }
        if (preg_match('/^(?:an? )?(?:(.+) )?spells? from (?:a |your )?(graveyard|exile)$/', $what, $n)) {
            $kind = $n[1] === '' ? '' : self::manaKind($n[1]);

            return $kind === null ? null : [rtrim("cast {$n[2]} {$kind}")];
        }
        if (preg_match('/^(?:a spell|spells) from anywhere other than your hand$/', $what)) {
            return ['cast elsewhere'];
        }
        if (preg_match('/^spells with flashback from a graveyard$/', $what)) {
            return ['cast graveyard {says:flashback}'];
        }
        if (($kind = self::manaKind((string) preg_replace('/^an? /', '', $what))) !== null) {
            return ["cast {$kind}"];
        }
        // `an Elemental spell or a Chandra planeswalker spell`, `spells with mana value 5 or greater or spells with {X} in their mana costs`
        for ($at = strpos($what, ' or '); $at !== false; $at = strpos($what, ' or ', $at + 1)) {
            [$one, $other] = [self::manaPurpose('cast '.substr($what, 0, $at)), self::manaPurpose('cast '.substr($what, $at + 4))];
            if ($one !== null && $other !== null) {
                return [...$one, ...$other];
            }
        }
        if (preg_match('/^(?:an? )?spells? with \{X\} in (?:its|their) mana costs?$/', $what)) {
            return ['cast x'];
        }

        return null;
    }

    /** What a spell or the source of an ability must be, as `{selector}`. */
    private static function manaKind(string $text): ?string
    {
        if (preg_match('/^spells? with (devoid|convoke|delve)$/', $text, $m)) {
            return "{kw:{$m[1]}}";
        }
        if (preg_match('/^spells? that ha(?:s|ve) foretell$/', $text)) {
            return '{says:foretell}';
        }
        if (preg_match('/^spells? that ha(?:s|ve) freerunning$/', $text)) {
            return '{says:freerunning}';
        }
        $chosen = str_ends_with($text, ' of the chosen type');
        $text = $chosen ? substr($text, 0, -19) : $text;
        if ($chosen && in_array($text, ['', 'spell', 'spells'], true)) {
            return '{kind_is_chosen}';
        }
        $read = ObjectText::read($text, true);
        if (($read === null || $read['rest'] !== '') && ! str_contains($text, 'spell')) {
            $read = ObjectText::read("{$text} permanent", true);
        }

        return $read === null || $read['rest'] !== '' || $read['selector'] === '' ? null : '{'.$read['selector'].($chosen ? '&kind_is_chosen' : '').'}';
    }

    /**
     * What happens to a spell mana is spent on.
     *
     * @param string $spell
     * @param string $does
     *
     * @return array{only: string[], does: string}|null
     */
    private static function manaRider(string $spell, string $does): ?array
    {
        $only = self::manaPurpose("cast {$spell}");
        $does = match (true) {
            preg_match('/^(?:that spell|it) can\'t be countered$/', $does) === 1 => 'uncounterable',
            preg_match('/^(?:it|that creature) gains haste until end of turn$/', $does) === 1 => 'haste until end of turn',
            preg_match('/^(?:it|that creature) gains haste$/', $does) === 1 => 'haste',
            preg_match('/^(?:it|that creature) enters with an additional \+1\/\+1 counter on it$/', $does) === 1 => 'counter',
            $does === 'it gains riot' => 'riot',
            preg_match('/^copy (?:that spell|it) and you may choose new targets for the copy$/', $does) === 1 => 'copied',
            default => null,
        };

        return $only === null || $does === null ? null : ['only' => $only, 'does' => $does];
    }
}
