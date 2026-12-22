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
 * Reads what is copied and how the copy differs: `a token that's a copy of
 * target creature you control, except it's a 1/1 green Frog and it has haste`.
 *
 * The differences are part of what is copied from the copy (rule 707.9), so
 * they are written on its card; see {@see Copies::exceptedCard()}.
 *
 * @since 0.8.0
 */
trait CopyText
{
    /**
     * `Create two tapped tokens that are copies of …`, `For each creature token
     * you control, create a token that's a copy of that creature` as an effect.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function copiedToken(string $sentence): ?array
    {
        $each = null;
        if (preg_match("/^For each ([^,]+), (create .+? (?:a copy|copies) of) (?:it|that (?:creature|permanent|artifact|token))(?=,|$)(.*)$/i", $sentence, $m)) {
            if (($each = self::whatIsCopied($m[1])) === null) {
                return null;
            }
            $sentence = "{$m[2]} CARDNAME{$m[3]}";
        }
        if (! preg_match("/^create (\\w+) (tapped(?: and attacking)? )?tokens? that(?:'s a copy| are copies) of ([^,]+?)( and that's tapped and attacking)?(?:, except (.+))?$/i", $sentence, $m) || ($count = self::amount($m[1])) === null) {
            return null;
        }
        $of = $each === null ? self::copySource($m[3]) : ['of' => "{{$each}}"];
        $except = ($m[5] ?? '') === '' ? [] : self::copyExceptions($m[5]);
        if ($of === null || $except === null) {
            return null;
        }
        $how = $m[2].($m[4] ?? '');

        return ['type' => 'copy_token'] + $of + ($count === 1 ? [] : ['amount' => $count])
            // Until end of turn is as long as it matters.
            + ($except === ['text' => 'Haste'] ? ['haste' => true] : ($except === [] ? [] : ['except' => $except]))
            + ($how === '' ? [] : [str_contains($how, 'attacking') ? 'attacking' : 'tapped' => true]);
    }

    /**
     * `nontoken creature you control` as a selector.
     *
     * @param string $words
     *
     * @return string|null
     */
    private static function whatIsCopied(string $words): ?string
    {
        $words = (string) preg_replace('/ you control$/', '', $words, 1, $yours);
        $fits = self::whatFits($words);
        // `any creature on the battlefield with mana value less than or equal to the amount of mana spent to cast CARDNAME`
        $read = $fits === null ? ObjectText::read($words, true) : null;
        $fits ??= $read !== null && $read['rest'] === '' && $read['noun'] === '' ? $read['selector'] : null;

        return $fits === null ? null : $fits.($yours === 1 ? '&you' : '');
    }

    /**
     * What is copied: CARDNAME, what it is attached to, a target, or what the
     * event was about (`THATONE`; see {@see TriggerText::triggerBody()}).
     *
     * @param string $words
     *
     * @return array|null
     */
    private static function copySource(string $words): ?array
    {
        return match (true) {
            $words === 'CARDNAME' => ['self' => true],
            $words === 'THATONE' => ['entering' => true],
            $words === 'the exiled card' => ['exiled' => 'one {any}'],
            (bool) preg_match('/^(?:enchanted|equipped) (?:creature|artifact|permanent|enchantment|land)$/', $words) => ['enchanted' => true],
            ($kind = self::TARGETS[strtolower($words)] ?? null) !== null => self::isPermanentTarget($words) || preg_match('/_card_(?:yours|graveyard)/', $kind) ? ['target' => $kind] : null,
            default => null,
        };
    }

    /**
     * `CARDNAME becomes a copy of target land, except it has this ability`,
     * `Each other creature becomes a copy of …`.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function becomesCopy(string $sentence): ?array
    {
        if (! preg_match('/^(CARDNAME|Each [^,]+?) becomes a copy of ([^,]+?(?:, [a-z]+, or [a-z]+|, [a-z]+, [a-z]+, or [a-z]+)?)( until end of turn)?(?:, except (.+?))?( until end of turn)?$/', $sentence, $m)) {
            return null;
        }
        $of = self::copySource($m[2]);
        $except = ($m[4] ?? '') === '' ? [] : self::copyExceptions($m[4]);
        $who = $m[1] === 'CARDNAME' ? '' : self::whatIsCopied((string) preg_replace('/^Each (other )?/', '', $m[1]));
        if ($of === null || isset($of['self']) || $except === null || $who === null) {
            return null;
        }

        return ['type' => 'become_copy'] + $of + ($who === '' ? [] : ['who' => '{'.(str_starts_with($m[1], 'Each other ') ? 'other&' : '')."{$who}}"])
            + (($m[3] ?? '') !== '' || ($m[5] ?? '') !== '' ? ['until' => 'end'] : []) + ($except === [] ? [] : ['except' => $except]);
    }

    /**
     * `Target artifact you control becomes a copy of another target creature`:
     * the one that becomes it is chosen first.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function targetBecomesCopy(string $sentence): ?array
    {
        if (! preg_match('/^(?<who>target [^,]+?) becomes (?<copy>a copy of (?<other>(?:up to one )?(?:an)?other )?target .+)$/i', $sentence, $m)
            || ($who = self::controlled(lcfirst($m['who']))) === null || ! isset($who['target'])
            || ($copy = self::becomesCopy('CARDNAME becomes '.(string) preg_replace('/^a copy of (up to one )?(?:an)?other target /', 'a copy of $1target ', $m['copy']))) === null || ! isset($copy['target'])) {
            return null;
        }

        return [['type' => 'chosen'] + $who + ($m['other'] === '' ? [] : ['distinctTargets' => 2]), ['with' => 'previous'] + $copy];
    }

    /**
     * `You may have CARDNAME enter tapped as a copy of any land card in a graveyard, except …`
     *
     * @param string $line
     *
     * @return array{of: string, graveyard: bool, tapped: bool, except: array, if?: string}|null
     */
    private static function entersAsCopy(string $line): ?array
    {
        $line = (string) preg_replace('/^(?:'.self::ABILITY_WORDS.') — /u', '', $line);
        if (! preg_match('/^(?:If ([^,]+), )?you may have CARDNAME enter (tapped )?as a copy of (?:any|an?) ([^,]+?)( on the battlefield(?= with |,|\.|$)| in a graveyard)?(?<than> with mana value less than or equal to [^,]+?)?(?:, except (.+?))?\.?$/i', $line, $m)) {
            return null;
        }
        $graveyard = ($m[4] ?? '') === ' in a graveyard';
        if ($graveyard && ! str_ends_with($m[3], ' card')) {
            return null;
        }
        $of = $graveyard ? self::whatFits(substr($m[3], 0, -5), false) : self::whatIsCopied($m[3].($m['than'] ?? ''));
        $except = ($m[6] ?? '') === '' ? [] : self::copyExceptions($m[6]);
        $if = $m[1] === '' ? '' : self::condition($m[1]);
        if ($of === null || $except === null || $if === null || isset($except['this'])) {
            return null;
        }

        return ['of' => "{{$of}}", 'graveyard' => $graveyard, 'tapped' => $m[2] !== '', 'except' => $except] + ($if === '' ? [] : ['if' => $if]);
    }

    /**
     * An ability with its own text where a copy is to have `this ability` too.
     *
     * @param array $ability
     *
     * @return array
     */
    private static function copyingItself(array $ability): array
    {
        $add = function (array $effect) use (&$add, $ability): array {
            if (isset($effect['except']['this'])) {
                unset($effect['except']['this']);
                $effect['except']['text'] = trim(($effect['except']['text'] ?? '')."\n".$ability['text']);
            }
            if (is_array($effect['then'] ?? null)) {
                $effect['then'] = array_map($add, $effect['then']);
            }

            return $effect;
        };
        $ability['effects'] = array_map($add, $ability['effects'] ?? []);

        return $ability;
    }

    /**
     * How a copy differs: `it isn't legendary and it's a Zombie in addition to its other types`.
     *
     * @param string $text After `except`.
     *
     * @return array{name?: string, power?: string, toughness?: string, colors?: string[], addColors?: string[], types?: string[], subtypes?: string[], onlySubtypes?: string[], legendary?: bool, this?: bool, counters?: int|string, text?: string}|null
     */
    private static function copyExceptions(string $text): ?array
    {
        $colors = 'white|blue|black|red|green';
        $except = [];
        // A trigger about another object calls that CARDNAME while it is read; see TriggerText::triggerBody().
        $rest = (string) preg_replace("/(^|, | and )CARDNAME(?='s an? |'s \\d|'s legendary| isn't | has | enters )/", '$1it', $text);
        while ($rest !== '') {
            if (preg_match("/^(?:it|they|the tokens?|he|she) (?:isn't|aren't) legendary|^(?:it's|they're|he's|she's) not legendary/", $rest, $m)) {
                $except['legendary'] = false;
            } elseif (preg_match("/^(?:it|he|she)'s legendary(?: in addition to (?:its|his|her) other types)?/", $rest, $m)) {
                $except['legendary'] = true;
            } elseif (preg_match('/^it enters with (\w+) additional \+1\/\+1 counters? on it/', $rest, $m) && ($n = self::amount($m[1])) !== null) {
                $except['counters'] = $n;
            } elseif (preg_match("/^(?:its|his|her) name is ([A-Z][\\w' -]*?)(?=, | and |$)/", $rest, $m)) {
                $except['name'] = $m[1];
            } elseif (preg_match("/^(?:it|he|she)'s (?:an? )?(?:(\\d+)\\/(\\d+)\\b ?)?((?:(?:{$colors})(?:,? and |, | )?)*)((?:[A-Z][\\w'-]* )*)((?:(?:artifact|enchantment|creature|land) ?)*)(in addition to (?:its|his|her) other (?:colors and )?(?:creature )?types)?(?=, | and |$)/", $rest, $m)
                && trim($m[1].$m[3].$m[4].$m[5]) !== '' || preg_match("/^(?:it|he|she)'s (?:an? )?(?:(\\d+)\\/(\\d+) )?((?:(?:{$colors})(?:,? and |, | )?)*)((?:[A-Z][\\w'-]*(?: |$))*)()(?=, |and |$)/", $rest, $m) && trim($m[1].$m[3].$m[4]) !== '') {
                $added = ($m[6] ?? '') !== '';
                if ($m[1] !== '') {
                    [$except['power'], $except['toughness']] = [$m[1], $m[2]];
                }
                preg_match_all("/{$colors}/", $m[3], $named);
                if ($named[0] !== []) {
                    $except[$added && str_contains($m[6], 'colors') ? 'addColors' : 'colors'] = array_map(fn (string $color) => self::COLOR_WORDS[$color], $named[0]);
                }
                if (trim($m[4]) !== '') {
                    // `it's a 1/1 green Frog`: no other creature type.
                    $except[$added ? 'subtypes' : 'onlySubtypes'] = explode(' ', trim($m[4]));
                }
                if (trim($m[5]) !== '') {
                    if (! $added) {
                        return null;
                    }
                    $except['types'] = array_map('ucfirst', explode(' ', trim($m[5])));
                }
                $m[0] = rtrim($m[0]);
            } elseif (preg_match('/^(?:it|he|she|they) ha(?:s|ve) (.+)$/', $rest, $m)) {
                // Everything to the end, or up to the next `and it …`.
                $has = preg_split("/,? and (?=(?:it|he|she|its)(?:'s| ))|, (?=(?:it|he|she|its)(?:'s| ))/", $m[1], 2)[0];
                // `it has flying and this ability`: see copyingItself().
                $given = (string) preg_replace('/(?:^|,? and )this ability$/', '', $has);
                if ($given !== $has) {
                    $except['this'] = true;
                }
                if ($given !== '') {
                    if (($keywords = self::keywordList($given)) === null) {
                        return null;
                    }
                    $except['text'] = trim(($except['text'] ?? '')."\n".self::tokenText($keywords));
                }
                $m[0] = substr($rest, 0, strlen($m[0]) - strlen($m[1]) + strlen($has));
            } else {
                return null;
            }
            $rest = (string) preg_replace('/^(?:, and |, | and )/', '', substr($rest, strlen($m[0])), 1, $joined);
            if ($rest !== '' && $joined === 0) {
                return null;
            }
        }

        return $except;
    }
}
