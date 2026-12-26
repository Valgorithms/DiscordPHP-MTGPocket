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
        // Crystalline Giant: `put a missing counter at random from among flying, first strike, …, and +1/+1 on CARDNAME`, one of those it doesn't have on it.
        if (preg_match('/^put a missing counter at random from among ((?:[a-z +\/\d]+, )+)and ([a-z +\/\d]+) on CARDNAME$/i', $sentence, $m)) {
            return [['type' => 'missing_counter', 'kinds' => [...explode(', ', rtrim($m[1], ', ')), $m[2]]]];
        }
        // `For each creature you control with power greater than its base power, put a number of +1/+1 counters on that creature equal to the difference`
        if (preg_match('/^for each (?<what>[^,]+? with power greater than its base power), put a number of \+1\/\+1 counters on that creature equal to the difference$/i', $sentence, $m)) {
            return ($all = self::whichPermanents($m['what'])) === null ? null : [['type' => 'counters', 'amount' => 1, 'all' => '{'.$all.'}', 'ofItsOwn' => 'self growth']];
        }
        if (! preg_match('/^(put|remove) (.+? counters?(?: from among [a-z ,]+? (?:and|or) [a-z ]+?)?) (on|from) (.+)$/i', $sentence, $m) || (strtolower($m[1]) === 'put') !== (strtolower($m[3]) === 'on')) {
            return null;
        }
        // `… on each creature you control and a loyalty counter on each planeswalker you control`: twice.
        if (preg_match('/^(.+?),? and (\w+ (?:[+-]\d\/[+-]\d|[a-z ]+?) counters? '.$m[3].' .+)$/i', $m[4], $twice)) {
            // `… on target creature and a -1/-1 counter on another target creature`: another than the first, which may be CARDNAME.
            $another = str_starts_with($twice[1], 'target ') && str_contains($twice[2], ' another target ');
            $one = self::countersOn("{$m[1]} {$m[2]} {$m[3]} {$twice[1]}");
            $two = self::countersOn("{$m[1]} ".($another ? str_replace(' another target ', ' target ', $twice[2]) : $twice[2]));
            if ($one === null || $two === null || $another && count($one) + count($two) > 2) {
                return null;
            }

            return [...($another ? [['distinctTargets' => 2] + $one[0]] : $one), ...$two];
        }
        $where = self::countersWhere((string) preg_replace('/(\btarget permanent) or opponent$/', '$1', $m[4], 1, $either));
        if ($either > 0 && isset($where[0]['target'])) {
            $where[0]['target'] = "oneof{{$where[0]['target']} // opponent}";
        }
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
     * `Remove all counters from …`, `Double the number of +1/+1 counters on …`,
     * `Move a counter from CARDNAME onto …`, `Put its counters on …`.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function countersChanged(string $sentence): ?array
    {
        $kinds = '(?:([+-]\d\/[+-]\d|[a-z]+) )?';
        $on = fn (string $where): ?array => ($found = self::countersWhere($where)) === null || $found[1] > 1 || isset($found[0]['among']) ? null
            : (isset($found[0]['target']) && $found[2] === 0 ? ['target' => "?{$found[0]['target']}"] : $found[0]);
        // `… from among all permanents`, `… from target artifact, creature, planeswalker, or opponent`: their player says how many of each.
        if (preg_match("/^remove (?:(all)|(any number of)|up to (\\w+)) {$kinds}counters? from (?:among (?:all )?(.+?)(?: on the battlefield)?|(.+))$/i", $sentence, $m)) {
            $where = match (true) {
                $m[5] !== '' => ($which = self::whichPermanents($m[5])) === null ? null : ['all' => $which],
                str_ends_with($m[6], ', or opponent') => ($found = $on((string) preg_replace('/, (\w+), or opponent$/', ', or $1', $m[6]))) === null ? null : ['target' => "oneof{{$found['target']} // opponent}"],
                str_ends_with($m[6], ' or opponent') => ($found = $on(substr($m[6], 0, -12))) === null ? null : ['target' => "oneof{{$found['target']} // opponent}"],
                default => $on($m[6]),
            };
            $n = $m[1] !== '' ? 'all' : ($m[2] !== '' ? Game::MOST_COUNTERS : self::amount($m[3]));

            return $n === null || $where === null ? null : [['type' => 'remove_counters', 'amount' => $n, 'kind' => $m[4] === '' ? 'any' : $m[4]] + ($n === 'all' ? [] : ['upto' => true]) + $where];
        }
        // `For each kind of counter on target permanent, put another counter of that kind on it or remove one from it.`
        if (preg_match('/^for each kind of counter on (target .+), put another counter of that kind on it or remove one from it$/i', $sentence, $m) && ($where = $on($m[1])) !== null) {
            return [['type' => 'tally', 'kind' => 'any'] + $where];
        }
        if (preg_match("/^put an? {$kinds}counter on (target .+) or remove one from it$/i", $sentence, $m) && $m[1] !== '' && ($where = $on($m[2])) !== null) {
            return [['type' => 'tally', 'kind' => $m[1]] + $where];
        }
        if (preg_match('/^put another counter of one kind already on (.+) on it$/i', $sentence, $m) && ($where = $m[1] === 'target permanent or player' ? ['target' => 'permanent_or_player'] : $on($m[1])) !== null) {
            return [['type' => 'more_of_each', 'single' => true] + $where];
        }
        if (preg_match('/^put a counter of a kind among permanents you control that it doesn\'t have on (.+)$/i', $sentence, $m) && ($where = $on($m[1])) !== null) {
            return [['type' => 'more_of_each', 'single' => true, 'from' => '{permanent&you}'] + $where];
        }
        if (preg_match('/^double the number of (each kind of counter|([+-]\d\/[+-]\d|[a-z]+) counters) on (.+)$/i', $sentence, $m) && ($where = $on($m[3])) !== null) {
            return [['type' => 'double_counters'] + ($m[2] === '+1/+1' ? [] : ['kind' => $m[2] === '' ? 'any' : $m[2]]) + $where];
        }
        // `Move a counter from target permanent you control onto a second target permanent.`: two targets, that must differ.
        if (preg_match("/^move (all|any number of|one or more|\\w+) {$kinds}counters? from (CARDNAME|target .+?|(?:among |all )?[^.,]+?) onto (.+)$/i", $sentence, $m)
            && ($n = ['all' => 'all', 'any number of' => 'any', 'one or more' => 'some'][strtolower($m[1])] ?? self::amount($m[1])) !== null) {
            $moves = ['type' => 'move_counters', 'amount' => $n, 'kind' => $m[2] === '' ? 'any' : $m[2], 'from' => $m[3] === 'CARDNAME' ? 'self' : 'chosen'];
            // `… from target creature onto CARDNAME`, `… from other permanents you control onto CARDNAME`
            if ($m[3] !== 'CARDNAME' && preg_match('/^(?:CARDNAME|it)$/', $m[4])) {
                if (str_starts_with($m[3], 'target ')) {
                    return ($from = $on($m[3])) === null ? null : [['from' => 'aimed'] + $moves + $from];
                }
                $group = is_int($n) ? null : self::whichPermanents((string) preg_replace('/^(?:among|all) /', '', $m[3]));

                return $group === null ? null : [['from' => "all {$group}", 'self' => true] + $moves];
            }
            if ($m[3] !== 'CARDNAME' && ! str_starts_with($m[3], 'target ')) {
                return null;
            }
            if ($m[3] === 'CARDNAME') {
                return ($where = $on($m[4])) === null || ! isset($where['target']) ? null : [$moves + $where];
            }
            $from = $on($m[3]);
            $to = preg_match('/^(?:an)?other target |^a second target |^target /', $m[4]) ? $on((string) preg_replace('/^(?:another|a second) /', '', $m[4])) : null;

            return $from === null || $to === null ? null : [['type' => 'chosen', 'distinctTargets' => 2] + $from, $moves + $to];
        }
        if (preg_match("/^put (?:its|those|CARDNAME's) counters on (.+)$/i", $sentence, $m)
            // `… create a token, then put its counters on a creature of those just now.`
            && ($where = $on($m[1]) ?? (str_ends_with($m[1], ' of those just now') ? (self::countersWhere($m[1])[0] ?? null) : null)) !== null && (isset($where['target']) || isset($where['self']) || isset($where['among']))) {
            return [['type' => 'move_counters', 'amount' => 'all', 'kind' => 'any', 'from' => 'that'] + $where];
        }

        return null;
    }

    /**
     * What makes more of the counters or tokens there would be, as a permanent
     * is written down to do it; see Counters::countersBecome().
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function moreCounters(string $line): ?string
    {
        if (preg_match('/^If (?:an effect would create one or more tokens under your control, it creates twice that many of those tokens|one or more tokens would be created under your control, twice that many of those tokens are created) instead\.$/', $line)) {
            return 'tokens times 2';
        }
        if ($line === 'If one or more tokens would be created, twice that many of those tokens are created instead.') {
            return 'all tokens times 2';
        }
        if ($line === 'If you would gain life, you gain twice that much life instead.') {
            return 'gain life times 2';
        }
        if (preg_match('/^If an opponent would mill one or more cards, they mill (?:(twice) that many cards|that many cards plus (\w+)) instead\.$/', $line, $m) && ($m[1] !== '' || is_int(self::amount($m[2])))) {
            return 'opponents mill '.($m[1] !== '' ? 'times 2' : 'plus '.self::amount($m[2]));
        }
        if ($line === 'If you would proliferate, proliferate twice instead.') {
            return 'proliferates twice';
        }
        if ($line === 'If a player would begin an extra turn, that player skips that turn instead.') {
            return 'skips extra turns';
        }
        if ($line === 'If you would get one or more {E}, you get twice that many {E} instead.') {
            return 'counters {any} energy times 2 you players';
        }
        if ($line === 'If you would get one or more {E}, you get that many plus one {E} instead.') {
            return 'counters {any} energy plus 1 you players';
        }
        if ($line === 'If you would get one or more counters, you get that many plus one of each of those kinds of counters instead.') {
            return 'counters {any} any plus 1 got players';
        }
        if ($line === 'If an opponent would put one or more counters on a permanent or player, they put half that many of each of those kinds of counters on that permanent or player instead, rounded down.') {
            return 'counters {any} any half 2 opp players';
        }
        $kind = '(?:([+-]\d\/[+-]\d|[a-z]+) )?counters';
        $many = "(twice that many|that many plus one)(?: of each of those kinds of| {$kind}|(?= -1\\/-1 counters minus one)| [+-]1\\/[+-]1 counters)?";
        if (! preg_match("/^If (?:one or more {$kind} would be put on|(you) would put one or more {$kind} on|(an effect) would put one or more {$kind} on) (.+?), (.+) instead\\.$/", $line, $m)) {
            return null;
        }
        $which = $m[1] ?: (($m[3] ?? '') ?: (($m[5] ?? '') ?: 'any'));
        // Said again in so many words: only how many is new.
        $how = match (true) {
            str_contains($m[7], 'twice that many') => 'times 2',
            str_contains($m[7], 'that many plus one') => 'plus 1',
            (bool) preg_match('/^that many \S+ counters minus one are put on /', $m[7]) => 'minus 1',
            default => null,
        };
        $where = preg_replace('/ or player$/', '', $m[6]);
        $selector = $where === 'CARDNAME' ? 'self' : (preg_match('/^(an?|another) (.+)$/', $where, $one) ? self::whichPermanents($one[2]) : null);
        // Only what doubles what you put on a player is known; see Counters::playerCountersBecome().
        $players = $where !== $m[6];
        if ($how === null || $selector === null || $players && ($m[2] === '' || $how !== 'times 2') || preg_match('/\b(?:and|then|when|draw|if)\b|\. /', $m[7])) {
            return null;
        }

        return "counters {{$selector}} {$which} {$how}".($m[2] !== '' ? ' you' : '').($m[4] !== '' ? ' effect' : '').($players ? ' players' : '');
    }

    /**
     * `Whenever one or more +1/+1 counters are put on a creature you control, …`;
     * see Counters::countersWerePut().
     *
     * @param string $line
     * @param array  $m
     * @param array  $result
     *
     * @return bool|null
     */
    private static function readCountersPut(string $line, array $m, array &$result): ?bool
    {
        preg_match('/^Whenever (?:(you) put (one or more|an?)|(one or more|an?)) (?:([+-]\d\/[+-]\d|[a-z]+) )?counters? (?:(?:are|is) put )?on (an? [A-Z]\w+, [A-Z]\w+, or [A-Z][^,]+|.+?)(?<!plus), (.+)$/', $line, $w);
        if ($w === []) {
            return null;
        }
        $where = $w[5];
        $text = $w[6];
        $kind = $w[4] === '' ? 'any' : $w[4];
        $extra = ['counterKind' => $kind] + ($w[1] === '' ? [] : ['byYou' => true]);
        if ($where === 'CARDNAME') {
            $extra['onItself'] = true;
        } elseif (preg_match('/^(an?|another|one or more(?: other)?) (.+)$/', $where, $one)) {
            // `one or more Humans you control`: once for all of them.
            $several = str_starts_with($one[1], 'one or more');
            $which = self::whichPermanents($one[2]);
            if ($which === null) {
                return null;
            }
            $extra += ['objectKind' => '{'.$which.(str_contains($one[1], 'other') ? '&other' : '').'}'] + ($several ? ['batch' => true] : []);
        } elseif (preg_match('/^\w+s you control$/', $where) && ($which = self::whichPermanents($where)) !== null) {
            $extra += ['objectKind' => '{'.$which.'}'];
        } else {
            return null;
        }
        if (preg_match("/^if it's the first time (?:([+-]\d\/[+-]\d) )?counters have been put on that (?:creature|permanent) this turn, (.+)$/", $text, $first)) {
            if (($first[1] ?: 'any') !== $kind) {
                return null;
            }
            [$extra['firstTime'], $text] = [true, $first[2]];
        }
        $each = ($w[2] !== '' ? $w[2] : $w[3]) !== 'one or more';

        return self::triggerBody($line, $each ? 'counter_put' : 'counters_put', $text, $extra, $result) ?: null;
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
        // `your choice of a flying counter or a first strike counter`; see ChoiceText.
        if (! $any && preg_match('/^your choice of (.+)$/i', $text, $m)) {
            // `your choice of X +1/+1 or charge counters`: as many of either.
            if (preg_match('/^(\w+) (\S+) or (\S+) counters$/', $m[1], $as) && (is_int($n = self::amount($as[1])) || $n === 'X')) {
                return ($one = self::oneOfCounters("a {$as[2]} counter or a {$as[3]} counter")) === null ? null : [[$n, $one]];
            }

            return ($one = self::oneOfCounters($m[1])) === null ? null : [[1, $one]];
        }
        // `a +1/+1 counter and a counter from among flying, first strike, lifelink, or vigilance`
        if (! $any && preg_match('/^(?:(.+?),? and )?(a counter from among .+)$/', $text, $m)) {
            $first = $m[1] === '' ? [] : self::counterList($m[1]);

            return $first === null || ($one = self::oneOfCounters($m[2])) === null ? null : [...$first, [1, $one]];
        }
        $kinds = [];
        foreach (preg_split('/, and |, | and /', $text) as $part) {
            if ($any && preg_match('/^(\w+) counters?$/', $part, $m)) {
                $m[2] = 'any';
            } elseif (! preg_match('/^(\w+)(?: additional)? ([+-]\d\/[+-]\d|(?:first |double )?[a-z]+) counters?$/i', $part, $m) || ! preg_match('/^(?:[+-]\d\/[+-]\d|[a-z ]+)$/', $m[2])) {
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
        // `creatures enchanted player controls`: whom the Curse that says so is attached to.
        $other = (string) preg_replace('/ enchanted player controls$/', '', $other, count: $cursed);
        $read = ObjectText::read($other, str_contains($other, ' the chosen '));
        if ($read === null || $read['noun'] !== '' || ! preg_match('/^(?: (you control)| (you don\'t control|an opponent controls|your opponents control))?$/', $read['rest'], $m)) {
            return null;
        }

        return $read['selector'].(isset($m[2]) ? '&opp' : (isset($m[1]) ? '&you' : '')).($cursed > 0 ? '&'.Selector::counted('seat_is', 'cursed_seat') : '').(preg_match('/^other |,? other than CARDNAME$/', $text) ? '&other' : '');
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
        if (! preg_match('/^CARDNAME enters with (.+?) on (?:it|her|him|them)(?: if the chosen word is ([^.]+))?\.?$/', $line, $m) || ($kinds = self::counterList($m[1])) === null || str_starts_with($kinds[0][1], self::ONE_OF)) {
            return false;
        }
        if (isset($m[2])) {
            // `… with your choice of a flying counter or a first strike counter on it`: `not:other` is itself; see ChoiceText.
            array_push($result['keywords'], ...array_map(fn (array $one) => "entering {not:other} gets {$one[0]} {$one[1]} if chosen {$m[2]}", $kinds));

            return true;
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
        if (str_contains($line, '. ') || str_starts_with($line, 'CARDNAME')) {
            return null;
        }
        // `… for each Angel you already control`, `… with a number of additional +1/+1 counters on it equal to CARDNAME's power`, `Each creature you control that's a Wolf`
        $line = (string) preg_replace(['/ you already control$/', "/ enters with a number of (additional \\S+ counter)s on it equal to (?:(the number of )|(?=CARDNAME's ))/", "/^Each (\\w+) you control that's an? /"], [' you control', ' enters with an $1 on it for each ', 'Each $1 you control that is a '], $line);
        // `… and as a Mutant in addition to its other types`
        $as = [];
        if (preg_match('/^(?<rest>.+?)(?: and as| and is|(?<alone> enters as)) an? (?<type>[A-Z][a-z]+) in addition to its other types$/', $line, $m) && ($type = self::subtypeOf($m['type'])) !== null) {
            $which = self::whichPermanents(lcfirst((string) preg_replace(['/^Each /', '/ enters? .*$/'], '', $m['rest'])));
            if ($which === null) {
                return null;
            }
            $as = ["entering {{$which}} is {$type}"];
            if ($m['alone'] !== '') {
                return $as;
            }
            // `… equal to CARDNAME's power` is said before the rest of it.
            $line = $m['rest'];
        }
        [$does, $if] = self::underCondition($line, self::lastingCondition(...)) ?? [$line, null];
        if (! preg_match('/^(?:each )?(.+) enters? with (.+? counters?) on (?:it|them)(?: for each (.+))?$/i', $does, $m) || str_contains($m[1], 'CARDNAME') || ($kinds = self::counterList($m[2])) === null) {
            return null;
        }
        // `Other creatures you control`, `Creatures you control`: read as one of them.
        $which = self::whichPermanents(lcfirst($m[1])) ?? self::whichPermanents($m[1]);
        $count = isset($m[3]) ? self::numberOf($m[3]) ?? self::quantity($m[3]) : null;
        // `… for each mana from a Treasure spent to cast it`: the one that enters, which is `new`.
        $count = isset($m[3]) && preg_match('/^(.+ spent to cast) (?:it|them)$/', $m[3], $spent) ? (($of = self::spentAmount("{$spent[1]} THAT")) === null ? null : 'new'.substr($of, 4)) : $count;
        if ($which === null || isset($m[3]) && ($count === null || preg_match('/\b(?:its|that|sacrificed)\b/', $count))) {
            return null;
        }

        return [...$as, ...array_map(fn (array $kind) => "entering {{$which}} gets {$kind[0]} {$kind[1]}".($count === null ? '' : " for each {$count}").($if === null ? '' : " if {$if}"), $kinds)];
    }
}
