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
 * - `lesser mv`: the second has no more than the first;
 * - `worn`: all but the first are attached to it;
 * - `theirs`: all but the first are controlled by the first, who is a player, or by its controller.
 *
 * With `agreeing` it is about so many targets in a row, rather than about
 * those of one clause, and with `behind` the first of them is so many
 * targets back. {@see Agreeing} holds players to it.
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
        if (preg_match('/\btarget (?:player|opponent) (?:who|dealt)\b/i', $sentence) === 1) {
            return self::targetPlayerWho($sentence);
        }
        // `You may exile two target sorcery cards from a single graveyard.`: both or neither, as it resolves.
        if (preg_match('/^You may (?<does>exile )(?<which>two target .+ cards from a single graveyard)$/i', $sentence, $m)) {
            $aims = self::effects(ucfirst($m['does'].$m['which']).'.');

            return $aims === null || count($aims) !== 2 ? null : [
                ...array_map(fn (array $aim) => ['type' => 'chosen'] + $aim, $aims),
                ['type' => 'optional_cost', 'text' => 'You may exile those cards', 'mana' => '', 'items' => [], 'then' => [['type' => 'each_done', 'did' => 'those cards', 'effects' => [['type' => 'exile', 'sameTarget' => true]]]]],
            ];
        }
        if (preg_match('/\b(?:mana values?|power)\b|\bshares? |\bcontrolled by |\bsame controller\b|\bdifferent names\b/', $sentence) !== 1 || ! str_contains($sentence, 'target ')) {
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
        if (! preg_match('/^(?<before>.*\btarget [^.]+?)(?: that share (?<none>no |an? )(?<what>'.AlikeText::WHAT.')s?| controlled by (?<who>different players|the same player|the same opponent)| with different (?<apart>name|mana value)s| with total (?<worth>mana value|power) (?<most>\w+) or less)(?<after>(?: .+)?)$/i', $sentence, $m)) {
            return null;
        }
        $most = $m['most'] === '' ? null : self::amount($m['most']);
        $rule = match (true) {
            $m['what'] !== '' => ($m['none'] === 'no ' ? 'differ ' : 'share ').AlikeText::SHARED[$m['what']],
            $m['who'] !== '' => $m['who'] === 'different players' ? 'players' : 'controller',
            $m['apart'] !== '' => 'various '.($m['apart'] === 'name' ? 'name' : 'mv'),
            default => 'total '.($m['worth'] === 'power' ? 'power' : 'mv')." {$most}",
        };
        // No more of them than the total allows, rather than three.
        $before = $m['most'] === '' ? $m['before'] : (string) preg_replace_callback('/\b(a)ny number of (?=(?:other )?target )/i', fn (array $any) => ($any[1] === 'A' ? 'U' : 'u').'p to eight ', $m['before']);
        $found = $m['most'] !== '' && $most === null ? null : self::sentenceEffects($before.($m['who'] === 'the same opponent' ? ' an opponent controls' : '').$m['after']);
        $first = array_key_first(array_filter($found ?? [], fn (array $effect) => isset($effect['target'])));

        return $first === null || ! isset($found[$first]['distinctTargets']) ? null : self::withRule($found, $first, $rule);
    }

    /**
     * `… target player or planeswalker. CARDNAME deals 1 damage to target
     * creature that player controls.`: a target that goes with the one before it.
     *
     * @param string  $sentence
     * @param array[] $before   What came before.
     *
     * @return array[]|null
     */
    private static function targetOfTheirs(string $sentence, array $before): ?array
    {
        $who = array_column($before, 'target');
        // `… target creature. Exile up to one target Equipment attached to that creature.`
        if ($who !== [] && self::isObjectTarget(end($who)) && preg_match('/^(\w+ (?:up to one )?target )(Equipment|Aura) attached to that (?:creature|permanent)$/', $sentence, $m)) {
            $found = self::sentenceEffects("{$m[1]}permanent");
            $kind = ['permanent' => "sub:{$m[2]}", '?permanent' => "?sub:{$m[2]}"][$found[0]['target'] ?? ''] ?? null;

            return count($found ?? []) !== 1 || $kind === null ? null : [['target' => $kind] + $found[0] + ['agree' => ['worn'], 'agreeing' => 2, 'behind' => 1]];
        }
        if ($who === [] || ! preg_match('/^\??(?:player|opponent)(?:_or_(?:planeswalker|battle))?$/', end($who))
            || ! preg_match('/^(?<does>.*\btargets? [^.,"]+?) that player controls\b(?<after>.*)$/', $sentence, $m) || substr_count($sentence, 'target') !== 1 || str_contains($m['after'], 'that player')) {
            return null;
        }
        $found = self::sentenceEffects(preg_replace('/^it /i', 'CARDNAME ', $m['does'].$m['after']));
        $aimed = array_keys(array_filter($found ?? [], fn (array $effect) => isset($effect['target'])));

        return $aimed === [] || isset($found[$aimed[0]]['agree']) ? null
            : array_replace($found, [$aimed[0] => $found[$aimed[0]] + ['agree' => ['theirs'], 'agreeing' => count($aimed) + 1, 'behind' => 1]]);
    }

    /** Effects with a rule for the target at one of them, and those after it. */
    private static function withRule(array $effects, int $at, string $rule, ?int $many = null): array
    {
        $effects[$at]['agree'] = [...$effects[$at]['agree'] ?? [], $rule];

        return $many === null ? $effects : array_replace($effects, [$at => $effects[$at] + ['agreeing' => $many]]);
    }

    /**
     * `Target player who lost life this turn loses 1 life.`: the sentence
     * without that, aimed at `player{CONDITION}`, a condition in which `you` is
     * the player who is targeted.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function targetPlayerWho(string $sentence): ?array
    {
        if (! preg_match('/^(?<before>.*?\btarget (?<who>player|opponent)) (?:who )?(?<rest>[^"]+)$/is', $sentence, $m)) {
            return null;
        }
        $words = explode(' ', $m['rest']);
        for ($n = count($words) - 1; $n > 1; $n--) {
            $so = rtrim((string) preg_replace(
                ['/^(is|was)n\'t (?=enchanted player$)/', '/^(?:was )?dealt (combat )?damage by CARDNAME( this turn)$/', '/^(?:has|had)(?= )/', '/^controls(?= )/', '/ than you do(?: as you activate this ability)?$/', '/^(?=\w+ )(?!CARDNAME |you )/'],
                ['you aren\'t ', 'CARDNAME dealt $1damage to you$2', 'have', 'control', ' than an opponent', 'you '],
                implode(' ', array_slice($words, 0, $n))
            ), ',');
            if (($if = self::condition($so)) === null) {
                continue;
            }
            $found = self::sentenceEffects("{$m['before']} ".implode(' ', array_slice($words, $n)));
            $at = array_key_first(array_filter($found ?? [], fn (array $effect) => ltrim($effect['target'] ?? '', '?') === strtolower($m['who'])));

            return $at === null ? null : array_replace($found, [$at => ['target' => $found[$at]['target']."{{$if}}"] + $found[$at]]);
        }

        return null;
    }
}
