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
 * Reads who gains control of what, and for how long, the same way for every wording that says it.
 *
 * `Target opponent gains control of CARDNAME`, `Gain control of target creature
 * for as long as you control CARDNAME` and `Exchange control of …` each become
 * the effect `control` or `exchange`; see {@see Control} for what they do.
 *
 * @since 0.8.0
 */
trait ControlText
{
    /** How long it lasts, as {@see Control::controlLasts()} knows it; unsaid is for good. */
    private const array CONTROL_LASTS = [
        '' => 'always',
        ' until end of turn' => null,
        ' until the end of your next turn' => 'next turn',
        ' for as long as you control CARDNAME' => 'controls',
        ' for as long as CARDNAME remains on the battlefield' => 'stays',
        ' for as long as CARDNAME remains tapped' => 'tapped',
    ];

    /**
     * Sentences that change who controls something.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function controlChanges(string $sentence): ?array
    {
        // `Exchange control of target land you control and target land an opponent controls.`, `… of CARDNAME and target …`, `… of two target creatures.`
        if (preg_match('/^exchange control of (.+)$/i', $sentence, $m)) {
            if (preg_match('/^two (other )?target (.+?)s$/', $m[1], $two)) {
                $one = self::controlled(($two[1] === '' ? '' : 'another ')."target {$two[2]}");

                return ! isset($one['target']) ? null : [['type' => 'chosen', 'distinctTargets' => 2] + $one, ['type' => 'exchange', 'with' => 'previous'] + $one];
            }
            if (! preg_match('/^(CARDNAME|target .+?) and ((?:another )?target .+)$/', $m[1], $both) || ! isset(($second = self::controlled($both[2]))['target'])) {
                return null;
            }
            if ($both[1] === 'CARDNAME') {
                return [['type' => 'exchange', 'with' => 'self'] + $second];
            }

            return ! isset(($first = self::controlled($both[1]))['target']) ? null : [['type' => 'chosen'] + $first, ['type' => 'exchange', 'with' => 'previous'] + $second];
        }
        // `Untap target creature and gain control of it until end of turn.`
        if (preg_match('/^untap (target .+?) and gain control of (?:it|that creature|that permanent) until end of turn$/i', $sentence, $m)) {
            $control = self::controlChanges("Gain control of {$m[1]} until end of turn");

            return $control === null ? null : [['type' => 'untap', 'target' => $control[0]['target']], ['sameTarget' => true] + array_diff_key($control[0], ['target' => 0])];
        }
        // `Each player gains control of all creatures they own.`
        if (preg_match('/^each player gains control of (all .+) they own$/i', $sentence, $m) && isset(($what = self::controlled($m[1]))['all'])) {
            return [['type' => 'control', 'until' => 'always', 'to' => 'owner'] + $what];
        }
        if (! preg_match('/^(?:(?:you )?gain|(an opponent|target opponent|target player) gains) control of (.+?)( until end of turn| until the end of your next turn| for as long as .+)?$/i', $sentence, $m)
            || ! array_key_exists($m[3] ?? '', self::CONTROL_LASTS) || ($what = self::controlled($m[2])) === null) {
            return null;
        }
        $until = self::CONTROL_LASTS[$m[3] ?? ''];
        $control = ['type' => 'control'] + ($until === null ? [] : ['until' => $until]);
        $who = strtolower($m[1]);
        if ($who === '') {
            return [$control + $what];
        }
        // `Target opponent gains control of it`: what "it" is depends on the trigger, which reads it as CARDNAME.
        if (isset($m[3]) || isset($what['sameTarget'])) {
            return null;
        }
        if ($who === 'an opponent') {
            return [$control + $what + ['to' => 'opponent']];
        }
        $player = $who === 'target player' ? 'player' : 'opponent';

        // Two targets: the player, then what they gain control of.
        return isset($what['target']) ? [['type' => 'chosen', 'target' => $player], $control + $what + ['to' => 'previous']]
            : [$control + ['target' => $player] + $what + ['to' => 'target']];
    }

    /**
     * What changes hands.
     *
     * @param string $words
     *
     * @return array|null `target`, `self`, `sameTarget` or `all`.
     */
    private static function controlled(string $words): ?array
    {
        if ($words === 'CARDNAME') {
            return ['self' => true];
        }
        if (in_array($words, ['it', 'that creature', 'that permanent', 'that artifact'], true)) {
            return ['sameTarget' => true];
        }
        // Any one target or group that something can be done to; see typedEffect() for types.
        $done = preg_match('/^(?:another )?target |^all /', $words) ? self::plainSentence("Destroy {$words}") : null;
        $what = count($done ?? []) === 1 && $done[0]['type'] === 'destroy' ? array_diff_key($done[0], ['type' => true]) : [];

        return in_array(array_keys($what), [['target'], ['all']], true) ? $what : null;
    }
}
