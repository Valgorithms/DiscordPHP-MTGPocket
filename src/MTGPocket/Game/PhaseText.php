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
 * Reads what phases out, wherever a card can put a counter on something: like
 * {@see UntapText}, the phrase is swapped for a made-up counter, which then
 * stands for the effect `phase_out`.
 *
 * @since 0.8.0
 */
trait PhaseText
{
    /** Where a sentence says so, and for how long. */
    private const string PHASES = '/ phases? out(?!\w)(?:(?<leaves> until CARDNAME leaves the battlefield)'
        .'|(?<controlled>\. (?:It|They) can\'t phase in for as long as you control CARDNAME)'
        .'|(?<tapped>\. (?:It|They) can\'t phase in for as long as CARDNAME remains tapped)'
        .'|(?<turn>\. Until the end of your next turn, (?:it|they) can\'t phase in))?/';

    /** The counters that stand for it, with what each says of when it phases in. */
    private const array LIMBO = ['limbo' => null, 'limboleaves' => 'leaves', 'limbocontrolled' => 'controlled', 'limbotapped' => 'tapped', 'limboturn' => 'next turn'];

    /** A line with those phrases swapped. */
    private static function withoutPhasing(string $line): string
    {
        $from = 0;
        while (preg_match(self::PHASES, $line, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $from)) {
            [$words, $at] = $m[0];
            $from = $at + strlen($words);
            $before = substr($line, 0, $at);
            // `up to two target artifacts, creatures, and/or enchantments`: all of it.
            if (substr_count($before, '"') % 2 === 1 || ! preg_match('/^(?<lead>(?:.*?(?:[.:,—•](?: then)?) )?)(?<who>(?:any number of|up to \w+|two|three) (?:other )?target \w+(?:, \w+)+, and\/or \w+)$/su', $before, $said) && ! preg_match('/^(?<lead>(?:.*(?:[.:,—•](?: then)? | and (?=(?:it|they|that|those) ?[a-z]*$)|\bmay have (?=[^,.]+$)))?)(?<who>[^.:,—•]+)$/su', $before, $said)) {
                continue;
            }
            $kind = 'limbo';
            foreach (['leaves', 'controlled', 'tapped', 'turn'] as $how) {
                $kind = ($m[$how][0] ?? null) !== null ? "limbo{$how}" : $kind;
            }
            $who = self::whoPhases($said['who']);
            $put = (preg_match('/(?:^|[.:—•] )$/u', $said['lead']) ? 'Put' : 'put')." a {$kind} counter on {$who}";
            self::$held[$put] = $said['who'].$words;
            // `you may have it phase out`
            $lead = (string) preg_replace('/\bmay have $/', 'may ', $said['lead']);
            $line = $lead.$put.substr($line, $from);
            $from = strlen($lead.$put);
        }

        return $line;
    }

    /** Who phases out, as what a counter is put on. */
    private static function whoPhases(string $who): string
    {
        return match (true) {
            preg_match('/^(?:any number of|up to (?:two|three|four|five|X|that many)|two|three) /i', $who) === 1 => 'each of '.lcfirst($who),
            // `CARDNAME and that creature`
            preg_match('/^(?:it|CARDNAME) and /i', $who) === 1 => preg_match('/^CARDNAME/', $who) ? $who : lcfirst($who),
            preg_match('/^another /i', $who) === 1 => lcfirst($who),
            default => self::heldOne($who),
        };
    }

    /** The effect that a made-up counter stands for, or null for any other effect. */
    private static function phasing(array $read): ?array
    {
        if (($read['type'] ?? null) !== 'counters' || ! array_key_exists($kind = $read['kind'] ?? '', self::LIMBO)) {
            return null;
        }

        return ['type' => 'phase_out'] + (self::LIMBO[$kind] === null ? [] : ['until' => self::LIMBO[$kind]]) + array_diff_key($read, ['amount' => true, 'kind' => true]);
    }
}
