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
 * Reads which counters go on what, the same way for every kind of counter.
 *
 * `Put a +1/+1 counter and a flying counter on target creature you control`
 * says how many of which kinds, and on what: the card itself, a target, each of
 * several, one its controller chooses, or what the sentence before was about.
 *
 * @since 0.8.0
 */
trait CounterText
{
    /**
     * `Put …` and `Remove …` with counters.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function countersOn(string $sentence): ?array
    {
        if (! preg_match('/^(put|remove) (.+? counters?) (on|from) (.+)$/i', $sentence, $m) || (strtolower($m[1]) === 'put') !== (strtolower($m[3]) === 'on')) {
            return null;
        }
        // `… on each creature you control and a loyalty counter on each planeswalker you control`: twice.
        if (preg_match('/^(.+?),? and (\w+ (?:[+-]1\/[+-]1|[a-z ]+?) counters? '.$m[3].' .+)$/i', $m[4], $twice)) {
            // `… on target creature and a -1/-1 counter on another target creature`: another than the first, which may be CARDNAME.
            $another = str_starts_with($twice[1], 'target ') && str_contains($twice[2], ' another target ');
            $one = self::countersOn("{$m[1]} {$m[2]} {$m[3]} {$twice[1]}");
            $two = self::countersOn("{$m[1]} ".($another ? str_replace(' another target ', ' target ', $twice[2]) : $twice[2]));
            if ($one === null || $two === null || $another && count($one) + count($two) > 2) {
                return null;
            }

            return [...($another ? [['distinctTargets' => 2] + $one[0]] : $one), ...$two];
        }
        $where = self::countersWhere($m[4]);
        $kinds = self::counterList($m[2], strtolower($m[1]) === 'remove');
        if ($where === null || $kinds === null) {
            return null;
        }
        [$where, $count, $least] = $where;
        // One effect a kind; all about the same target.
        $effects = [];
        foreach ($kinds as $i => [$amount, $kind]) {
            $effects[] = ['type' => strtolower($m[1]) === 'put' ? 'counters' : 'remove_counters', 'amount' => $amount] + ($kind === '+1/+1' ? [] : ['kind' => $kind])
                + ($i > 0 && isset($where['target']) ? ['sameTarget' => true] : $where);
        }
        if (count($effects) > 1 && ($count > 1 || isset($where['among']))) {
            return null;
        }
        $effects = $count === 1 ? $effects : self::repeatedTargets($effects[0], $count);
        // `up to two target creatures`, `one or two target creatures`: the rest may be left out.
        for ($i = $least; $i < $count; $i++) {
            $effects[$i] = ['target' => "?{$where['target']}"] + $effects[$i];
        }

        return $effects;
    }

    /**
     * `a +1/+1 counter, a reach counter, and a deathtouch counter`.
     *
     * @param string $text
     * @param bool   $any  Whether `a counter` of any kind is one.
     *
     * @return array<array{int|string, string}>|null How many of which kind.
     */
    private static function counterList(string $text, bool $any = false): ?array
    {
        $kinds = [];
        foreach (preg_split('/, and |, | and /', $text) as $part) {
            if ($any && preg_match('/^(\w+) counters?$/', $part, $m)) {
                $m[2] = 'any';
            } elseif (! preg_match('/^(\w+)(?: additional)? ([+-]1\/[+-]1|(?:first |double )?[a-z]+) counters?$/i', $part, $m) || ! in_array($m[2], ['+1/+1', '-1/-1'], true) && ! ctype_lower(str_replace(' ', '', $m[2]))) {
                return null;
            }
            // Those are not put on objects, and `additional` ones are more than a line says.
            if (in_array($m[2], ['poison', 'energy', 'experience', 'rad', 'additional', 'more'], true) || ! is_int($n = self::amount(strtolower($m[1]))) && $n !== 'X') {
                return null;
            }
            $kinds[] = [$n, $m[2]];
        }

        return $kinds;
    }

    /**
     * What counters are put on or removed from.
     *
     * @param string $text
     *
     * @return array{0: array, 1: int, 2: int}|null How an effect names it, how many targets there are at most, and at least.
     */
    private static function countersWhere(string $text): ?array
    {
        if ($text === 'CARDNAME') {
            return [['self' => true], 1, 1];
        }
        if (preg_match('/^(?:enchanted|equipped) (?:creature|permanent|artifact|land|planeswalker)$/', $text)) {
            return [['enchanted' => true], 1, 1];
        }
        // `one or two target creatures`: how many of them, and from which on one may be left out.
        if (preg_match('/^(?:each of )?(?:(up to |one or )?(one|two|three|four|five) )?((?:an)?other )?(target .+)$/', $text, $m)) {
            $count = ($m[2] ?? '') === '' ? 1 : (int) self::amount($m[2]);
            $phrase = strtolower(($m[3] === '' ? '' : 'another ').($count > 1 ? (string) preg_replace('/^target ((?:[\w\/-]+ )*?)(\w+)s\b/', 'target $1$2', $m[4]) : $m[4]));
            if (isset(self::TARGETS[$phrase])) {
                return self::isPermanentTarget($phrase) ? [['target' => self::TARGETS[$phrase]], $count, ['up to ' => 0, 'one or ' => 1][$m[1]] ?? $count] : null;
            }

            // `target Elf you control`, or a made-up type that stands for a description; see DescribedText.
            return preg_match('/^target ([A-Z][a-z]+?)s?( you control)?$/', $m[4], $typed) && ($type = self::subtypeOf($typed[1])) !== null
                ? [['target' => ($m[3] === '' ? '' : 'other&').self::typeSelector($type).($typed[2] ?? '' ? '&you' : '')], $count, ['up to ' => 0, 'one or ' => 1][$m[1]] ?? $count] : null;
        }
        if (preg_match('/^(each|an?|another) (.+)$/', $text, $m) && ($which = self::whichPermanents($m[2])) !== null) {
            return [[$m[1] === 'each' ? 'all' : 'among' => $which.($m[1] === 'another' ? '&other' : '')], 1, 1];
        }

        return null;
    }

    /**
     * `other creature you control with flying`, `Elf you control other than CARDNAME`, as a selector.
     *
     * @param string $text
     *
     * @return string|null
     */
    private static function whichPermanents(string $text): ?string
    {
        $other = (string) preg_replace('/^other |,? other than CARDNAME$/', '', $text);
        $read = ObjectText::read($other);
        if ($read === null || $read['noun'] !== '' || ! preg_match('/^(?: (you control)| (you don\'t control|an opponent controls|your opponents control))?$/', $read['rest'], $m)) {
            return null;
        }

        return $read['selector'].(isset($m[2]) ? '&opp' : (isset($m[1]) ? '&you' : '')).($other === $text ? '' : '&other');
    }

    /**
     * `CARDNAME enters with a flying counter and two +1/+1 counters on it if you cast it from your hand.`
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool
     */
    private static function entersWithCounters(string $line, array &$result): bool
    {
        if (! preg_match('/^CARDNAME enters with (.+?) on (?:it|her|him|them)\.?$/', $line, $m) || ($kinds = self::counterList($m[1])) === null) {
            return false;
        }
        foreach ($kinds as [$n, $kind]) {
            if ($kind === '+1/+1' && $result['counters'] === 0) {
                $result['counters'] = $n;
            } elseif (in_array($kind, ['+1/+1', '-1/-1'], true) || isset($result['otherCounters'][$kind])) {
                return false;
            } else {
                $result['otherCounters'][$kind] = $n;
            }
        }

        return true;
    }

    /**
     * `Each other Elf you control enters with an additional +1/+1 counter on
     * it.`, also under a condition, or for each of something; see
     * Game::putOntoBattlefield().
     *
     * @param string $line
     *
     * @return string[]|null What the permanent that says so is written down to do.
     */
    private static function othersEnterWithCounters(string $line): ?array
    {
        $line = (string) preg_replace('/\.$/', '', $line);
        if (str_contains($line, '. ') || ! str_contains($line, ' additional ')) {
            return null;
        }
        [$does, $if] = self::underCondition($line, self::lastingCondition(...)) ?? [$line, null];
        if (! preg_match('/^(?:each )?(.+) enters? with (.+? counters?) on (?:it|them)(?: for each (.+))?$/i', $does, $m) || str_contains($m[1], 'CARDNAME') || ($kinds = self::counterList($m[2])) === null) {
            return null;
        }
        // `Other creatures you control`, `Creatures you control`: read as one of them.
        $which = self::whichPermanents(lcfirst($m[1])) ?? self::whichPermanents($m[1]);
        $count = isset($m[3]) ? self::numberOf($m[3]) : null;
        if ($which === null || isset($m[3]) && ($count === null || preg_match('/\b(?:its|that|sacrificed)\b/', $count))) {
            return null;
        }

        return array_map(fn (array $kind) => "entering {{$which}} gets {$kind[0]} {$kind[1]}".($count === null ? '' : " for each {$count}").($if === null ? '' : " if {$if}"), $kinds);
    }
}
