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
 * Reads what is done `instead` of the sentence before: `Draw a card. If you
 * control a Snail, draw two cards instead.`, `Destroy target creature. If
 * it's a Zombie, instead exile it.`, `… That creature gets -13/-13 instead if
 * a creature died this turn.`
 *
 * What the sentence before does waits for the opposite of the condition,
 * `ELSE …`, and what is done instead for the condition; it is asked once, as
 * the first of them is reached. See {@see Game::runSteps()}. A condition about
 * the target of the sentence before asks it there as `aimed one`.
 *
 * What a spell was cast with (kicked, bargained, a promised gift, …) is known
 * as it is cast, so that it may have other targets then: those effects are
 * `kicked` and `unkicked`. See {@see CardDefinition::spellEffects()}.
 *
 * @since 0.8.0
 */
trait InsteadText
{
    /**
     * The effects so far with what is done instead of the last sentence.
     *
     * @param string                              $sentence
     * @param array<int, array{0: string, 1: int}> $said    The sentences before, each with how many effects came before it.
     * @param array[]                             $effects
     *
     * @return array[]|null All of them.
     */
    private static function insteadUnder(string $sentence, array $said, array $effects): ?array
    {
        if ($said === [] || ! preg_match('/\binstead\b(?! of )/', $sentence)) {
            return null;
        }
        $sentence = ucfirst((string) preg_replace(['/^(?:'.self::ABILITY_WORDS.') — /u', '/^Then (?=if )/'], '', $sentence));
        $sentence = (string) preg_replace('/\b([Ii]f) (?:it|CARDNAME) was kicked\b/', '$1 CARDNAME was kicked at all', $sentence);
        $asks = array_column($effects, 'target') === [] || ! self::isAboutTarget($sentence, implode('. ', array_column($said, 0))) ? $sentence : self::askingAbout($sentence, 'prior');
        // `… if its controller has three or more poison counters`: of the target.
        $asks = array_column($effects, 'target') === [] ? $asks : (string) preg_replace('/\b([Ii]f) its controller has (\w+) or more poison counters\b/', '$1 poisoned $2 prior', $asks);
        [$does, $if] = self::underCondition(str_starts_with($sentence, 'If ') ? $asks : $sentence, self::condition(...), 'if') ?? ['', ''];
        if ($does === '' && $asks !== $sentence) {
            [$does, $if] = self::underCondition($asks, self::condition(...), 'if') ?? ['', ''];
        }
        [$from, $then] = ($does = self::withoutInstead($does)) === null ? [0, null] : self::insteadOf($does, $said, $effects) ?? [0, null];
        // `Clash with an opponent, then return target creature …. If you win, …`: the clash comes first either way.
        $from += str_contains((string) $if, 'won_clash') && ($effects[$from]['type'] ?? null) === 'clash' ? 1 : 0;
        $asked = array_column([...array_slice($effects, $from), ...$then ?? []], 'ifCondition');
        if ($then === null || array_column($then, 'target') !== [] || self::onlyUnder([...array_slice($effects, $from), ...$then])
            // `Destroy target creature if it has mana value 2 or less.`: both are asked, when that can be said.
            || $asked !== [] && preg_grep('/ (?:AND|OR) |^ELSE /', [...$asked, $if]) !== []) {
            return null;
        }
        // `If you have the city's blessing, you may put that permanent on top … instead.`: whoever doesn't does what was said first.
        $may = str_starts_with((string) $does, 'you may ') && count($then) === 1 && $then[0]['type'] === 'optional_cost' && ! isset($then[0]['else']);
        if ($may && preg_match('/\byou may\b/i', end($said)[0]) !== 1) {
            $then[0]['else'] = array_slice($effects, $from);
        }
        foreach ($effects as $index => &$effect) {
            if ($index >= $from) {
                $effect['ifCondition'] = (isset($effect['ifCondition']) ? "{$effect['ifCondition']} AND " : '').'ELSE '.(isset($effect['target']) ? str_replace(['prior {', 'prior,', 'prior seat '], ['aimed {', 'aimed,', 'aimed seat '], $if) : $if);
            }
        }

        return [...$effects, ...array_map(fn (array $effect) => array_diff_key($effect, ['ifCondition' => true]) + ['ifCondition' => $if.(isset($effect['ifCondition']) ? " AND {$effect['ifCondition']}" : '')], $then)];
    }

    /**
     * What a kicked spell does instead of the last sentence.
     *
     * @param string                              $does    `instead draw two cards`, `draw two cards instead`.
     * @param array<int, array{0: string, 1: int}> $said
     * @param array[]                             $effects
     *
     * @return array[]|null All of the effects.
     */
    private static function insteadKicked(string $does, array $said, array $effects): ?array
    {
        [$from, $then] = ($does = self::withoutInstead($does)) === null ? [0, null] : self::insteadOf($does, $said, $effects) ?? [0, null];
        if ($then === null || self::onlyUnder([...array_slice($effects, $from), ...$then])) {
            return null;
        }
        $aims = array_column(array_slice($effects, $from), 'target');
        foreach ($then as &$effect) {
            // The target of what is not done now is this one's.
            if ($aims !== [] && ($effect['sameTarget'] ?? false)) {
                unset($effect['sameTarget']);
                $effect['target'] = $aims[0];
                if (isset($effect['ifCondition'])) {
                    $effect['ifCondition'] = str_replace(['prior {', 'prior,', 'prior seat '], ['aimed {', 'aimed,', 'aimed seat '], $effect['ifCondition']);
                }
                break;
            }
            if (isset($effect['target'])) {
                break;
            }
        }
        unset($effect);

        return [
            ...array_slice($effects, 0, $from),
            ...array_map(fn (array $effect) => $effect + ['unkicked' => true], array_slice($effects, $from)),
            ...array_map(fn (array $effect) => $effect + ['kicked' => true], $then),
        ];
    }

    /** Whether something waits for a condition of its own. */
    private static function onlyUnder(array $effects): bool
    {
        return array_filter($effects, fn (array $effect) => array_intersect_key($effect, ['insteadIf' => 1, 'kicked' => 1, 'unkicked' => 1, 'kickedAmount' => 1, 'kickedPT' => 1]) !== []) !== [];
    }

    private static function withoutInstead(string $does): ?string
    {
        return preg_match('/^(?|instead (.+)|(.+) instead)$/i', $does, $m) && ! str_contains($m[1], 'instead') ? (str_starts_with($m[1], 'CARDNAME') ? $m[1] : lcfirst($m[1])) : null;
    }

    /**
     * What is done instead of the last sentence, read as said of what that
     * one is about.
     *
     * @param string                              $does
     * @param array<int, array{0: string, 1: int}> $said
     * @param array[]                             $effects
     *
     * @return array{0: int, 1: array[]}|null Which effect is the first not to be done, and what is.
     */
    private static function insteadOf(string $does, array $said, array $effects): ?array
    {
        [$prior, $from] = $said[array_key_last($said)];
        $old = array_slice($effects, $from);
        $prior = (string) preg_replace('/^(?:Then|(?:'.self::ABILITY_WORDS.') —) (.)/u', '$1', $prior);
        $aims = array_column($old, 'target');
        if ($old === [] || ! array_is_list($effects)) {
            return null;
        }
        $same = function (?array $then) use ($aims, $does): ?array {
            // Its own targets, or the one from before.
            if ($then === null || str_contains($does, 'target ')) {
                return $then;
            }
            foreach ($then as &$effect) {
                if (isset($effect['target'])) {
                    if (count($aims) !== 1 || $effect['target'] !== $aims[0]) {
                        return null;
                    }
                    unset($effect['target']);
                    $effect['sameTarget'] = true;
                    if (isset($effect['ifCondition'])) {
                        $effect['ifCondition'] = str_replace(['aimed {', 'aimed,', 'aimed seat '], ['prior {', 'prior,', 'prior seat '], $effect['ifCondition']);
                    }
                    break;
                }
            }

            return $then;
        };
        $then = null;
        foreach (self::saidInstead($does, $prior) as $text) {
            $then ??= $same(self::effects(ucfirst($text).'.'));
        }
        if ($then === null) {
            $all = self::effects(implode('. ', [...array_column($said, 0), ucfirst($does)]).'.');
            $then = $all !== null && count($all) > count($effects) && array_slice($all, 0, count($effects)) == $effects ? array_slice($all, count($effects)) : null;
        }
        foreach ($then === null ? self::withItsTarget($does, $prior) : [] as $text) {
            $then ??= $same(self::effects(ucfirst($text).'.'));
        }
        // `Return target creature card … to your hand. … put that card onto the battlefield instead.`
        if ($then === null && preg_match('/^Return (target .+? card from [\w\' ]+?) to (?!.*\btarget\b)/', $prior, $m)) {
            $chosen = self::effects('Choose '.str_replace(' card from your ', ' card in your ', $m[1]).'. '.ucfirst($does).'.');
            $then = count($chosen ?? []) > 1 && $chosen[0]['type'] === 'chosen' && ($aims[0] ?? null) === $chosen[0]['target'] ? array_slice($chosen, 1) : null;
        }
        // `… on that creature`, of the one that an event is about, as the sentence before said it.
        $whom = $aims === [] && preg_match('/\b(?:that (?:creature|permanent|player|land|artifact)|it)\b/', $does, $m) && preg_match("/\\b{$m[0]}\\b/", $prior) ? $m[0] : null;
        if ($then === null && ! preg_match('/\b(?:its?|that|those|them|they|their|the (?:creature|permanent|card|player))\b/i', (string) preg_replace(['/^it (?=deals )/', ...($whom === null ? [] : ["/\\b{$whom}\\b/"])], 'CARDNAME ', $does))) {
            $then = $same(self::effects((string) preg_replace('/^It (?=deals )/', 'CARDNAME ', ucfirst($does)).'.'));
        }
        if ($then === null) {
            return null;
        }
        // `Draw two cards. You lose 2 life. If …, draw three cards instead`: not of the last sentence alone.
        $types = array_column($then, 'type');

        return array_intersect($types, array_column($old, 'type')) === [] && array_intersect($types, array_column(array_slice($effects, 0, $from), 'type')) !== [] ? null : [$from, $then];
    }

    /**
     * The sentence before with what is different now: `it deals 4 damage`,
     * `those creatures get -2/-2 until end of turn`, `create three of those
     * tokens`, `put two +1/+1 counters on it`.
     *
     * @param string $does
     * @param string $prior
     *
     * @return string[]
     */
    private static function saidInstead(string $does, string $prior): array
    {
        $said = [];
        if (preg_match('/^(?:it|CARDNAME) deals (?<n>.+?) damage(?: to (?:it|that (?:creature|permanent|player|planeswalker|land|artifact)(?: or (?:player|planeswalker))?))?$/', $does, $m) && preg_match('/^(.*\bdeals )(.+?) damage( to .+|)$/', $prior, $was)) {
            $n = preg_match('/^(?:twice|double) that(?: much)?$/', $m['n']) !== 1 ? $m['n'] : (is_int($once = self::amount($was[2])) ? (string) (2 * $once) : ($was[2] === 'X' ? 'twice X' : null));
            if ($n !== null) {
                $said[] = "{$was[1]}{$n} damage{$was[3]}";
            }
        }
        // `CARDNAME deals damage equal to the number of … to any target. If …, CARDNAME deals double that damage instead.`
        if (preg_match('/^(?:it|CARDNAME) deals (?:double|twice) that (?:much )?damage$/', $does)) {
            if (preg_match('/^(.*\bdeals damage equal to )(?!twice )(.+)$/', $prior, $was)) {
                $said[] = "{$was[1]}twice {$was[2]}";
            } elseif (preg_match('/^(.*\bdeals X damage .+, where X is )(?!twice )([^,]+)$/', $prior, $was)) {
                $said[] = "{$was[1]}twice {$was[2]}";
            }
        }
        if (preg_match('/^(?:it|they|CARDNAME|that \w+|those \w+) (?<does>(?:gets?|gains?|has|have|loses?) .+)$/', $does, $m) && preg_match('/^(?:Until end of turn, )?(.+?) (gets?|gains?|has|have) /', $prior, $was)) {
            // `They get`, as `each of them gets`.
            [$one, $many] = [['get' => 'gets', 'gain' => 'gains', 'have' => 'has', 'lose' => 'loses'], ['gets' => 'get', 'gains' => 'gain', 'has' => 'have', 'loses' => 'lose']];
            $until = str_ends_with($prior, ' until end of turn') && ! str_contains($m['does'], ' until ') ? ' until end of turn' : '';
            $said[] = $was[1].' '.preg_replace_callback('/^\w+|(?<= and )(?:gets?|gains?|has|have|loses?)\b/', fn (array $verb) => (str_ends_with($was[2], 's') ? $one : $many)[$verb[0]] ?? $verb[0], $m['does']).$until;
        }
        if (preg_match('/^put (?<n>.+? counters?) on (?:it|them|CARDNAME|that \w+|those \w+)$/', $does, $m) && preg_match('/^(.*\b[Pp]ut )(?:an?|\w+) \S+ counters? on (.+)$/', $prior, $was)) {
            $said[] = "{$was[1]}{$m['n']} on {$was[2]}";
        }
        // `Return target creature card from your graveyard to your hand. If …, return that card to the battlefield instead.`
        if (preg_match('/^(?:you may )?(?:return|put) (?:that (?:[a-z]+ )*card|it) (?:to|onto) (?<where>the battlefield.*)$/', $does, $m) && preg_match('/^(.*\b[Rr]eturn (?:up to one )?target .+ from your graveyard )to your hand$/', $prior, $was)) {
            $said[] = (str_starts_with($does, 'you may ') && stripos($was[1], 'you may ') === false ? 'You may '.lcfirst($was[1]) : $was[1])."to {$m['where']}";
        }
        // `Destroy target creature if …`, `destroy that creature if … instead`
        if (preg_match('/^(?<does>\w+) that \w+(?<if> if .+)?$/', $does, $m) && preg_match('/^\w+ (target .+?) if .+$/', $prior, $was)) {
            $said[] = "{$m['does']} {$was[1]}".($m['if'] ?? '');
        }
        // `that player mills twice that many cards`
        if (preg_match('/ twice that many (?<of>\w+)$/', $does, $m) && preg_match("/^(.+ )(\\w+) ((?i:".preg_quote(rtrim($m['of'], 's'), '/').')s?)$/', $prior, $was) && (is_int($once = self::amount($was[2])) || $was[2] === 'X')) {
            $said[] = $was[1].(is_int($once) ? (string) (2 * $once) : 'twice X')." {$m['of']}";
        }
        if (preg_match('/^create (?<n>\w+) of those tokens$/', $does, $m) && preg_match("/^[Cc]reate a ((?:tapped |attacking |and )*)token that's a copy of (.+)$/", $prior, $was)) {
            $said[] = "create {$m['n']} {$was[1]}tokens that are copies of {$was[2]}";
        }
        if (preg_match('/^create (?<n>.+?) of those tokens(?<more>| and .+|, where X is .+)$/', $does, $m) && preg_match('/^[Cc]reate (?:an?|\w+) (.+? tokens?)\b(?! that\'s| attached)(.*?)(?: and you .+)?$/', $prior, $was)) {
            $said[] = "create {$m['n']} ".(str_ends_with($was[1], 's') ? $was[1] : "{$was[1]}s").$was[2].$m['more'];
        }

        return $said;
    }

    /**
     * What is done to `that creature`, said of the target of the sentence
     * before, in every length that one can have.
     *
     * @param string $does
     * @param string $prior
     *
     * @return string[]
     */
    private static function withItsTarget(string $does, string $prior): array
    {
        if (substr_count($prior, 'target') !== 1 || ! preg_match('/\b(?:(?:up to one )?(?:another |other )?target) .+$/i', $prior, $m)
            || ! preg_match('/^(.*?)\b(?:that (?:creature|permanent|spell|player|land|artifact|enchantment|planeswalker|card|ability|opponent)|the (?:creature|permanent|card)|it)\b(?!\'s)(.*)$/', $does, $it)) {
            return [];
        }
        $words = explode(' ', (string) preg_replace('/ (?:unless|until|deals?|gets?|gains?|to|on|from|into|loses?|discards?|draws?|mills?|sacrifices?|exiles?|reveals?)\b.*$/', '', $m[0]));
        $said = [];
        for ($n = min(12, count($words)); $n >= 2; $n--) {
            $said[] = $it[1].lcfirst(rtrim(implode(' ', array_slice($words, 0, $n)), ',')).$it[2];
        }

        return $said;
    }

    /**
     * A permanent's bonus that is another one under a condition, as two lines:
     * `Equipped creature gets +1/+1. If it's a Warrior, it gets +2/+1 instead.`
     *
     * @param string $line
     *
     * @return string[]
     */
    private static function insteadLines(string $line): array
    {
        if (! preg_match('/^(?<who>CARDNAME|(?:Enchanted|Equipped) (?:creature|permanent)) (?<does>(?:gets|has) [^."]+)\. (?:If (?<if>[^."]+), it (?<then>(?:gets|has) [^."]+) instead|It (?<gets>(?:gets|has) [^."]+) instead as long as (?<while>[^."]+))\.$/', $line, $m, PREG_UNMATCHED_AS_NULL)) {
            return [$line];
        }
        $said = self::otherwiseLines("{$m['who']} ".($m['then'] ?? $m['gets']).' as long as '.($m['if'] ?? $m['while']).'. Otherwise, it '.$m['does'].'.');

        return count($said) === 2 ? $said : [$line];
    }
}
