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
 * Reads what is attached to what: `Attach target Equipment you control to
 * target creature you control`, `You may attach an Equipment you control to
 * it`, `Attach CARDNAME to that creature`, `Unattach all Equipment from
 * target creature`.
 *
 * When the card itself is what is attached, that is the effect `attach` on
 * what it goes to, and `with` says so when something else is: `previous` for
 * the target before it, `that` for what the trigger is about. The effect
 * `attach_to` is one on what is attached, with where it goes as `onto`:
 * `self`, or `that` for what the sentence is about. {@see Attaching} does both.
 *
 * @since 0.8.0
 */
trait AttachText
{
    /** What can be attached. */
    private const string GEAR = '(?:Equipment|Aura)';

    /**
     * A sentence that attaches or unattaches something.
     *
     * @param string $sentence
     *
     * @return array[]|null
     */
    private static function attaches(string $sentence): ?array
    {
        if (preg_match('/^unattach (?<what>.+?)(?: from (?<from>target .+|that creature))?$/i', $sentence, $m)) {
            if (($m['from'] ?? '') === 'that creature') {
                $found = self::unattaches($m['what'], 'target creature');

                return $found === null || count($found) !== 1 ? null : [['sameTarget' => true] + array_diff_key($found[0], ['target' => true])];
            }

            return self::unattaches($m['what'], $m['from'] ?? '');
        }
        if (! preg_match('/^attach (?<what>.+?) to (?<to>CARDNAME|THATONE|(?:up to one )?(?:another )?target .+|an? .+|another .+)$/i', $sentence, $m)) {
            return null;
        }
        // Glamer Spinners
        if (preg_match('/^attach all (?<gear>'.self::GEAR.')s? (?:enchanting|attached to) target (?<from>\w+) to another \k<from> with the same controller$/i', $sentence, $all) && ($onto = self::oneThing("another {$all['from']}")) !== null) {
            return [['type' => 'attach', 'with' => 'that', 'gear' => 'sub:'.$all['gear'], 'target' => $all['from'], 'among' => $all['from'], 'apart' => 'theirs']];
        }
        // `Attach target Aura attached to a creature to another creature.`: than the one it is attached to.
        if (str_starts_with($m['what'], 'target ') && preg_match('/^an(other .+?)(?<same> with the same controller)?$/', $m['to'], $other)) {
            [$gear, $onto] = [self::oneThing($m['what']), self::oneThing('a '.substr($other[1], 6))];

            return $gear === null || ! isset($onto['among']) ? null : [self::attachedTo($gear, $onto + ['apart' => isset($other['same']) ? 'controller' : 'any'])];
        }
        $onto = $m['to'] === 'CARDNAME' ? ['self' => true] : self::oneThing($m['to']);
        if ($onto === null || $m['what'] === $m['to']) {
            return null;
        }
        if ($m['what'] === 'CARDNAME') {
            return [['type' => 'attach'] + $onto];
        }
        // `Attach any number of target Equipment you control to it.`
        if (preg_match('/^any number of target /', $m['what'])) {
            $gear = self::plainSentence("Destroy {$m['what']}") ?? [];

            return $gear === [] || isset($onto['target']) || isset($onto['among']) || array_unique(array_column($gear, 'type')) !== ['destroy'] ? null
                : array_map(fn (array $one) => self::attachedTo(array_diff_key($one, ['type' => true]), $onto), $gear);
        }
        $gear = self::oneThing($m['what']) ?? self::manyThings($m['what']);
        if ($gear === null || isset($gear['among'], $onto['among'])) {
            return null;
        }
        if (isset($gear['target'], $onto['target'])) {
            return [['type' => 'chosen'] + $gear, ['type' => 'attach', 'with' => 'previous'] + $onto];
        }

        return [self::attachedTo($gear, $onto)];
    }

    /**
     * One effect that attaches something that is not the card itself.
     *
     * @param array $gear What is attached: `target`, `entering`, `among` or `all`.
     * @param array $onto Where it goes: `self`, `target`, `entering` or `among`.
     *
     * @return array
     */
    private static function attachedTo(array $gear, array $onto): array
    {
        return match (true) {
            isset($onto['self']) => ['type' => 'attach_to', 'onto' => 'self'] + $gear,
            // What it is about goes where the target, or what is chosen, is.
            isset($gear['entering']), isset($gear['target'], $onto['among']) => ['type' => 'attach', 'with' => 'that'] + $gear + $onto,
            isset($gear['target']) => ['type' => 'attach_to', 'onto' => 'that'] + $onto + $gear,
            default => ['type' => 'attach_to', 'onto' => 'that'] + $gear + $onto,
        };
    }

    /**
     * What is attached, or attached to, when that is what the sentence before
     * was about: `Create a Goblin token. You may attach CARDNAME to it.`,
     * `If it's an Equipment, attach it to CARDNAME.`
     *
     * @param string  $sentence
     * @param array[] $effects  What came before.
     *
     * @return array[]|null
     */
    private static function attachesThat(string $sentence, array $effects): ?array
    {
        $that = '(?:it|them|that (?:creature|token|permanent|artifact|Equipment|Aura|card)|the (?:token|creature|amassed Army))';
        if (! preg_match('/^(?:Then )?(?<may>you may )?(?<does>(?:un)?attach .+)$/i', $sentence, $m)
            || ($said = (string) preg_replace(["/^(attach .+ to ){$that}$/i", "/^((?:un)?attach ){$that}(?= to |$)/i"], '$1THATONE', $m['does'], -1, $times)) === '' || $times !== 1) {
            return null;
        }
        $aimed = array_column($effects, 'target');
        $last = $effects[array_key_last($effects) ?? -1] ?? ['type' => ''];
        $made = in_array($last['type'], [...self::MADE, 'amass'], true) || $last['type'] === 'return_self' && ! isset($last['to']);
        $same = count($aimed) === 1 && self::isObjectTarget($aimed[0]) && ($last['type'] === 'reanimate' || ! str_contains($aimed[0], 'card')) && (! $made || isset($last['target']));
        $found = $same || $made && $aimed === [] ? self::attaches($said) : null;
        if ($found === null || count($found) !== 1 || ! isset($found[0]['entering'])) {
            return null;
        }
        $does = array_diff_key($found[0], ['entering' => true]);
        if (isset($does['target'])) {
            return $same && $m['may'] === '' && ($does['with'] ?? '') === 'that' ? [['with' => 'previous'] + $does] : null;
        }
        $does = $same ? [['sameTarget' => true] + $does] : [['type' => 'each_done', 'did' => 'those', 'effects' => [['sameTarget' => true] + $does]]];

        return $m['may'] === '' ? $does : [['type' => 'optional_cost', 'text' => 'You may '.lcfirst($m['does']), 'mana' => '', 'items' => [], 'then' => $does] + ($same ? ['sameTarget' => true] : [])];
    }

    /**
     * What `unattach` takes off: the card itself, a target, or all Equipment from one.
     *
     * @param string $what
     * @param string $from
     *
     * @return array[]|null
     */
    private static function unattaches(string $what, string $from): ?array
    {
        if ($from !== '') {
            $host = in_array($what, ['all Equipment', 'an Equipment'], true) ? self::oneThing($from) : null;

            return $host === null ? null : [['type' => 'unattach', 'from' => true] + ($what === 'an Equipment' ? ['single' => true] : []) + $host];
        }
        if ($what === 'CARDNAME') {
            return [['type' => 'unattach', 'self' => true]];
        }
        // Carry Away: an Aura on an Equipment.
        if ($what === 'enchanted Equipment') {
            return [['type' => 'unattach', 'enchanted' => true]];
        }
        $gear = self::oneThing($what);

        return isset($gear['target']) || isset($gear['entering']) || isset($gear['among']) ? [['type' => 'unattach'] + $gear] : null;
    }

    /**
     * One thing, as a target or chosen as it happens: `target Equipment you
     * control`, `an Equipment you control`.
     *
     * @param string $words
     *
     * @return array|null `target`, `among` or `entering`.
     */
    private static function oneThing(string $words): ?array
    {
        // What a trigger is about; see TriggerText::triggerBody().
        if ($words === 'THATONE') {
            return ['entering' => true];
        }
        if (preg_match('/\btarget /', $words)) {
            $found = self::plainSentence("Destroy {$words}") ?? [];

            return array_column($found, 'type') !== ['destroy'] || ! isset($found[0]['target']) ? null : array_diff_key($found[0], ['type' => true]);
        }
        if (! preg_match('/^(?:an?|another) (.+)$/', $words, $m) || str_contains($m[1], ' attached to ') || ($what = self::whatFits(preg_replace('/ you control$/', '', $m[1]))) === null) {
            return null;
        }

        return ['among' => $what.(str_ends_with($m[1], ' you control') ? '&you' : '').(str_starts_with($words, 'another ') ? '&other' : '')];
    }

    /** `all Equipment on the battlefield`, `any number of Equipment you control`. */
    private static function manyThings(string $words): ?array
    {
        return match (true) {
            (bool) preg_match('/^all '.self::GEAR.'(?: on the battlefield)?$/', $words) => ['all' => 'sub:'.explode(' ', $words)[1]],
            // Rhuk, Hexgold Nabber: also what was attached to it as it died.
            (bool) preg_match('/^all ('.self::GEAR.') attached to that creature$/', $words, $m) => ['all' => "sub:{$m[1]}&".Selector::counted('one_is', 'event foes attached now')],
            (bool) preg_match('/^all '.self::GEAR.' you control$/', $words) => ['all' => 'sub:'.explode(' ', $words)[1].'&you'],
            (bool) preg_match('/^any number of '.self::GEAR.' you control$/', $words) => ['among' => 'sub:'.explode(' ', $words)[3].'&you', 'several' => 99],
            default => null,
        };
    }
}
