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
 * Reads what doesn't untap during its controller's next untap step, wherever a
 * card can put a counter on something: the phrase is swapped for a made-up
 * counter, which then stands for the effect `freeze` on one object and `hold`
 * on a group: those are the ones that are there as that step begins, as
 * nothing about them changes now (rule 611.2c). What never untaps has a
 * keyword; see CombatText.
 *
 * @since 0.8.0
 */
trait UntapText
{
    /** Where a sentence says so. */
    private const string HELD = '/ (?:doesn\'t|don\'t) untap during (?:(?<player>target (?:player|opponent))\'s|its controller\'s|their controllers?\'s?|their|your|that player\'s|the player\'s) next untap steps?\b/';

    /** The counter that stands for it. */
    private const string HOAR = 'hoar';

    /** The counter that stands for its controller sacrificing it; see {@see OwnChoiceText}. */
    private const string FORFEIT = 'forfeit';

    /** What the names of made-up counters start with. */
    private const string MADE_UP = '(?:hoar|forfeit|limbo)';

    /** @var array<string, string> What the card says, by what it was swapped for. */
    private static array $held = [];

    /** A line with those phrases swapped. */
    private static function withoutUntapping(string $line): string
    {
        $from = 0;
        while (preg_match(self::HELD, $line, $m, PREG_OFFSET_CAPTURE, $from)) {
            [$words, $at] = $m[0];
            $from = $at + strlen($words);
            $before = substr($line, 0, $at);
            if (substr_count($before, '"') % 2 === 1 || ! preg_match('/^(?<lead>(?:.*(?:[.:,—•] | and (?=(?:it|they|that|those) ?[a-z]*$)))?)(?<who>[^.:,—•]+)$/su', $before, $said)) {
                continue;
            }
            $who = self::heldOne($said['who'].(($m['player'][0] ?? '') === '' ? '' : " {$m['player'][0]} controls"));
            $put = (preg_match('/(?:^|[.:—•] )$/u', $said['lead']) ? 'Put' : 'put').' a '.self::HOAR." counter on {$who}";
            self::$held[$put] = $said['who'].$words;
            $line = $said['lead'].$put.substr($line, $from);
            $from = strlen($said['lead'].$put);
        }

        return $line;
    }

    /** Who doesn't untap, as what a counter is put on. */
    private static function heldOne(string $who): string
    {
        if (preg_match('/^(?:they|those \w+)$/i', $who)) {
            return 'each of them';
        }
        if (preg_match('/^(?:it|that|CARDNAME|target|up to|enchanted|equipped)\b/i', $who)) {
            return preg_match('/^CARDNAME/', $who) ? $who : lcfirst($who);
        }
        [$group, $whose] = [...preg_split('/(?= (?:you|target \w+|that player|they|your opponents) controls?\b)/', $who, 2), ''];

        return 'each '.preg_replace(['/^(?:all|each) /', '/\b(creature|land|artifact|permanent|planeswalker|enchantment)s\b/'], ['', '$1'], lcfirst($group)).$whose;
    }

    /**
     * `Choose up to one target artifact and up to one target land. Untap the
     * chosen permanents you control. Tap the chosen permanents you don't
     * control.`: one or the other is done to each target.
     *
     * @param string   $sentence
     * @param string[] $after    The sentences that follow.
     *
     * @return array[]|null
     */
    private static function untapsMine(string $sentence, array $after): ?array
    {
        if (! preg_match('/^Choose (.*\btarget .+)$/', rtrim($sentence, '.'), $m) || rtrim($after[0] ?? '', '.') !== 'Untap the chosen permanents you control' || rtrim($after[1] ?? '', '.') !== "Tap the chosen permanents you don't control"
            || ($untap = self::sentenceEffects("Untap {$m[1]}")) === null || array_filter($untap, fn (array $effect) => $effect['type'] !== 'untap' || ! isset($effect['target'])) !== []) {
            return null;
        }
        $effects = [];
        foreach ($untap as $effect) {
            $effects[] = ['type' => 'chosen'] + $effect;
            $effects[] = ['type' => 'untap', 'sameTarget' => true, 'ifCondition' => 'prior {permanent&you}'];
            $effects[] = ['type' => 'tap', 'sameTarget' => true, 'ifCondition' => 'prior {permanent&not:you}'];
        }
        $rest = implode('. ', array_slice($after, 2));

        return $rest === '' ? $effects : (($then = self::effects($rest)) === null ? null : [...$effects, ...$then]);
    }

    /** What was read, with what the made-up counters stand for. */
    private static function withUntapping(array $read): array
    {
        if (($read['type'] ?? null) === 'counters' && ($read['kind'] ?? null) === self::HOAR) {
            $read = ['type' => isset($read['all']) ? 'hold' : 'freeze'] + array_diff_key($read, ['amount' => true, 'kind' => true]);
        }
        if (($read['type'] ?? null) === 'counters' && ($read['kind'] ?? null) === self::FORFEIT) {
            $read = ['type' => 'sacrifice'] + array_diff_key($read, ['amount' => true, 'kind' => true]);
        }
        $read = self::phasing($read) ?? $read;
        foreach ($read as $key => $value) {
            $read[$key] = match (true) {
                is_array($value) => self::withUntapping($value),
                is_string($value) && preg_match('/\b'.self::MADE_UP.'\w* counter/', $value) === 1 => strtr($value, self::$held),
                default => $value,
            };
        }

        return $read;
    }
}
