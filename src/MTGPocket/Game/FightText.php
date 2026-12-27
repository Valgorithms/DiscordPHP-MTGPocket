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
 * Reads what one creature does to another with its power: `Target creature
 * you control fights up to one target creature you don't control`, `That
 * creature deals damage equal to its power to CARDNAME`, `They each deal
 * damage equal to their power to target creature`.
 *
 * It is the effect `fight` or `damage`, with who does it as `with`: `previous`
 * for the target before it, `chosen` for all of them, `that` for what the
 * trigger is about and `host` for the enchanted or equipped creature. What
 * `damage` deals then is `amount` times its power.
 *
 * @since 0.8.0
 */
trait FightText
{
    private const string FIGHTS = '(?:fights?|(?:each )?deals? (?:(?<twice>twice )?damage equal to (?<double>twice )?(?:its|their)|power) (?:power )?(?:damage )?to)';

    /**
     * A sentence about who fights or strikes whom.
     *
     * @param string  $sentence
     * @param array[] $before   What came before, for `it` and `they`.
     *
     * @return array[]|null
     */
    private static function fights(string $sentence, array $before = []): ?array
    {
        // `Remove target attacking creature from combat and untap it`, `remove it from combat`
        if (preg_match('/^remove (?<who>\S[^,.]*?) from combat$/i', $sentence, $m)) {
            // The creature an event is about; see TriggerText.
            $found = $m['who'] === 'THATONE' ? [['type' => 'tap', 'entering' => true]] : self::sentenceEffects("Tap {$m['who']}");

            return $found === null || count($found) !== 1 || $found[0]['type'] !== 'tap' ? null : [['type' => 'leave_combat'] + $found[0]];
        }
        // `Whenever a creature an opponent controls enters, CARDNAME fights that creature.`: the one the event is about.
        if (preg_match('/^CARDNAME fights THATONE$/', $sentence)) {
            return [['type' => 'fight', 'mutual' => true, 'selfFight' => true, 'entering' => true]];
        }
        // `If two creatures were put onto the battlefield this way, the creatures put onto the battlefield this way fight each other.`; see WordingText.
        if (preg_match('/^the creatures put onto the battlefield this way fight each other$/i', $sentence)) {
            return [['type' => 'fight', 'mutual' => true, 'pair' => '{creature}']];
        }
        if (($blocks = self::madeToBlock($sentence, $before)) !== null) {
            return $blocks;
        }
        // `It deals damage to you equal to its power.`
        $sentence = (string) preg_replace('/^(.+? deals?) damage to ([^,]+?) equal to ((?:twice )?(?:its|their) power)$/', '$1 damage equal to $3 to $2', $sentence);
        // `Target planeswalker you control deals damage equal to its loyalty to …`
        $sentence = (string) preg_replace('/^(target \S+(?: you control)? deals damage equal to its )loyalty(?= to )/i', '$1power', $sentence, -1, $loyal);
        if (! preg_match('/^(?:Then )?(?<who>\S[^,]*?) (?<does>'.self::FIGHTS.') (?<whom>.+)$/i', $sentence, $m)) {
            return null;
        }
        $aims = array_values(array_filter($before, fn (array $effect) => isset($effect['target'])));
        $chosen = [];
        $who = lcfirst($m['who']);
        // Alpha Brawl: all of theirs but the one that was targeted, back at that one.
        if (preg_match("/^each other (?:creature you don't control|Zz\w(?: you don't control)?)$/", $who) && preg_match('/^that (?:creature|Zz\w)$/', $m['whom']) && count($aims) === 1 && str_starts_with(strtolower($m['does']), 'deals')) {
            return [['type' => 'damage', 'amount' => 1, 'dealers' => '{creature&opp}', 'byPower' => true, 'sameTarget' => true, 'spares' => true]];
        }
        switch (true) {
            case $who === 'tHATONE':
                $with = 'that';
                break;
                // The one its controller chose just now; see ChosenText.
            case $who === 'the chosen creature':
                $with = 'picked';
                break;
            case in_array($who, ['enchanted creature', 'equipped creature'], true):
                $with = 'host';
                break;
            case in_array($who, ['it', 'that creature'], true):
                // `Tap enchanted creature. It deals damage to you equal to its power.`
                $with = $aims === [] && ($before[array_key_last($before) ?? -1]['enchanted'] ?? false) ? 'host' : (count($aims) === 1 && ! in_array(ltrim($aims[0]['target'], '?'), ['any', 'any_other', 'player', 'opponent'], true) ? 'previous' : null);
                break;
            case in_array($who, ['they', 'those creatures', 'each of them', 'each of those creatures'], true):
                $with = count($aims) > 1 && array_filter($aims, fn (array $effect) => ! self::isObjectTarget($effect['target']) || str_contains($effect['target'], 'card')) === [] ? 'chosen' : null;
                break;
            default:
                $chosen = self::fighters($m['who']);
                $with = $chosen === null ? null : (count($chosen) > 1 ? 'chosen' : 'previous');
        }
        if ($with === null) {
            return null;
        }
        $fight = str_starts_with(strtolower($m['does']), 'fight');
        $found = self::struck($m['whom'], $fight, $chosen !== [] || $with === 'chosen', $chosen === [] ? [] : $aims);
        if ($found === null || $with === 'chosen' && ($fight || count($found) > 1)
            // `deals damage equal to its power to its controller`: of the one target before it.
            || ($found[0]['toController'] ?? false) && $with !== 'previous' && $with !== 'host') {
            return null;
        }
        if (($found[0]['toController'] ?? false) && $with === 'previous') {
            $found[0]['sameTarget'] = true;
        }
        // `any other target`: another than the enchanted creature.
        if ($with === 'host') {
            $found = array_map(fn (array $one) => ($one['target'] ?? null) === 'any_other' ? ['target' => 'oneof{creature|planeswalker|battle&not:host // player}'] + $one : $one, $found);
        }
        $much = ($m['twice'] ?? '').($m['double'] ?? '') === '' ? 1 : 2;
        $does = ($fight ? ['type' => 'fight', 'mutual' => true] : ['type' => 'damage', 'amount' => $much]) + ['with' => $with] + ($with === 'that' ? ['entering' => true] : []);
        $found = array_map(fn (array $one) => $one + $does + ($loyal > 0 ? ['stat' => 'loyalty'] : []), $found);

        return $chosen === [] || ! preg_match('/\b(?:an)?other target\b/', $m['whom']) ? [...$chosen, ...$found] : self::allDifferent([...$chosen, ...$found]);
    }

    /**
     * `Target creature blocks CARDNAME this turn if able`, or `it`: a target before, or what a trigger is about.
     *
     * @param string  $sentence
     * @param array[] $before
     *
     * @return array[]|null
     */
    private static function madeToBlock(string $sentence, array $before): ?array
    {
        if (! preg_match('/^(?<may>you may have )?(?<who>\S[^,]*?) blocks? (?<whom>CARDNAME|it|that creature|THATONE|target creature|(?:enchanted|equipped) creature) this (?:turn|combat) if able$/i', $sentence, $m)) {
            return null;
        }
        $aims = array_values(array_filter($before, fn (array $effect) => isset($effect['target'])));
        // `Untap up to one target creature. That creature blocks CARDNAME this turn if able.`
        if (preg_match('/^(?:it|that creature)$/i', $m['who']) && $m['whom'] === 'CARDNAME' && count($aims) === 1 && $m['may'] === '') {
            return [['type' => 'must_block_source', 'sameTarget' => true]];
        }
        // `Target creature blocks target creature this turn if able.`: the first one blocks the second.
        if ($m['whom'] === 'target creature') {
            return $aims !== [] || $m['who'] !== 'Target creature' && $m['who'] !== 'target creature' ? null
                : self::allDifferent([['type' => 'chosen', 'target' => 'creature'], ['type' => 'must_block_source', 'with' => 'previous', 'blocked' => true, 'target' => 'creature']]);
        }
        $with = match (true) {
            $m['whom'] === 'CARDNAME', $aims === [] && $m['whom'] === 'it' => [],
            $m['whom'] === 'THATONE' => ['with' => 'that', 'entering' => true],
            str_ends_with($m['whom'], 'ed creature') => ['with' => 'host'],
            count($aims) === 1 => ['with' => 'previous'],
            default => null,
        };
        $chosen = self::fighters($aims === [] ? $m['who'] : (string) preg_replace('/\b(?:an)?other (?=target )/', '', $m['who']));
        if ($with === null || $chosen === null || count($chosen) > 1) {
            return null;
        }
        $effect = ['type' => 'must_block_source'] + $with + $chosen[0];
        if ($m['may'] !== '' && $effect['target'][0] !== '?') {
            $effect['target'] = "?{$effect['target']}";
        }

        return preg_match('/\b(?:an)?other target\b/i', $m['who']) ? self::allDifferent([$effect]) : [$effect];
    }

    /**
     * The targets that do it: `another target Wolf you control`, `up to two
     * target creatures you control`, or one and another.
     *
     * @return array[]|null As effects `chosen`.
     */
    private static function fighters(string $words): ?array
    {
        if (! preg_match('/\btarget (?!player|opponent)/i', $words)) {
            return null;
        }
        $parts = preg_split('/ and (?=(?:up to one |another |one )?(?:other )?target )/', $words);
        $chosen = [];
        foreach ($parts as $at => $part) {
            $found = self::plainSentence('Destroy '.($at === 0 ? lcfirst($part) : preg_replace('/\b(?:other|another) (?=target )/', '', $part)));
            if ($found === null || array_unique(array_column($found, 'type')) !== ['destroy'] || count(array_column($found, 'target')) !== count($found)) {
                return null;
            }
            array_push($chosen, ...array_map(fn (array $effect) => ['type' => 'chosen'] + $effect, $found));
        }

        return count($parts) > 1 ? self::allDifferent($chosen) : $chosen;
    }

    /**
     * Whom it is done to.
     *
     * @param string  $words
     * @param bool    $fight
     * @param bool    $others Whether `another` is one that is not the one doing it.
     * @param array[] $aims   What was a target before.
     *
     * @return array[]|null What each effect says of it.
     */
    private static function struck(string $words, bool $fight, bool $others, array $aims): ?array
    {
        if ($words === 'CARDNAME') {
            return $fight ? null : [['toSource' => true]];
        }
        // `Choose target creature an opponent controls. … Target creature you control fights that creature.`: either way round.
        if ($words === 'that creature' && $aims !== []) {
            return $fight && count($aims) === 1 ? [['with' => 'first', 'sameTarget' => true]] : null;
        }
        if (! $fight && $words === 'its controller') {
            return [['toController' => true]];
        }
        $words = (string) preg_replace(['/^((?:up to one )?(?:an)?other target [^,]+?) that player controls$/', '/ that player controls$/'], '$1 an opponent controls', $words);
        $words = $others ? (string) preg_replace('/\b(?:an)?other (target\b)/', '$1', $words) : $words;
        $found = $fight ? self::plainSentence("Destroy {$words}") : self::sentenceEffects('CARDNAME deals '.self::STAND_IN." damage to {$words}");
        $wanted = fn (array $one) => $fight ? $one['type'] === 'destroy' && isset($one['target']) : $one['type'] === 'damage' && ($one['amount'] ?? null) === self::STAND_IN;
        if ($found === null || $found === [] || array_filter($found, $wanted) !== $found || $fight && count($found) > 1) {
            return null;
        }

        return array_map(fn (array $one) => array_diff_key($one, ['type' => true, 'amount' => true]), $found);
    }

    /**
     * `CARDNAME deals 2 damage to enchanted artifact's controller`,
     * `enchanted creature deals 1 damage to its owner`: one player, whoever
     * that is once it happens, and who deals it.
     *
     * @param string $sentence
     *
     * @return array|null
     */
    private static function dealtToTheWearer(string $sentence): ?array
    {
        $worn = '(?:enchanted|equipped) (?:creature|permanent|artifact|land|enchantment|planeswalker)';
        if (! preg_match("/^(?:CARDNAME deals (?<own>\\w+) damage to (?:{$worn}'s controller|the controller of {$worn})|{$worn} deals (?<its>\\w+) damage to its (?<who>controller|owner))$/i", $sentence, $m)
            || ($n = self::amount(($m['its'] ?? '') === '' ? $m['own'] : $m['its'])) === null) {
            return null;
        }

        return ['type' => 'damage', 'amount' => $n, 'each' => ($m['who'] ?? '') === 'owner' ? 'wearer_owner' : 'wearer'] + (($m['its'] ?? '') === '' ? [] : ['dealtBy' => 'worn']);
    }
}
