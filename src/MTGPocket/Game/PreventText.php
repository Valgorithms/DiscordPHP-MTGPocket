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
 * Reads what prevents damage, and what damage can't be prevented (rule 615):
 * `Prevent all combat damage that would be dealt to CARDNAME.`, `If a source
 * would deal damage to you, prevent 1 of that damage.`, `The next time a red
 * source of your choice would deal damage to you this turn, prevent that
 * damage.`
 *
 * Every wording becomes one rule: `to` whom and `by` what the damage is dealt
 * (each a list, any of which fits), whether only `combat` damage counts, and
 * how much of it is prevented (`take`: nothing said for all of it, a number,
 * a count, or `leave` for all but some). A permanent's own rule is an ability
 * for the event `prevent`; one a spell or ability makes is the effect
 * `barrier`. {@see Prevention} applies them.
 *
 * What is dealt or protected is `self`, `worn` (what an Aura or Equipment is
 * attached to), `you`, `opp`, `player`, a description such as
 * `{creature&you}`, or `it`: what the effect is aimed at. A source may also be
 * `spell {…}`, `facing` (what blocks it) or `chosen`.
 *
 * @since 0.8.0
 */
trait PreventText
{
    /** Stands for the damage prevented while what follows from it is read. */
    private const int PREVENTED = 7919;

    /** What may prevent damage, make it more or less, or do something else with it. */
    private const string CHANGED_DAMAGE = '/\bprevent|^Double all damage that .+ would deal|\bwould (?:deal|be dealt) (?:an amount of )?(?:(?:non)?combat )?damage\b.*\binstead\b|\bdamage\b.* would be dealt\b.*\binstead\b|\bdamage\b.*\bis dealt to\b.*\binstead\b/i';

    private const string HOW_LONG = 'this turn|this combat|until your next turn|for as long as CARDNAME remains on the battlefield';

    /**
     * A permanent's own prevention.
     *
     * @param string $line
     * @param array  $result
     *
     * @return bool Whether it was that, and is read.
     */
    private static function preventing(string $line, array &$result): bool
    {
        if (! preg_match(self::CHANGED_DAMAGE, $line) || preg_match('/^[^"]*: |^(?:When|Whenever|At) /', $line) && ! preg_match('/^(?:As long as|During) /', $line)) {
            return false;
        }
        $said = (string) preg_replace(['/^(?:'.self::ABILITY_WORDS.'|Immune) — /u', '/^During your turn, /', '/^During turns other than yours, /'], ['', "As long as it's your turn, ", "As long as it's not your turn, "], $line);
        $said = (string) preg_replace(['/^(Prevent [^.]+) during your turn(?=\.$)/', '/^(Prevent [^.]+?) as long as ([^.]+)(?=\.$)/'], ["As long as it's your turn, \$1", 'As long as $2, $1'], $said);
        $if = null;
        if (preg_match('/^As long as /', $said)) {
            [$said, $if] = self::underCondition($said, self::condition(...), 'as long as') ?? ['', null];
            $said = ucfirst($said);
        }
        $rule = $said === '' ? null : self::prevention($said);
        if ($rule === null || $rule['lasts'] !== null || isset($rule['aim']) || isset($rule['choose']) || isset($rule['next']) || isset($rule['amount']) || $if !== null && isset($rule['if'])) {
            return false;
        }
        $if ??= $rule['if'] ?? null;
        $result['triggered'][] = ['text' => $line, 'event' => 'prevent', 'effects' => [], 'rule' => $rule['rule']]
            + (isset($rule['after']) ? ['after' => $rule['after']] : []) + ($if === null ? [] : ['if' => $if]);

        return true;
    }

    /**
     * What a spell or ability prevents, as effects.
     *
     * @param string $text With what follows from the damage prevented, if anything does.
     *
     * @return array[]|null
     */
    private static function barriers(string $text): ?array
    {
        if (! preg_match(self::CHANGED_DAMAGE, $text)) {
            return null;
        }
        // `… by sources of the color of your choice`: which one is chosen first.
        $chosen = str_replace(' of the color of your choice', ' of the chosen color', $text, $colors);
        if ($colors === 1) {
            $barriers = self::barriers($chosen);

            return $barriers === null ? null : [['type' => 'choose_word', 'what' => 'color'], ...$barriers];
        }
        $rule = self::prevention(ucfirst(rtrim($text, '.')));
        if ($rule === null || $rule['lasts'] === null || isset($rule['if'])) {
            return null;
        }
        $effect = ['type' => 'barrier', 'rule' => $rule['rule'], 'lasts' => $rule['lasts']] + array_intersect_key($rule, ['after' => 1, 'next' => 1, 'amount' => 1, 'choose' => 1, 'spread' => 1, 'hits' => 1])
            // `target creature and each other creature that shares a color with it`
            + (str_contains(implode(' ', $rule['spread'] ?? []), '_#target,') ? ['sameTarget' => true] : []);

        return array_map(fn (array $aim) => isset($aim['type']) ? $aim : $effect + $aim, $rule['aim'] ?? [[]]);
    }

    /**
     * A sentence about the damage that the one before it prevents, or says can't be prevented.
     *
     * @param string  $sentence
     * @param array[] $effects
     *
     * @return bool Whether it was one, and is read.
     */
    private static function aboutPrevented(string $sentence, array &$effects): bool
    {
        $last = array_key_last($effects);
        $effect = $effects[$last];
        // `If you attacked this turn, instead CARDNAME deals 5 damage to that permanent or player …`: said the other way around.
        if ($effect['type'] === 'damage' && preg_match('/^(If .+?), instead (?:CARDNAME|it) deals (\w+) damage to that (?:permanent or player|creature|permanent|player)( and the damage can\'t be prevented)?$/', $sentence, $m)) {
            $sentence = "{$m[1]}, it deals {$m[2]} damage instead".($m[3] ?? '');
            if (! isset($m[3])) {
                return self::modifies($sentence, $effects);
            }
        }
        if (preg_match('/^The damage can\'t be prevented$/', $sentence) && $effect['type'] === 'damage') {
            foreach ($effects as $index => $dealt) {
                if ($dealt['type'] === $effect['type']) {
                    $effects[$index]['certain'] = true;
                }
            }

            return true;
        }
        // Only the damage dealt instead can't be.
        if (preg_match('/^(.+\bdeals\b.+) and the damage can\'t be prevented$/', $sentence, $m)) {
            $more = $effects;
            if (! self::modifies($m[1], $more) || ! isset($more[$last]['insteadIf']) || $effect['type'] !== 'damage') {
                return false;
            }
            $more[$last]['instead'] = ['certain' => true] + ($more[$last]['instead'] ?? []);
            $effects = $more;

            return true;
        }
        // `If CARDNAME was kicked, instead it deals 10 damage … The damage can't be prevented if it was kicked.`
        if ($effect['type'] === 'damage' && ($effect['kicked'] ?? false) && $sentence === 'The damage can\'t be prevented if it was kicked') {
            $effects[$last]['certain'] = true;

            return true;
        }
        // `If you have no cards in hand, the damage can't be prevented.`
        if ($effect['type'] === 'damage' && preg_match('/^(If .+?), the damage can\'t be prevented$/', $sentence, $m)) {
            $more = $effects;
            $more[$last]['amount'] = 1;
            if (! self::modifies("{$m[1]}, it deals 5 damage instead", $more) || ! isset($more[$last]['insteadIf'])) {
                return false;
            }
            $effects[$last] = ['insteadIf' => $more[$last]['insteadIf'], 'instead' => ['certain' => true]] + $effect;

            return true;
        }
        if (! in_array($effect['type'], ['barrier', 'prevent'], true) || isset($effect['after']) || ! preg_match('/\bprevented this way\b/', $sentence)) {
            return false;
        }
        if ($effect['type'] === 'prevent') {
            $effect = ['type' => 'barrier', 'rule' => ['to' => [match (true) {
                isset($effect['you']) => 'you',
                isset($effect['self']) => 'self',
                default => 'it',
            }]], 'lasts' => 'turn'] + ($effect['amount'] === 'all' ? [] : ['amount' => $effect['amount']]) + array_diff_key($effect, ['type' => 1, 'amount' => 1, 'you' => 1, 'self' => 1]);
        }
        $then = self::afterPrevented($sentence, $effect + ['target' => null]);
        if ($then === null) {
            return false;
        }
        if (isset($then['hits'])) {
            $aim = self::aimedToo(['aim' => array_key_exists('target', $effect) || isset($effect['sameTarget']) ? [array_intersect_key($effect, ['target' => 1, 'sameTarget' => 1])] : null], ['target' => $then['hits']]);
            if ($aim === null) {
                return false;
            }
            $effect = array_diff_key($effect, ['target' => 1, 'sameTarget' => 1]) + ['after' => array_diff_key($then, ['hits' => 1]), 'hits' => true];
            array_splice($effects, $last, 1, array_map(fn (array $one) => isset($one['type']) ? $one : $effect + $one, $aim));

            return true;
        }
        $effects[$last] = $effect + ['after' => $then];

        return true;
    }

    /**
     * The targets of a prevention with one more, for who is dealt damage because of it: when what is protected is a target
     * too, the effect has it `with` it.
     *
     * @param array $found What is read so far, perhaps with its `aim`.
     * @param array $also  The other target.
     *
     * @return array[]|null
     */
    private static function aimedToo(array $found, array $also): ?array
    {
        if (! isset($found['aim'])) {
            return [$also];
        }

        return count($found['aim']) !== 1 || ! isset($found['aim'][0]['target'], $also['target']) ? null
            : [['type' => 'chosen'] + $found['aim'][0], $also + ['with' => 'previous']];
    }

    /**
     * One sentence that prevents damage, and the sentences about what it prevented.
     *
     * @return array{rule: array, lasts: string|null, aim?: array[], choose?: string, next?: bool, amount?: int|string, after?: array, if?: string, spread?: string[]}|null
     *
     * @see rolesOf() For what the keys mean.
     */
    private static function prevention(string $text): ?array
    {
        [$first, $after] = explode('. ', rtrim($text, '.'), 2) + [1 => ''];
        $lasts = null;
        if (preg_match('/^Until your next turn, (.+)$/', $first, $m)) {
            [$first, $lasts] = [ucfirst($m[1]), 'next turn'];
        }
        $first = (string) preg_replace(
            ['/^Double all damage that (.+?) would deal( to .+)?$/', '/\b(?:an? )?creature, battle, or opponent\b/', '/\bone or more (?=creatures|permanents)/', '/ and\/or (?=\w+ sources?\b)/'],
            ['If $1 would deal damage$2, it deals double that damage instead', 'a creature, a battle, or an opponent', '', ' or '],
            $first
        );
        $found = self::preventsAll($first) ?? self::preventsThat($first) ?? self::cannotPrevent($first) ?? self::changesDamage($first) ?? self::movesDamage($first, $lasts !== null) ?? self::replacesDamage($first);
        if ($found === null || $lasts !== null && $found['lasts'] !== null) {
            return null;
        }
        $found['lasts'] ??= $lasts;
        $follows = trim(($found['follows'] ?? '').($after === '' ? '' : '. '.$after), '. ');
        unset($found['follows']);
        if ($follows !== '') {
            $found['after'] = self::afterPrevented($follows, $found);
            if ($found['after'] === null) {
                return null;
            }
            if (isset($found['after']['hits'])) {
                $found['aim'] = self::aimedToo($found, ['target' => $found['after']['hits']]);
                if ($found['aim'] === null) {
                    return null;
                }
                $found['hits'] = true;
                unset($found['after']['hits']);
            }
        }

        return $found;
    }

    /** `Prevent all combat damage that would be dealt to you this turn by creatures`. */
    private static function preventsAll(string $text): ?array
    {
        if (! preg_match('/^Prevent (?:all|the next (?<next>\w+)) (?:(?<non>non)?(?<combat>combat) )?damage (?<rest>.+)$/', $text, $m)) {
            return null;
        }
        $found = ['rule' => ($m['combat'] ?? '') === '' ? [] : ['combat' => $m['non'] === ''], 'lasts' => null];
        if (($m['next'] ?? '') !== '') {
            $found['amount'] = $m['next'] === 'X' ? 'X' : self::amount($m['next']);
            if ($found['amount'] !== 'X' && ! is_int($found['amount'])) {
                return null;
            }
        }
        $rest = $m['rest'];
        // `… except combat damage that would be dealt by enchanted creatures`, `… by creatures other than Werewolves and Wolves`
        if (preg_match('/^(?<rest>.+) (?:except (?:combat )?damage that would be dealt by|(?<=creatures )other than) (?<but>(?!target\b).+)$/', $rest, $but)) {
            $found['rule']['except'] = self::everyone($but['but'], true);
            if (($found['rule']['except'] ?? []) === []) {
                return null;
            }
            $rest = $but['rest'];
        }
        // `… dealt this turn by creatures`, `… dealt to you this turn`: how long is said anywhere.
        if (preg_match('/ ('.self::HOW_LONG.')(?= |$)/', $rest, $time)) {
            $rest = str_replace($time[0], '', $rest);
            $found['lasts'] = self::howLong($time[1]);
        }
        if (preg_match('/^that would be dealt(?<parts>(?: (?:to and dealt by|to|by) .+)?)$/', $rest, $m)) {
            $parts = preg_split('/ (to and dealt by|to|by) /', $m['parts'], flags: PREG_SPLIT_DELIM_CAPTURE);
            $roles = [];
            for ($i = 1; $i < count((array) $parts); $i += 2) {
                $roles[$parts[$i]] = $parts[$i + 1];
            }
            if (count((array) $parts) !== count($roles) * 2 + 1 || isset($roles['to and dealt by']) && count($roles) > 1) {
                return null;
            }
        } elseif (preg_match('/^(?:that )?(?<by>.+?) would deal(?: to (?<to>.+))?$/', $rest, $m)) {
            $roles = ['by' => $m['by']] + (isset($m['to']) ? ['to' => $m['to']] : []);
        } else {
            return null;
        }

        return self::rolesOf($roles, $found);
    }

    /** `If a source would deal damage to you, prevent 1 of that damage`, `The next time … would deal damage …, prevent that damage`. */
    private static function preventsThat(string $text): ?array
    {
        $found = ['rule' => [], 'lasts' => null];
        if (! preg_match('/^(?:(?<if>If)|The (?<next>next) time) (?<event>.+?), (?:you may )?prevent (?:that damage|(?<half>half) that damage, rounded (?<round>up|down)|(?<leave>all but (?<but>\d+)|\w+) of that damage|(?<one>\d+) damage that spell would deal to that permanent or player)(?:, where X is (?<where>[^.]+)|(?:,| and) (?<follows>.+))?$/', $text, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $event = $m['event'];
        if (preg_match('/ (this turn|this combat)$/', $event, $time)) {
            $event = substr($event, 0, -strlen($time[0]));
            $found['lasts'] = self::howLong($time[1]);
        }
        if (($m['next'] !== null) !== ($found['lasts'] !== null)) {
            return null;
        }
        if ($m['next'] !== null) {
            $found['next'] = true;
        }
        if (($m['half'] ?? null) !== null) {
            $found['rule']['take'] = "half {$m['round']}";
        } elseif ($m['but'] !== null) {
            $found['rule']['leave'] = (int) $m['but'];
        } elseif (($some = $m['one'] ?? $m['leave']) !== null) {
            $found['rule']['take'] = $some === 'X' ? ($m['where'] === null ? null : self::quantity($m['where'])) : self::amount($some);
            if ($found['rule']['take'] === null) {
                return null;
            }
        }
        if (($m['where'] !== null) !== ($m['leave'] === 'X')) {
            return null;
        }
        if ($m['follows'] !== null) {
            $found['follows'] = $m['follows'];
        }

        return self::damageEvent($event, $found);
    }

    /**
     * `If a source you control would deal damage to an opponent, it deals double that damage instead`, `… that much damage plus 2`, `… half that damage, rounded down`.
     *
     * The rule has `becomes`, one of `times`, `plus`, `minus`, `half` and `least`; see Prevention::damageBecomes().
     */
    private static function changesDamage(string $text): ?array
    {
        // `If a red source you control would deal an amount of noncombat damage less than CARDNAME's power to an opponent, that source deals damage equal to CARDNAME's power instead.`
        if (preg_match('/^If (?<by>.+? would deal )an amount of (?<sort>(?:non)?combat )?damage less than (?<least>.+?) (?<to>to .+?), that source deals damage equal to \k<least> instead\.?$/', $text, $m)) {
            return ($least = self::quantity($m['least'])) === null ? null : self::damageEvent("{$m['by']}{$m['sort']}damage {$m['to']}", ['rule' => ['becomes' => ['least' => $least]], 'lasts' => null]);
        }
        $to = '(?:,? to (?:that|you|it|CARDNAME|equipped|enchanted)\b[^,]*?)?';
        if (! str_contains($text, ' instead') || ! preg_match("/^(?:If|(?<next>The next time|Each time)) (?<event>.+?), (?:instead )?(?:it|that source|that creature) deals (?:(?<times>double|twice|triple|three times) that (?:much )?damage|(?<half>half) that damage, rounded (?<round>up|down)|that much damage (?<op>plus|minus) (?:an amount of damage equal to (?<much>.+?)|(?<n>\\w+))){$to}(?: instead)?(?:, where X is (?<where>.+))?$/", $text, $m, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }
        $by = $m['much'] !== null || $m['n'] === 'X' ? (($said = $m['much'] ?? $m['where'] ?? null) === null ? null : self::quantity($said)) : ($m['n'] === null ? null : self::amount($m['n']));
        if ($m['op'] !== null && $by === null || ($m['where'] !== null) !== ($m['n'] === 'X')) {
            return null;
        }
        $found = ['rule' => ['becomes' => match (true) {
            $m['times'] !== null => ['times' => in_array($m['times'], ['double', 'twice'], true) ? 2 : 3],
            $m['half'] !== null => ['half' => $m['round']],
            default => [$m['op'] => $by],
        }], 'lasts' => null] + ($m['next'] === 'The next time' ? ['next' => true] : []);
        $event = $m['event'];
        if (preg_match('/ (this turn|this combat)$/', $event, $time)) {
            $event = substr($event, 0, -strlen($time[0]));
            $found['lasts'] = self::howLong($time[1]);
        }

        return $m['next'] !== null && $found['lasts'] === null ? null : self::damageEvent($event, $found);
    }

    /**
     * `All damage that would be dealt to you is dealt to equipped creature instead`, `The next time a source of your choice would deal damage this turn, that damage is dealt to CARDNAME instead`.
     *
     * Said as damage that is prevented, with `onto` for who is dealt it: `self`, `worn`, `you`, or `it`, what the effect is aimed at. When
     * what is protected is a target too, the effect has it `with` it; see Prevention::redirected().
     */
    private static function movesDamage(string $text, bool $lasts): ?array
    {
        if (preg_match('/^(?<what>(?:All|The next \w+) (?:(?:non)?combat )?damage .+) is dealt to (?<onto>.+) instead$/', $text, $m)) {
            $found = self::preventsAll('Prevent '.lcfirst($m['what']));
        } elseif (preg_match('/^(?<what>(?:If|The next time) .+), that damage is dealt to (?<onto>.+) instead$/', $text, $m)) {
            $found = self::preventsThat("{$m['what']}, prevent that damage");
        } else {
            return null;
        }
        if ($found === null || isset($found['spread'])) {
            return null;
        }
        $onto = match ($m['onto']) {
            'CARDNAME', 'it' => 'self',
            'enchanted creature', 'equipped creature' => 'worn',
            'you' => 'you',
            'that creature', 'that permanent', 'the chosen creature', 'the chosen permanent' => 'it',
            default => null,
        };
        if ($onto === null || $onto === 'it') {
            $aim = $onto === null ? self::aimedAt($m['onto']) : [['sameTarget' => true]];
            if ($aim === null || count($aim) !== 1 || ! $lasts && $found['lasts'] === null) {
                return null;
            }
            // `The next 3 damage that would be dealt to target creature you control this turn is dealt to another target creature instead.`
            if (isset($found['aim']) && ($aim[0]['target'] ?? null) === 'creature_other') {
                [$found['aim'][0]['distinctTargets'], $aim[0]['target']] = [2, 'creature'];
            }
            $found['aim'] = self::aimedToo($found, $aim[0]);
            if ($found['aim'] === null) {
                return null;
            }
            $onto = 'it';
        }
        $found['rule']['onto'] = $onto;

        return $found;
    }

    /**
     * `If damage would be dealt to CARDNAME, put that many +1/+1 counters on it instead`, `If CARDNAME would deal combat damage to a player, instead that player mills that many cards`.
     *
     * Said as damage that is prevented and what follows from it, with `else`: it is not, so that it doesn't matter whether it can be.
     */
    private static function replacesDamage(string $text): ?array
    {
        if (! preg_match('/^(?<event>(?:If|The next time) [^,]+), (?:instead (?<first>.+)|(?<last>.+) instead)$/', $text, $m, PREG_UNMATCHED_AS_NULL) || preg_match('/\bdeals?\b|\bdealt\b|^prevent\b/', $does = $m['first'] ?? $m['last'])) {
            return null;
        }
        $found = self::preventsThat("{$m['event']}, prevent that damage");
        if ($found === null) {
            return null;
        }
        $found['rule']['else'] = true;

        return ['follows' => ucfirst($does)] + $found;
    }

    /** `a source would deal combat damage to you`, `damage would be dealt to CARDNAME while it has a counter on it`: written into the rule. */
    private static function damageEvent(string $event, array $found): ?array
    {
        if (isset($found['rule']['becomes']) && preg_match('/^(.+?) while (.+)$/', $event, $w)) {
            [$event, $found['if']] = [$w[1], self::condition($w[2])];
            if ($found['if'] === null) {
                return null;
            }
        }
        if (preg_match('/^(?<by>.+?) would deal (?:(?<non>non)?(?<combat>combat) )?damage(?: to (?<to>.+))?$/', $event, $e)) {
            $roles = ['by' => $e['by']] + (isset($e['to']) ? ['to' => $e['to']] : []);
        } elseif (preg_match('/^(?:(?<non>non)?(?<combat>combat) )?damage would be dealt to (?<to>.+)$/i', $event, $e) || preg_match('/^(?<to>.+?) would be dealt (?:(?<non>non)?(?<combat>combat) )?damage$/', $event, $e)) {
            if (preg_match('/^(.+?) while (.+)$/', $e['to'], $w)) {
                $found['if'] = self::condition((string) preg_replace('/^it /', 'CARDNAME ', $w[2]));
                if ($found['if'] === null || $w[1] !== 'CARDNAME') {
                    return null;
                }
                $e['to'] = $w[1];
            }
            $roles = ['to' => $e['to']];
        } else {
            return null;
        }
        if (($e['combat'] ?? '') !== '') {
            $found['rule']['combat'] = $e['non'] === '';
        }

        return self::rolesOf($roles, $found);
    }

    /** `Damage can't be prevented`, `Combat damage that would be dealt by creatures you control can't be prevented`. */
    private static function cannotPrevent(string $text): ?array
    {
        if (! preg_match('/^(?<combat>Combat d|D)amage(?: that would be dealt by (?<by>.+?))? can\'t be prevented(?<turn> this turn)?$/', $text, $m)) {
            return null;
        }

        return self::rolesOf(($m['by'] ?? '') === '' ? [] : ['by' => $m['by']], ['rule' => ['cannot' => true] + ($m['combat'] === 'D' ? [] : ['combat' => true]), 'lasts' => isset($m['turn']) ? 'turn' : null]);
    }

    private static function howLong(string $words): string
    {
        return ['this turn' => 'turn', 'this combat' => 'combat', 'until your next turn' => 'next turn'][$words] ?? 'stays';
    }

    /**
     * Writes who deals the damage and who is dealt it into a rule. What an effect needs besides that: `aim`, its targets as
     * other effects have them; `choose`, what its controller chooses a source among; `spread`, whom each it protects.
     *
     * @param array<string, string> $roles `to`, `by` or `to and dealt by`, in words.
     * @param array                 $found What is read so far.
     *
     * @return array|null
     */
    private static function rolesOf(array $roles, array $found): ?array
    {
        if (isset($roles['to and dealt by'])) {
            $roles = ['to' => $roles['to and dealt by'], 'by' => $roles['to and dealt by']];
            $found['rule']['either'] = true;
        }
        foreach ($roles as $role => $words) {
            // `a source of your choice`, `a red source of your choice`, `a source of your choice of the chosen color`
            if ($role === 'by' && preg_match('/^an? (?:(.+) )?source of your choice( of the chosen color| that shares an? \w+(?: type)? with the exiled card)?$/', $words, $m)) {
                $kind = ($m[1] ?? '') === '' ? 'any' : self::sourceKind($m[1]);
                if ($kind === null) {
                    return null;
                }
                $alike = isset($m[2]) && str_starts_with($m[2], ' that ') ? AlikeText::limit($m[2]) : null;
                $found['choose'] = $kind.(isset($m[2]) ? '&'.implode('&', $alike[0] ?? ['hued_is_chosen']) : '');
                $found['rule']['by'] = ['chosen'];

                continue;
            }
            // `a creature of your choice`
            if ($role === 'by' && preg_match('/^an? (\w+) of your choice$/', $words, $m)) {
                $found['choose'] = self::sourceKind($m[1]);
                if ($found['choose'] === null) {
                    return null;
                }
                $found['rule']['by'] = ['chosen'];

                continue;
            }
            // `each creature and each player`: as much for each of them.
            if ($role === 'to' && isset($found['amount']) && preg_match('/^each /', $words)) {
                $found['spread'] = self::everyone($words, false);
                if ($found['spread'] === null) {
                    return null;
                }
                $found['rule']['to'] = ['it'];

                continue;
            }
            // What an effect before this one is about.
            if ($found['lasts'] !== null && in_array($words, ['it', 'them', 'that creature', 'that permanent', 'that player'], true)) {
                $found['aim'] = [['sameTarget' => true]];
                $found['rule'][$role] = ['it'];

                continue;
            }
            $aim = null;
            if (preg_match('/^(creatures) (target (?:opponent|player)) controls$/', $words, $m)) {
                // Two players: whose creatures they are is who is targeted.
                if ($m[2] !== 'target opponent') {
                    return null;
                }
                [$aim, $words, $fixed] = [[['target' => 'opponent']], 'creatures your opponents control', true];
            } elseif (preg_match('/^(creatures) other than (target creature)$/', $words, $m)) {
                [$aim, $words, $but] = [[['target' => 'creature']], $m[1], true];
            } elseif (preg_match('/\btargets?\b/', $words)) {
                $aim = self::aimedAt($words);
                if ($aim === null) {
                    return null;
                }
            }
            if ($aim !== null) {
                if (isset($found['aim']) && ! isset($found['rule']['either'])) {
                    return null;
                }
                $found['aim'] = $aim;
                if (isset($but)) {
                    $found['rule']['not'] = true;
                }
                if (! isset($fixed) && ! isset($but)) {
                    $found['rule'][$role] = ['it'];

                    continue;
                }
            }
            $who = self::everyone($words, $role === 'by');
            if ($who === null) {
                return null;
            }
            if ($who !== []) {
                $found['rule'][$role] = $who;
            }
        }
        return $found;
    }

    /**
     * What `target creature`, `one or two target creatures`, `any target` or `that creature` aims at, as the other effects have it.
     *
     * @return array[]|null
     */
    private static function aimedAt(string $words): ?array
    {
        // Cautery Sliver: `target player, planeswalker, or Sliver creature`
        if (preg_match('/^target (player|opponent),? (?:or )?(?=\w+(?: \w+)*$|(?:\w+ ?)+, or )(.+)$/', $words, $m) && ! isset(TextParser::TARGETS[$words])) {
            $kind = self::whatFits((string) preg_replace('/^(\w+), or /', '$1 or ', $m[2]));

            return $kind === null ? null : [['target' => "oneof{{$kind} // {$m[1]}}"]];
        }
        $read = self::effects("Destroy {$words}") ?? self::effects("CARDNAME deals 1 damage to {$words}");
        if ($read === null || array_filter($read, fn (array $effect) => ! in_array($effect['type'], ['destroy', 'damage'], true)) !== []) {
            // `target nonland permanent you control and up to two target nonland permanents you don't control`: each on its own.
            if (! preg_match('/^(.*\btargets?\b.*?) and ((?:up to \w+ |another )?target .+)$/', $words, $m) || ($one = self::aimedAt($m[1])) === null || ($two = self::aimedAt($m[2])) === null) {
                return null;
            }

            return [...$one, ...$two];
        }

        return array_map(fn (array $effect) => array_diff_key($effect, ['type' => 1, 'amount' => 1]), $read);
    }

    /**
     * `you and creatures you control`, `black sources and red sources`, `attacking creatures`, `CARDNAME`.
     *
     * @param string $words
     * @param bool   $sources Whether they deal the damage, rather than being dealt it.
     *
     * @return string[]|null Nothing when anyone or anything fits.
     */
    private static function everyone(string $words, bool $sources): ?array
    {
        if (in_array($words, $sources ? ['a source', 'sources', 'any source'] : ['a permanent or player', 'permanents and players'], true)) {
            return [];
        }
        $known = match ($words) {
            'CARDNAME', 'it', 'him', 'her', 'them' => ['self'],
            'enchanted creature', 'equipped creature', 'enchanted permanent', 'enchanted planeswalker' => ['worn'],
            'enchanted player' => $sources ? null : ['worn'],
            'sources of the chosen color' => $sources ? ['{any&hued_is_chosen}'] : null,
            'creatures blocking it', 'creatures blocking CARDNAME' => $sources ? ['facing'] : null,
            'you' => $sources ? null : ['you'],
            'an opponent', 'opponents', 'your opponents', 'each opponent', 'one or more opponents' => $sources ? null : ['opp'],
            'a player', 'players', 'each player', 'one or more players' => $sources ? null : ['player'],
            default => null,
        };
        if ($known !== null) {
            return $known;
        }
        // `red instant or sorcery spell you control`
        if ($sources && preg_match('/^an? (?:(?<hue>\w+) )?instant or sorcery (?:spell|source)(?<whose> you control| an opponent controls| your opponents control)?$/', $words, $m)) {
            $hue = $m['hue'] === '' ? '' : self::sourceKind($m['hue']);

            return $hue === null || str_contains($hue, '|') ? null : ['spell {'.($hue === '' ? '' : "{$hue}&").'instant|sorcery'.self::whose($m['whose'] ?? '').'}'];
        }
        if ($sources && preg_match('/^(?:an? )?(?:(.+) )?spells?( you control| an opponent controls| your opponents control)?$/', $words, $m)) {
            $kind = ($m[1] ?? '') === '' ? 'any' : self::spellSort($m[1]);

            return $kind === null ? null : ['spell {'.$kind.self::whose($m[2] ?? '').'}'];
        }
        // A spell is no permanent: `a red instant` alone says nothing.
        $kind = $sources && preg_match('/\b(?:instant|sorcery)$/', $words) ? null : self::groupKind($words, $sources);
        if ($kind !== null) {
            return [$kind];
        }
        // `you or a planeswalker you control`, `artifacts, creatures, and enchantments you control`: one by one.
        preg_match_all('/,? (?:and\/or|and|or) |, /', $words, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$between, $at]) {
            if (($one = self::everyone(substr($words, 0, $at), $sources)) !== null && $one !== [] && ($two = self::everyone(substr($words, $at + strlen($between)), $sources)) !== null && $two !== []) {
                return [...$one, ...$two];
            }
        }

        return null;
    }

    private static function spellSort(string $words): ?string
    {
        $read = ObjectText::read("{$words} spell", true);

        return $read === null || $read['rest'] !== '' || $read['noun'] !== 'spell' ? null : $read['selector'];
    }

    private static function whose(string $words): string
    {
        return match (trim($words)) {
            '' => '',
            'you control' => '&you',
            default => '&opp',
        };
    }

    /** What a red, artifact or non-Human source is. */
    private static function sourceKind(string $words): ?string
    {
        $read = ObjectText::read("{$words} permanent", true);

        return $read === null || $read['rest'] !== '' ? null : $read['selector'];
    }

    /** `other attacking Soldiers you control`, `an artifact`, `a source an opponent controls`, `creatures with power 4 or less`. */
    private static function groupKind(string $words, bool $sources): ?string
    {
        $words = (string) preg_replace('/ (you control|an opponent controls|your opponents control|you don\'t control) (with(?:out)? .+|that entered this turn)$/', ' $2 $1', $words);
        if (! preg_match('/^(?:(?<other>another|other) |an? |each (?<each>other )?|all )?(?<what>.+?)(?<whose> you control| an opponent controls| your opponents control| you don\'t control)?$/', $words, $m)) {
            return null;
        }
        $what = $m['what'];
        $kind = match (true) {
            in_array($what, ['permanent', 'permanents'], true), $sources && in_array($what, ['source', 'sources'], true) => 'any',
            $sources && in_array($what, ['source of the chosen type', 'sources of the chosen type'], true) => 'kind_is_chosen',
            $sources && preg_match('/^(.+) sources?$/', $what, $s) === 1 => self::sourceKind($s[1]),
            default => ($read = ObjectText::read($sources ? (string) preg_replace('/^sources? (?=with )/', 'permanent ', $what) : $what, true)) !== null && $read['rest'] === '' && $read['noun'] === '' ? $read['selector'] : null,
        };
        // `a red or artifact source`: either will do.
        $either = $kind === null && $sources && preg_match('/^(\w+) or (\w+) sources?$/', $what, $s) && ($one = self::sourceKind($s[1])) !== null && ($two = self::sourceKind($s[2])) !== null && ! preg_match('/[&|]/', $one.$two);
        if ($either) {
            $kind = "{$one}|{$two}";
        } elseif ($kind === null || str_contains($kind, '|') && str_contains($kind, '&') && ! str_contains($kind, 'changeling')) {
            return null;
        }

        return '{'.$kind.self::whose($m['whose'] ?? '').(($m['other'] ?? '') !== '' || ($m['each'] ?? '') !== '' ? '&other' : '').'}';
    }

    /**
     * What happens once damage is prevented: an ability about who would have been dealt it, whose X is how much it was.
     *
     * @param string $text
     * @param array  $found The prevention it follows.
     *
     * @return array|null
     */
    private static function afterPrevented(string $text, array $found): ?array
    {
        // `If damage from a red source is prevented this way, …`
        if (preg_match('/\bIf damage from an? (\w+) source (?=is prevented this way, )/', $text, $m) && ($of = self::sourceKind($m[1])) !== null) {
            $then = self::afterPrevented(str_replace($m[0], 'If damage ', $text), $found);

            return $then === null ? null : $then + ['of' => "{{$of}}"];
        }
        $to = $found['rule']['to'] ?? [];
        $creature = $to !== [] && array_intersect($to, ['you', 'opp', 'player', 'self']) === [];
        $much = ' (?:equal to the damage prevented this way|for each 1 damage prevented this way)';
        $n = (string) self::PREVENTED;
        $times = str_contains($text, 'twice that many') ? 'twice' : (preg_match('/half that many.*, rounded (up|down)/', $text, $m) ? "half {$m[1]}" : null);
        $does = (string) preg_replace([
            '/, rounded (?:up|down)\b/',
            '/\b(?:twice|half) that (many|much)\b/',
            '/\b[Ff]or each 1 damage prevented this way, put an? (\S+) counter on /',
            '/\b([Pp])ut an? (\S+) counter on ([^.]+?) for each 1 damage prevented this way/',
            '/\b([Cc])reate an? (.+?) token( with [^.]+?)? for each 1 damage prevented this way/',
            '/\b([Ee])xile an? card from your graveyard for each 1 damage prevented this way/', '/\b([Ee])xile that many cards from the top of your library\b/',
            '/\bcards'.$much.'/', '/\blife'.$much.'/', '/\bthat (?:many|much)\b/',
        ], ['', 'that $1', "put {$n} $1 counters on ", '$1ut '.$n.' $2 counters on $3', '$1reate '.$n.' $2 tokens$3', '$1xile '.$n.' cards from your graveyard', '$1xile the top '.$n.' cards of your library', "{$n} cards", "{$n} life", $n], $text);
        // The first letter of a sentence that began differently.
        $does = (string) preg_replace_callback('/(?<=^|\. )(?:(?:When|If) damage is prevented this way, )?(\w)/', fn (array $m) => strtoupper($m[1]), $does, -1);
        // `Remove that many counters from CARDNAME. When you do, …`: only the last part waits.
        $reflexive = (bool) preg_match('/\bWhen (?:damage is|one or more|you) /', $text) && ! preg_match('/^remove [^.]+\. When you do, /i', $text);
        $about = (string) preg_replace(["/\bT(?:he|hat) source's controller\b/", "/\bt(?:he|hat) source's controller\b/"], ['Target player', 'target player'], $does);
        if ($about !== $does) {
            $effects = preg_match('/\btarget (?!player\b)/', $about) ? null : self::effects($about);
            $effects = $effects === null ? null : self::aboutThatPlayer($effects, 'whose');
        } else {
            $probe = ['triggered' => [], 'keywords' => []];
            $extra = in_array('self', $to, true) ? ['is' => 'self'] : [];
            $hurt = $to !== [] && array_diff($to, ['you', 'opp', 'player']) === [] ? 'player' : 'creature';
            $read = self::triggerBody("Whenever a {$hurt} is dealt damage, ".lcfirst($does).'.', $creature ? 'one:hurt' : 'did:hurt', lcfirst($does).'.', $extra, $probe);
            $effects = $read && count($probe['triggered']) === 1 && array_diff_key($probe['triggered'][0], ['text' => 1, 'event' => 1, 'effects' => 1, 'is' => 1, 'once' => 1]) === [] ? $probe['triggered'][0]['effects'] : null;
            // `that player mills that many cards`: who would have been dealt it.
            if ($effects === null && $hurt === 'player' && ! str_contains($does, 'target') && ($theirs = (string) preg_replace(['/\bThat player\b/', '/\bthat player\b/'], ['Target player', 'target player'], $does)) !== $does) {
                $effects = self::effects($theirs);
                $effects = $effects === null ? null : self::aboutThatPlayer($effects, 'doer');
            }
            // `sacrifice that many permanents`: what a player does of their own.
            $effects ??= self::effects("doing {$does}");
        }
        if ($effects === null) {
            return null;
        }
        // `If damage is prevented this way, CARDNAME deals that much damage to any target.`: chosen with whatever the spell or ability targets.
        $hits = null;
        if (! $reflexive && array_column($effects, 'target') !== []) {
            // `you may have CARDNAME deal that much damage to target creature`
            $may = $effects[0]['type'] === 'optional_cost' && $effects[0]['items'] === [] && count($effects[0]['then']) === 1 && $effects[0]['then'][0]['type'] === 'damage';
            $effects[0] = $may ? ['then' => [['sameTarget' => true] + array_diff_key($effects[0]['then'][0], ['target' => true])]] + $effects[0] : $effects[0];
            if (count($effects) !== 1 || ! $may && $effects[0]['type'] !== 'damage' || $effects[0]['target'][0] === '?') {
                return null;
            }
            $hits = $effects[0]['target'];
            $effects[0] = ['hits' => true] + array_diff_key($effects[0], ['target' => 1]);
        }
        array_walk_recursive($effects, function (&$value): void {
            $value = $value === self::PREVENTED ? 'X' : (is_string($value) ? str_replace(self::PREVENTED.' damage', 'that much damage', $value) : $value);
        });

        return ['text' => ucfirst($text).'.', 'event' => $creature ? 'one:hurt' : 'did:hurt', 'effects' => $effects] + ($hits === null ? [] : ['hits' => $hits]) + ($times === null ? [] : ['times' => $times]) + ($reflexive ? ['waits' => true] : []);
    }
}
