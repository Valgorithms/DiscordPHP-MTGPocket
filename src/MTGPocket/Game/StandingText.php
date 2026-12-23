<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTGPocket project.
 *
 * Copyright (c) 2026-present Valithor Obsidion <valithor@valgorithms.com>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTGPocket\Game;

/**
 * Reads the standing rules of a turn, each as a made-up keyword that
 * {@see Standing} asks for:
 *
 * - `enter tapped {selector}`: `Nonbasic lands your opponents control enter tapped.`;
 * - `untaps along {selector}`: `Untap all artifacts you control during each other player's untap step.`;
 * - `hand size you is 10`, `hand size opp less 2`: `Each opponent's maximum hand size is reduced by two.`
 *
 * @since 0.8.0
 */
trait StandingText
{
    /** How those keywords begin, for CommandText::RULES. */
    private const string STANDS = 'enter tapped \{|untaps along \{|hand size ';

    /**
     * A line that is such a rule.
     *
     * @param string $line
     *
     * @return string|null
     */
    private static function standingRule(string $line): ?string
    {
        $line = (string) preg_replace('/\.$/', '', $line);
        if (str_contains($line, '. ')) {
            return null;
        }
        if (preg_match('/^(?:each |all )?(?<which>.+?) enters?(?: the battlefield)? tapped$/i', $line, $m) && ! str_starts_with($line, 'CARDNAME')) {
            $which = self::whichPermanents(lcfirst($m['which'])) ?? self::whichPermanents($m['which']);

            return $which === null ? null : "enter tapped {{$which}}";
        }
        if (preg_match('/^untap (?:(?<self>CARDNAME)|(?:all|each) (?<which>.+)) during each (?:other player|opponent)\'s untap step$/i', $line, $m)) {
            $which = $m['self'] !== '' ? 'not:other' : self::whichPermanents($m['which']);

            return $which === null ? null : "untaps along {{$which}}";
        }
        if (! preg_match('/^(?<whose>your|each player\'s|each opponent\'s|your opponents\') maximum hand sizes? (?:is|are) (?<how>increased by |reduced by |equal to |)(?<n>.+)$/i', $line, $m)) {
            return null;
        }
        $n = self::amount($m['n']);
        $n = is_int($n) ? (string) $n : ($m['how'] === 'equal to ' ? self::quantity($m['n']) : null);
        $whose = match (strtolower($m['whose'])) {
            'your' => 'you',
            "each player's" => 'any',
            default => 'opp',
        };

        return $n === null ? null : "hand size {$whose} ".(['increased by ' => 'more', 'reduced by ' => 'less'][$m['how']] ?? 'is')." {$n}";
    }
}
