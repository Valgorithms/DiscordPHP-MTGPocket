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
 * Reads what a permanent becomes: `becomes a 4/4 blue Elemental creature with
 * flying`, `loses all abilities and has base power and toughness 0/1`, `is a
 * Knight in addition to its other types`; and how long that lasts.
 *
 * Every wording that gives something can already give keywords, so such a
 * phrase in an unread line is swapped for a made-up one, as {@see CombatText}
 * does with who can attack and block, and the card is read again. It stands
 * for {@see BECOMES} and what changes, for {@see LASTS} and how long when that
 * is not until end of turn, and for the keywords that come with it.
 * {@see Changes} writes the change on whatever has the keyword.
 *
 * @since 0.8.0
 */
trait BecomeText
{
    /** What a keyword that changes what its permanent is starts with; the change follows, as JSON. */
    public const string BECOMES = 'becomes: ';

    /** Before {@see self::BECOMES}, for what a card is only while it is not on the battlefield. */
    public const string ELSEWHERE = 'elsewhere ';

    /** What a card says that is an Aura only once it has entered, such as Lightform. */
    public const string BECOMES_AN_AURA = 'it becomes an Aura with enchant creature';

    /** What a keyword that takes others starts with, with a `|` between them: those it had by then, and those it can't have. */
    public const string LOSES = 'loses: ';

    public const string NEVER_HAS = 'never has: ';

    /** What a keyword that says how long the others with it last starts with. */
    public const string LASTS = 'lasts: ';

    /** Phrases {@see withoutChanges()} may swap. */
    private const string CHANGING = '/\b(?:becomes?|gains? (?!control|life|\d|X|that much)|(?:is|are) (?:(?:not )?snow|legendary)|isn\'t (?:snow|legendary)|(?:is|are) (?:the chosen (?:type|color)|every creature type)|loses? (?:all|flying|first|double|defender|hexproof|indestructible|infect|trample|deathtouch|lifelink|haste|menace|vigilance|reach|shroud)|base (?:power|toughness)|in addition to (?:its|their|his|her) other|gains? all creature types|every basic land type|until your next turn|until CARDNAME is cast|for as long as|(?:is|are|it\'s|they\'re) (?:an? |all )?(?:\w+ and )?(?:\d+\/\d+|white|blue|black|red|green|colorless|artifact|creature|enchantment|land|[A-Z][a-z]+))\b/';

    private const string CHANGE_VERBS = '(?:gets?|gains?|has|have|loses?|becomes?|is|are|isn\'t|aren\'t|can\'t|doesn\'t|don\'t|attacks?|blocks?)';

    /**
     * A line with what permanents become in it swapped for made-up keywords.
     */
    private static function withoutChanges(string $line): string
    {
        // An ability in quotes that is not read leaves the line unread anyway.
        if (! preg_match(self::CHANGING, $line) || str_contains($line, '"')) {
            return $line;
        }
        // `Enchanted creature is a Citizen …. It has defender and loses all other abilities.`: all of it always so.
        $line = (string) preg_replace('/^(Enchanted [^.]+)\. It (?=(?:has|can\'t|loses) [^.]+\.$)/', '$1 and ', $line);
        $sentences = (array) preg_split('/(?<=\.) (?=\S)/', $line);
        $result = [];
        for ($i = 0; $i < count($sentences); $i++) {
            $still = preg_match('/^(?:It\'s|They\'re) still (?:an? |the )?(?:[A-Z][a-z]+ )?\w+\.$/', $sentences[$i + 1] ?? '') === 1;
            $swapped = preg_match(self::CHANGING, $sentences[$i]) ? self::changedSentence($sentences[$i], $still ? $sentences[$i + 1] : '') : null;
            $result[] = $swapped ?? $sentences[$i];
            $i += (int) ($swapped !== null && $still);
        }

        return implode(' ', $result);
    }

    /**
     * One sentence with its change swapped, wherever in it that starts.
     *
     * @param string $sentence
     * @param string $still    `It's still a land.`, when that comes next.
     *
     * @return string|null
     */
    private static function changedSentence(string $sentence, string $still): ?string
    {
        $end = str_ends_with($sentence, '.') ? '.' : '';
        $whole = $end === '' ? $sentence : substr($sentence, 0, -1);
        preg_match_all('/(?:^|: |, (?:and |then )?| and (?=(?:it|they|(?:that|those) \w+) )|— |[•|] |\b[Tt]hen |\b[Yy]ou may have |\bif you do, )/u', $whole, $starts, PREG_OFFSET_CAPTURE);
        // `As long as it's a Detective, it has …`: always so while that holds, not from then on.
        $always = preg_match('/^(?:.* — )?(?:As long as|During|While) /', $whole) === 1;
        foreach ($starts[0] as [$lead, $at]) {
            $from = $at + strlen($lead);
            // How a copy differs is read by CopyText.
            if (preg_match('/\bexcept\b/', substr($whole, 0, $from))) {
                break;
            }
            // `Whenever you cast a Vampire creature spell, it gains bloodthirst 3.`: the spell, which becomes another object as it enters.
            if (preg_match('/^(?:it|that spell) gains? /', substr($whole, $from)) && preg_match('/\bWhen(?:ever)? [^,]*\bcasts? /', $whole)) {
                break;
            }
            $swapped = self::changedClause(substr($whole, $from), $still !== '', $always, str_ends_with($lead, 'have '), $still === '' ? '' : '. '.rtrim($still, '.'));
            $swapped ??= self::changedAsMuch(substr($whole, $from), $always, str_ends_with($lead, 'have '));
            if ($swapped !== null) {
                return substr($whole, 0, $from).(preg_match('/^(?:.*[:—] |[•|] )?$/u', substr($whole, 0, $from)) ? ucfirst($swapped) : $swapped).$end;
            }
        }

        return null;
    }

    /**
     * `CARDNAME's base power and toughness become equal to that creature's power and toughness until end of turn`:
     * how much is known only as it resolves, so it is said as an X, and each of the two on its own.
     *
     * @param string $clause
     * @param bool   $always
     * @param bool   $bare   See {@see changedClause()}.
     *
     * @return string|null
     */
    private static function changedAsMuch(string $clause, bool $always, bool $bare): ?string
    {
        if ($always || ! preg_match('/^(?<who>(?!you may )[^,]+(?=\'s )|[Ii]t(?=s ))\'?s base (?<what>power and toughness|power|toughness) (?<becomes>becomes?) equal to (?<of>that creature\'s|its|CARDNAME\'s|[Tt]arget creature\'s) \g{what}(?<lasts> until end of turn)$/', $clause, $m)) {
            return null;
        }
        // `Its base power …`, after what was chosen: that creature's.
        $its = strtolower($m['who']) === 'it';
        if ($its !== ($m['of'] === "CARDNAME's") || $its && $m['becomes'] !== 'become') {
            return null;
        }
        $m['becomes'] = $bare ? 'become' : 'becomes';
        $said = [];
        foreach (explode(' and ', $m['what']) as $i => $stat) {
            $said[] = ($i === 0 ? ($its ? 'that creature' : $m['who'])." {$m['becomes']}" : ($its ? 'that creature' : 'CARDNAME').' becomes')." with base {$stat} X{$m['lasts']}, where X is {$m['of']} {$stat}";
        }
        if (count($said) > 1 && ! $its && $m['who'] !== 'CARDNAME') {
            return null;
        }
        return implode($bare ? '. If you do, ' : '. ', $its ? array_map(ucfirst(...), $said) : $said);
    }

    /**
     * Who becomes what, how long, as a clause that gives a made-up keyword.
     *
     * @param string $clause
     * @param bool   $still  Whether it keeps the types it has.
     * @param bool   $always Whether it is so while something else is.
     * @param bool   $bare   Whether its verbs are bare: `you may have it become …`.
     * @param string $after  `. It's still a land`, when the card says so next.
     *
     * @return string|null
     */
    private static function changedClause(string $clause, bool $still, bool $always, bool $bare, string $after): ?string
    {
        $said = $clause;
        $lasts = null;
        if (preg_match('/^(until end of turn|until your next turn|for as long as [^,]+), (.+)$/i', $clause, $m)) {
            [$lasts, $clause] = [lcfirst($m[1]), $m[2]];
        }
        // The amount at the end, and what a bonus depends on.
        $where = null;
        if (preg_match('/^(.+), where X is (.+?)( until end of turn)?$/', $clause, $m)) {
            [$clause, $where] = [$m[1].($m[3] ?? ''), $m[2]];
        }
        if (preg_match('/^(.+?),? (until end of turn|until end of combat|until your next turn|until CARDNAME is cast from exile|for as long as .+)$/', $clause, $m) && $lasts === null) {
            [$clause, $lasts] = [$m[1], $m[2]];
        }
        if (preg_match('/^(.+?) until end of turn((?:,? and|,) .+)$/', $clause, $m) && ($lasts === null || $lasts === 'until end of turn')) {
            [$clause, $lasts] = [$m[1].$m[2], 'until end of turn'];
        }
        $depends = '';
        if ($lasts === null && preg_match('/^(.+?)( as long as .+)$/', $clause, $m)) {
            [$clause, $depends] = [$m[1], $m[2]];
        }
        $clause = (string) preg_replace(['/^(it|he|she)\'s /i', '/^(they)\'re /i'], ['$1 is ', '$1 are '], $clause);
        // `CARDNAME's base power becomes equal to …`
        $clause = (string) preg_replace('/^(.+?)\'s base (power and toughness|power|toughness) becomes? equal to /', '$1 becomes with base $2 equal to ', $clause);
        $clause = (string) preg_replace('/^(?:the )?base (power and toughness|power|toughness) of (.+?) becomes? equal to /', '$2 becomes with base $1 equal to ', $clause);

        preg_match_all('/ (?='.self::CHANGE_VERBS.' )/', $clause, $verbs, PREG_OFFSET_CAPTURE);
        foreach ($verbs[0] as [, $at]) {
            $who = substr($clause, 0, $at);
            if (preg_match('/[,:—•|]|^(?:you|players?|each player|each opponent|that player|.*\blife total)$|^(?:if|only|as long as|while|unless|when|whenever|activate|otherwise|except|then|and|or|put|choose)\b/iu', (string) preg_replace(['/ without \w[\w ]*, \w[\w ]*, or /', '/\btarget \w+, (?:\w+, )*or (?=\w)/i'], [' without ', 'target '], $who))) {
                return null;
            }
            if (($found = self::changesIn(substr($clause, $at + 1), $still, $where)) !== null) {
                return self::changeGiven($who, $found, $lasts, $always ? ' ' : $depends, $bare, $said, $after);
            }
        }

        return null;
    }

    /**
     * The clause that gives what was read, with everything about the change in one made-up keyword.
     *
     * @param string      $who
     * @param array       $found   See {@see changesIn()}.
     * @param string|null $lasts   Null when the card does not say.
     * @param string      $depends ` as long as …`, or a space when that was said before.
     * @param bool        $bare
     * @param string      $said    The card's own words.
     * @param string      $after
     *
     * @return string|null
     */
    private static function changeGiven(string $who, array $found, ?string $lasts, string $depends, bool $bare, string $said, string $after): ?string
    {
        ['change' => $change, 'keywords' => $keywords, 'gets' => $gets, 'happens' => $happens] = $found;
        // Said once as it resolves, or always so.
        // `It gains haste.`: for good, when nothing says how long (rule 611.2c).
        $gains = $found['gains'] && $lasts === null && $depends === '';
        $effect = $lasts !== null || $happens || $gains || $bare || preg_match('/\btarget\b|^(?:it|they|that .+|those .+|the .+)$/i', $who) && $depends === '' && ! $found['is'];
        $effect = $effect || $depends === '' && preg_match('/^(?:it|they|(?:that|those|the) \w+)$/i', $who) === 1;
        if ($effect && $depends !== '' || $change === [] && ! $gains && ($lasts === null || $lasts === 'until end of turn') && preg_grep('/^'.self::LOSES.'/', $keywords) === []) {
            return null;
        }
        if ($effect && ($until = self::lastsUntil($lasts)) !== null) {
            array_unshift($keywords, self::LASTS.$until);
        } elseif ($effect && $lasts !== 'until end of turn') {
            return null;
        }
        if ($change !== []) {
            array_splice($keywords, (int) str_starts_with($keywords[0] ?? '', self::LASTS), 0, [self::BECOMES.json_encode($change, JSON_THROW_ON_ERROR)]);
        }
        $one = ! $bare && preg_match(self::ONE, $who) === 1 && ! str_ends_with($who, ' each') && ! preg_match('/^(?:up to )?(?:two|three|X|any number of)\b/i', $who);
        $verb = $effect ? ($one ? 'gains' : 'gain') : ($one ? 'has' : 'have');
        $write = fn (string $rule) => "{$who} ".($gets === null ? '' : ($one ? 'gets' : 'get')." {$gets} and ")."{$verb} {$rule}".($effect ? ' until end of turn' : rtrim($depends)).(isset($found['where']) ? ", where X is {$found['where']}" : '');

        return self::swapRule($keywords, $write, $said.$after);
    }

    /**
     * How long an effect lasts that does not end this turn, as {@see Changes::stillLasts()} knows it.
     *
     * @param string|null $lasts Null when the card does not say, so for good (rule 611.2c).
     *
     * @return string|null
     */
    private static function lastsUntil(?string $lasts): ?string
    {
        return match (true) {
            $lasts === null => 'always',
            $lasts === 'until your next turn' => 'next turn',
            $lasts === 'until end of combat' => 'combat',
            $lasts === "until the end of its controller's next combat" => 'their combat',
            $lasts === 'until CARDNAME is cast from exile' => 'cast from exile',
            $lasts === 'for as long as CARDNAME remains on the battlefield' => 'stays',
            $lasts === 'for as long as CARDNAME remains tapped' => 'tapped',
            $lasts === 'for as long as you control CARDNAME' => 'controls',
            $lasts === 'for as long as it remains tapped' => 'itself tapped',
            (bool) preg_match('/^for as long as (?:it has|that \w+ has|they have) an? (\S+) counter on (?:it|them)$/', $lasts, $m) => "counter {$m[1]}",
            default => null,
        };
    }

    /**
     * What someone becomes, gets, has and loses: `gets +3/+3, becomes an Angel, and gains flying and lifelink`.
     *
     * @param string      $text
     * @param bool        $still
     * @param string|null $where What X is, in words.
     *
     * @return array{change: array, keywords: string[], gets: string|null, happens: bool, gains: bool, is: bool}|null
     */
    private static function changesIn(string $text, bool $still, ?string $where): ?array
    {
        $found = ['change' => [], 'keywords' => [], 'gets' => null, 'happens' => false, 'gains' => false, 'is' => false];
        foreach ((array) preg_split('/(?:,? and |, )(?='.self::CHANGE_VERBS.' )/', $text) as $clause) {
            if (preg_match('/^gets? ([+-](?:\d+|X)\/[+-](?:\d+|X))$/', $clause, $m) && $found['gets'] === null && ($where !== null || ! str_contains($m[1], 'X'))) {
                $found['gets'] = $m[1];
                // `gets -X/-0 until your next turn, where X is …`: said again after it.
                $found['where'] = str_contains($m[1], 'X') ? $where : null;
            } elseif (preg_match('/^loses? all (?:other )?abilities$/', $clause)) {
                $found['change']['loses'] = true;
            } elseif (preg_match('/^loses? all abilities except mana abilities$/', $clause)) {
                $found['change']['loses'] = 'but mana';
            } elseif (preg_match('/^loses? all other (?:card types|creature types|colors)(?:,? and (?:card types|creature types|colors))*( and abilities)?$/', $clause, $m) && isset($found['change']['types'])) {
                // What it becomes says so already; see becomesA().
                if (isset($m[1])) {
                    $found['change']['loses'] = true;
                }
            } elseif (preg_match('/^loses? all land types and abilities$/', $clause)) {
                $found['change'] += ['landTypes' => false, 'loses' => true];
            } elseif (preg_match('/^loses? all creature types$/', $clause)) {
                $found['change']['creatureTypes'] = false;
            } elseif (preg_match('/^(loses?|can\'t have or gain) ((?:[a-z ]+(?:,? and |, )?)+)$/', $clause, $m)) {
                $lost = preg_split('/,? and |, /', $m[2]);
                if (array_diff($lost, CardDefinition::KEYWORDS, ['protection', 'ward']) !== []) {
                    return null;
                }
                $found['keywords'][] = ($m[1][0] === 'l' ? self::LOSES : self::NEVER_HAS).implode('|', $lost);
            } elseif (preg_match('/^(?:has|have|gains?) (.+)$/', $clause, $m)) {
                $found['gains'] = $found['gains'] || str_starts_with($clause, 'gain');
                if (! self::hadToo($m[1], $found, $where)) {
                    return null;
                }
            } elseif (preg_match('/^isn\'t an? (artifact|enchantment|[A-Z][a-z]+)$/', $clause, $m) && ($found['happens'] || $found['change'] !== []) && ! isset($found['change']['sheds'])) {
                // `becomes blue and isn't an artifact`; `has base power and toughness 5/3, gains trample, and isn't a Human`
                $found['change']['sheds'] = ucfirst($m[1]);
            } elseif (preg_match('/^(?:is|are)(n\'t| not)? (snow|legendary)$/', $clause, $m) && ($m[1] !== '' || $m[2] === 'snow')) {
                $found['is'] = true;
                $found['change'][$m[2]] = $m[1] === '';
            } elseif (preg_match('/^(becomes?|is|are) (.+)$/', $clause, $m)) {
                $found[str_starts_with($m[1], 'become') ? 'happens' : 'is'] = true;
                if (! self::becomesA($m[2], $found, $still, $where)) {
                    return null;
                }
            } elseif (($rule = self::ruleAt($clause)) !== null && $rule['words'] === $clause && ! $rule['you']) {
                array_push($found['keywords'], ...$rule['keywords']);
            } elseif (($rules = self::restrictions($clause)) !== null) {
                array_push($found['keywords'], ...$rules);
            } else {
                return null;
            }
        }
        ksort($found['change']);

        return $found;
    }

    /**
     * What it has: `base power and toughness 4/4, flying, and haste`.
     *
     * @param string      $text
     * @param array       $found
     * @param string|null $where
     *
     * @return bool Whether all of it is read.
     */
    private static function hadToo(string $text, array &$found, ?string $where): bool
    {
        if (preg_match('/^(.*?)(?:,? and )?\bbase (power and (?:base )?toughness|power|toughness) (\w+\/\w+|\d+|X|(?:each )?equal to .+?)(?:(?:,? and |, )((?!toughness|power).+))?$/', $text, $m)) {
            [$one, $other] = explode('/', $m[3]) + [1 => ''];
            if (preg_match('/^(?:each )?equal to (.+)$/', $m[3], $n)) {
                // `equal to that creature's power and toughness`: each to its own.
                $both = preg_match('/^(.+\'s) power and toughness$/', $n[1], $of) === 1;
                [$one, $other] = $both ? [self::sizeOf("{$of[1]} power"), self::sizeOf("{$of[1]} toughness")] : array_fill(0, 2, self::sizeOf($n[1]));
            } else {
                [$one, $other] = [self::sizeOf($one, $where), self::sizeOf($other === '' ? $one : $other, $where)];
            }
            if ($one === null || $other === null || str_contains($m[3], '/') !== str_contains($m[2], ' and ') && ! str_contains($m[3], 'equal')) {
                return false;
            }
            if ($m[2] !== 'toughness') {
                $found['change']['power'] = $one;
            }
            if ($m[2] !== 'power') {
                $found['change']['toughness'] = $other;
            }
            $text = implode(', ', array_filter([rtrim($m[1], ', '), $m[4] ?? ''], fn (string $part) => $part !== ''));
        }
        $text = (string) preg_replace('/(?:,? and |, )?\ball creature types\b/', '', $text, -1, $all);
        if ($all > 0) {
            $found['change']['creatureTypes'] = true;
        }
        if (($keywords = self::keywordList($text)) === null) {
            return false;
        }
        array_push($found['keywords'], ...$keywords);

        return true;
    }

    /**
     * A base power or toughness: a number, or a count after `#` that is worked out later.
     *
     * @param string      $text
     * @param string|null $where What X is.
     *
     * @return int|string|null
     */
    private static function sizeOf(string $text, ?string $where = null): int|string|null
    {
        if (ctype_digit($text)) {
            return (int) $text;
        }
        if ($text === 'X' && $where === null) {
            return '#x';
        }
        if (in_array($text, ['its mana value', 'their mana values'], true)) {
            return '#own mv';
        }
        // `Each planeswalker … is a creature with power and toughness each equal to the number of loyalty counters on it.`
        if (preg_match('/^the number of (\S+) counters on it$/', $text, $m)) {
            return "#own counters {$m[1]}";
        }
        $count = self::quantity($text === 'X' ? (string) $where : $text);

        // What only an event, a target or a choice says is not known where the change is made.
        return $count === null || preg_match('/\b(?:its|that|event|target|prior|sacrificed|host)\b/', $count) ? null : "#{$count}";
    }

    /**
     * What it becomes: `a 4/4 white and blue Elemental creature with flying`.
     *
     * @param string      $text
     * @param array       $found
     * @param bool        $still
     * @param string|null $where
     *
     * @return bool Whether all of it is read.
     */
    private static function becomesA(string $text, array &$found, bool $still, ?string $where): bool
    {
        $change = &$found['change'];
        if (preg_match('/^(.*?),? in addition to (?:its|their|his|her) other (colors and types|colors|(?:creature |land )?types)(.*)$/', $text, $m)) {
            $change['adds'] = true;
            if (str_starts_with($m[2], 'colors')) {
                $change['addsColors'] = true;
            }
            $text = $m[1].$m[3];
        }
        if (preg_match('/^(.*?) (?:that\'s|that is|that are) still (?:an? )?(?:lands?|artifacts?|planeswalkers?|enchantments?)(.*)$/', $text, $m)) {
            [$still, $text] = [true, $m[1].$m[2]];
        }
        // `it becomes an Aura with enchant creature`: what it enchants is read from its own text; see TextParser::parse().
        if ($text === 'an Aura with enchant creature') {
            $change += ['adds' => true, 'subtypes' => ['Aura']];

            return true;
        }
        // `a 4/4 Spirit artifact creature that's no longer an Equipment`
        if (preg_match('/^(.+?) that\'s no longer an? (Equipment|Planeswalker)(.*)$/', $text, $m)) {
            [$text, $change['sheds']] = [$m[1].$m[3], $m[2]];
        }
        if (preg_match('/^(.+?) named ([A-Z](?:(?! with )[\w\' -])+)( with .+)?$/', $text, $m)) {
            [$text, $change['name']] = [$m[1].($m[3] ?? ''), str_replace('_', ', ', $m[2])];
        }
        if (preg_match('/^(.*?)(?:^| )with (.+)$/', $text, $m)) {
            if (! self::hadToo((string) preg_replace('/^(?=power and toughness each equal to )/', 'base ', $m[2]), $found, $where)) {
                return false;
            }
            $text = $m[1];
        }
        if ($text === '') {
            return true;
        }
        $text = (string) preg_replace('/^the (color|basic land type|creature type)(?:(?<=color) or colors)? of your choice$/', 'the chosen $1', $text);
        $text = (string) preg_replace('/^the chosen (?:basic land|creature) type$/', 'the chosen type', $text);
        if (in_array($text, ['the chosen type', 'the chosen color', 'all colors', 'every basic land type', 'every creature type'], true)) {
            match ($text) {
                'the chosen type' => $change['subtypes'] = ['#chosen'],
                'the chosen color' => $change['colors'] = ['#chosen'],
                'all colors' => $change['colors'] = ['W', 'U', 'B', 'R', 'G'],
                'every basic land type' => $change['subtypes'] = ['Plains', 'Island', 'Swamp', 'Mountain', 'Forest'],
                'every creature type' => $change['creatureTypes'] = true,
            };

            return true;
        }
        $text = (string) preg_replace('/^(?:an?|the) /', '', $text);
        // `a legendary creature named Mileva, the Stalwart`: a comma in it is a `_` by now, see WordingText.
        if (preg_match('/^(.+?) named ([A-Z][\w\'-]*(?:_[\w \'-]+)?)$/u', $text, $m)) {
            [$text, $change['name']] = [$m[1], str_replace('_', ', ', $m[2])];
        }
        // `a legendary 4/4 red Dragon creature`: its size is said after that.
        $text = (string) preg_replace('/^(legendary) (\w+\/\w+) /', '$2 $1 ', $text);
        if (preg_match('/^(\w+)\/(\w+) (.+)$/', $text, $m)) {
            [$change['power'], $change['toughness'], $text] = [self::sizeOf($m[1], $where), self::sizeOf($m[2], $where), $m[3]];
            if ($change['power'] === null || $change['toughness'] === null) {
                return false;
            }
        }
        foreach (explode(' ', str_replace(',', '', $text)) as $word) {
            $type = ucfirst((string) preg_replace('/s$/', '', $word));
            if (in_array($word, ['white', 'blue', 'black', 'red', 'green'], true)) {
                $change['colors'][] = self::colorLetter($word);
            } elseif ($word === 'colorless') {
                $change['colors'] ??= [];
            } elseif ($word === 'legendary' || $word === 'snow') {
                $change[$word] = true;
            } elseif (in_array($type, ['Artifact', 'Creature', 'Enchantment', 'Land'], true) && $word === strtolower($word)) {
                $change['types'][] = $type;
            } elseif ($word !== 'and') {
                if (! ctype_upper($word[0]) || in_array($word, ['You', 'Your', 'CARDNAME', 'X'], true) || ($type = ObjectText::singular($word)) === null) {
                    return false;
                }
                $change['subtypes'][] = $type;
            }
        }
        // An artifact creature, and what is still a land, keeps its other types (rule 205.1b).
        if (isset($change['types']) && ($still || in_array('Artifact', $change['types'], true) && in_array('Creature', $change['types'], true))) {
            $change['keeps'] = true;
        }

        return true;
    }

    /** Whether the X of a cost says what something in these effects becomes. */
    private static function changesByX(string $effects): bool
    {
        preg_match_all('/'.self::RULED.'/', $effects, $rules);

        return array_filter($rules[0], fn (string $rule) => str_contains(implode(self::$rules[$rule]['keywords'] ?? []), '"#x"')) !== [];
    }

    /**
     * `As long as CARDNAME isn't on the battlefield, it's a 1/1 Insect creature in addition to its other types.`
     *
     * @param string $line
     *
     * @return string|null A made-up keyword; see {@see CardDefinition::elsewhere()}.
     */
    private static function isElsewhere(string $line): ?string
    {
        if (! preg_match("/^As long as CARDNAME isn't on the battlefield, it's (.+ in addition to its other types)\\.$/", $line, $m)) {
            return null;
        }
        $is = preg_match('/^CARDNAME has ('.self::RULED.')\.$/', self::withoutChanges("CARDNAME is {$m[1]}."), $m) ? self::$rules[$m[1]]['keywords'] ?? [] : [];

        return count($is) === 1 && str_starts_with($is[0], self::BECOMES) ? self::ELSEWHERE.$is[0] : null;
    }

    /**
     * The changes among keywords, as {@see CardDefinition::changed()} takes them.
     *
     * @param string[] $keywords
     *
     * @return array[]
     */
    public static function changesAmong(array $keywords): array
    {
        return array_values(array_map(
            fn (string $keyword) => (array) json_decode(substr($keyword, strlen(self::BECOMES)), true),
            array_filter($keywords, fn (string $keyword) => str_starts_with($keyword, self::BECOMES))
        ));
    }
}
