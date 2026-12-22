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
 * Reads what several targets must have in common, around any sentence that
 * has them: the sentence is read without it, and its first target gets the
 * rules as `agree`.
 *
 * - `graveyard`: cards from a single graveyard;
 * - `controller`, `players`: controlled by the same player, or by different ones;
 * - `share kins`, `differ kins`: a creature type in common or none, with the words of {@see AlikeText::SHARED};
 * - `total mv 3`, `total power X`: no more than that together;
 * - `lesser mv`: the second has no more than the first.
 *
 * With `agreeing` it is about so many targets in a row, rather than about
 * those of one clause. {@see Agreeing} holds players to it.
 *
 * @since 0.8.0
 */
trait AgreeText
{
    /**
     * A sentence with targets that have to go together.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function agreeingTargets(string $sentence): ?array
    {
        if (preg_match('/\b(?:mana value|power)\b|\bshares? |\bcontrolled by |\bsame controller\b/', $sentence) !== 1 || ! str_contains($sentence, 'target ')) {
            return null;
        }
        // `target permanent you control and target permanent an opponent controls that shares a card type with it`
        if (preg_match('/^(?<before>.*\btarget .+? (?:and|onto|to) (?:up to one )?(?:another |other )?target [^.]+?)(?: that shares an? (?<what>'.AlikeText::WHAT.') with it| with equal or lesser (?<worth>mana value|power)| with the same (?<controller>controller))(?<after>(?: .+)?)$/i', $sentence, $m)) {
            $rule = match (true) {
                $m['what'] !== '' => 'share '.AlikeText::SHARED[$m['what']],
                $m['worth'] !== '' => 'lesser '.($m['worth'] === 'power' ? 'power' : 'mv'),
                default => 'controller',
            };
            $found = self::sentenceEffects($m['before'].$m['after']);
            $aimed = array_keys(array_filter($found ?? [], fn (array $effect) => isset($effect['target'])));

            return count($aimed) !== 2 || isset($found[$aimed[0]]['distinctTargets']) && $found[$aimed[0]]['distinctTargets'] !== 2 ? null : self::withRule($found, $aimed[0], $rule, 2);
        }
        if (! preg_match('/^(?<before>.*\btarget [^.]+?)(?: that share (?<none>no |an? )(?<what>'.AlikeText::WHAT.')s?| controlled by (?<who>different players|the same player|the same opponent)| with total (?<worth>mana value|power) (?<most>\w+) or less)(?<after>(?: .+)?)$/i', $sentence, $m)) {
            return null;
        }
        $most = $m['most'] === '' ? null : self::amount($m['most']);
        $rule = match (true) {
            $m['what'] !== '' => ($m['none'] === 'no ' ? 'differ ' : 'share ').AlikeText::SHARED[$m['what']],
            $m['who'] !== '' => $m['who'] === 'different players' ? 'players' : 'controller',
            default => 'total '.($m['worth'] === 'power' ? 'power' : 'mv')." {$most}",
        };
        // No more of them than the total allows, rather than three.
        $before = $m['most'] === '' ? $m['before'] : (string) preg_replace_callback('/\b(a)ny number of (?=(?:other )?target )/i', fn (array $any) => ($any[1] === 'A' ? 'U' : 'u').'p to eight ', $m['before']);
        $found = $m['most'] !== '' && $most === null ? null : self::sentenceEffects($before.($m['who'] === 'the same opponent' ? ' an opponent controls' : '').$m['after']);
        $first = array_key_first(array_filter($found ?? [], fn (array $effect) => isset($effect['target'])));

        return $first === null || ! isset($found[$first]['distinctTargets']) ? null : self::withRule($found, $first, $rule);
    }

    /** Effects with a rule for the target at one of them, and those after it. */
    private static function withRule(array $effects, int $at, string $rule, ?int $many = null): array
    {
        $effects[$at]['agree'] = [...$effects[$at]['agree'] ?? [], $rule];

        return $many === null ? $effects : array_replace($effects, [$at => $effects[$at] + ['agreeing' => $many]]);
    }
}
